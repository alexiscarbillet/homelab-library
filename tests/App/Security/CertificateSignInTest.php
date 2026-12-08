<?php

declare(strict_types=1);

namespace App\Tests\App\Security;

use App\Entity\User;
use App\Security\Identity\CertificateIdentity;
use App\Tests\AppTestCase;
use App\Tests\Factory\CollectionFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Lab certificate sign-in: admins do everything, members read the owner's catalog.
 */
class CertificateSignInTest extends AppTestCase
{
    use Factories;
    use ResetDatabase;

    private const array ENV = ['IDENTITY_REQUIRED', 'DEV_IDENTITY', 'LIBRARY_OWNER'];

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $_SERVER['IDENTITY_REQUIRED'] = 'true';
        $_SERVER['LIBRARY_OWNER'] = 'alice';
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (self::ENV as $name) {
            unset($_SERVER[$name]);
        }

        parent::tearDown();
    }

    public function test_parses_the_subject_forwarded_by_traefik(): void
    {
        $identity = CertificateIdentity::fromHeader('Subject%3D%22OU%3Dmember%2CCN%3Dbob-b%22');

        $this->assertNotNull($identity);
        $this->assertSame('member', $identity->role);
        $this->assertSame('bob-b', $identity->name);
        $this->assertSame('bob_b', $identity->username());
        $this->assertNull(CertificateIdentity::fromHeader('Subject%3D%22CN%3Ddevice1%22'));
        $this->assertNull(CertificateIdentity::fromHeader('Subject%3D%22OU%3Downer%2CCN%3Dbob%22'));
        $this->assertNull(CertificateIdentity::fromHeader(null));
    }

    public function test_admin_certificate_creates_an_admin_account(): void
    {
        // The visit that creates the account loads the page again (cached counters).
        $this->as('admin', 'alice', Request::METHOD_GET, '/admin');
        $this->assertResponseRedirects('/admin');

        $this->as('admin', 'alice', Request::METHOD_GET, '/admin');
        $this->assertResponseIsSuccessful();
        $user = $this->user('alice');
        $this->assertNotNull($user);
        $this->assertTrue($user->isAdmin());
    }

    public function test_member_reads_the_owner_catalog(): void
    {
        $this->as('admin', 'alice', Request::METHOD_GET, '/collections');
        CollectionFactory::createOne(['title' => 'Board games', 'owner' => $this->user('alice')]);

        $this->as('member', 'bob', Request::METHOD_GET, '/collections');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Board games');
        $this->assertSelectorExists('body.read-only');
        $this->assertNull($this->user('bob'), 'members do not get an account of their own');
    }

    public function test_member_changes_are_refused_and_counted(): void
    {
        $this->ownerSignsIn();
        $this->as('member', 'bob', Request::METHOD_GET, '/collections/add');
        $this->assertResponseStatusCodeSame(403);

        $this->as('member', 'bob', Request::METHOD_POST, '/collections/add');
        $this->assertResponseStatusCodeSame(403);

        // Koillection answers 404 to refused pages (AccessDeniedListener); still counted.
        $this->as('member', 'bob', Request::METHOD_GET, '/admin');
        $this->assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        $metrics = $this->metrics();
        $this->assertStringContainsString('homelab_authz_denied_total{reason="forbidden",action="app_collection_add",user="bob",role="member"} 2', $metrics);
        $this->assertStringContainsString('homelab_authz_denied_total{reason="forbidden",action="app_admin_index",user="bob",role="member"} 1', $metrics);
    }

    public function test_member_can_still_search(): void
    {
        $this->ownerSignsIn();
        $this->as('member', 'bob', Request::METHOD_GET, '/search');

        $this->assertResponseIsSuccessful();
    }

    public function test_request_without_a_person_certificate_is_refused_and_not_counted(): void
    {
        $this->client->request(Request::METHOD_GET, '/collections', server: [
            'HTTP_X_FORWARDED_TLS_CLIENT_CERT_INFO' => 'Subject%3D%22CN%3Ddevice1%22',
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request(Request::METHOD_GET, '/collections');
        $this->assertResponseStatusCodeSame(403);

        $this->assertStringNotContainsString('homelab_authz_denied_total{', $this->metrics());
    }

    public function test_dev_identity_is_ignored_when_the_header_is_required(): void
    {
        $_SERVER['DEV_IDENTITY'] = 'admin:alice';

        $this->client->request(Request::METHOD_GET, '/collections');

        $this->assertResponseStatusCodeSame(403);
    }

    public function test_dev_identity_signs_in_without_traefik(): void
    {
        unset($_SERVER['IDENTITY_REQUIRED']);
        $_SERVER['DEV_IDENTITY'] = 'admin:alice';

        $this->client->request(Request::METHOD_GET, '/collections');
        $this->assertResponseRedirects('/collections');

        $this->client->request(Request::METHOD_GET, '/collections');
        $this->assertResponseIsSuccessful();
    }

    public function test_password_pages_are_gone(): void
    {
        $this->ownerSignsIn();
        $this->as('admin', 'alice', Request::METHOD_GET, '/first-connection');
        $this->assertResponseStatusCodeSame(404);

        $this->as('admin', 'alice', Request::METHOD_GET, '/register');
        $this->assertResponseStatusCodeSame(404);

        $this->as('admin', 'alice', Request::METHOD_GET, '/');
        $this->assertResponseRedirects('/collections');
    }

    public function test_metrics_only_on_the_metrics_listener(): void
    {
        $this->ownerSignsIn();
        $this->as('admin', 'alice', Request::METHOD_GET, '/metrics');
        $this->assertResponseStatusCodeSame(404);

        $this->assertStringContainsString('homelab_inventory_up 1', $this->metrics());
    }

    public function test_health_answers_without_anyone_signed_in(): void
    {
        $this->client->request(Request::METHOD_GET, '/healthz');

        $this->assertResponseIsSuccessful();
    }

    /**
     * First visit of the owner: creates the account (and is answered with a reload).
     */
    private function ownerSignsIn(): void
    {
        $this->as('admin', 'alice', Request::METHOD_GET, '/collections');
        $this->assertResponseRedirects('/collections');
    }

    private function as(string $role, string $name, string $method, string $uri): void
    {
        $this->client->request($method, $uri, server: [
            'HTTP_X_FORWARDED_TLS_CLIENT_CERT_INFO' => rawurlencode(\sprintf('Subject="OU=%s,CN=%s"', $role, $name)),
        ]);
    }

    private function metrics(): string
    {
        $this->client->request(Request::METHOD_GET, '/metrics', server: ['HOMELAB_METRICS_LISTENER' => '1']);
        $this->assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function user(string $username): ?User
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();

        return $manager->getRepository(User::class)->findOneBy(['username' => $username]);
    }
}
