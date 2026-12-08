<?php

declare(strict_types=1);

namespace App\Tests\App\Security;

use App\Repository\CollectionRepository;
use App\Repository\UserRepository;
use App\Tests\AppTestCase;
use App\Tests\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class FirstConnectionTest extends AppTestCase
{
    use Factories;
    use ResetDatabase;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->followRedirects();
    }

    public function test_redirected_to_first_connection_if_no_user(): void
    {
        // Arrange

        // Act
        $this->client->request(Request::METHOD_GET, '');

        // Assert
        $this->assertRouteSame('app_security_first_connection');
    }

    public function test_can_complete_first_connection(): void
    {
        // Arrange

        // Act
        $this->client->request(Request::METHOD_GET, '/first-connection');
        $this->client->submitForm('Submit', [
            'user[username]' => 'Stitch',
            'user[email]' => 'stitch@example.com',
            'user[plainPassword][first]' => 'password1234',
            'user[plainPassword][second]' => 'password1234',
            'user[timezone]' => 'Pacific/Honolulu',
        ]);

        // Assert
        $this->assertRouteSame('app_collection_index');

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'Stitch']);
        $collections = static::getContainer()
            ->get(CollectionRepository::class)
            ->findBy(['owner' => $user], ['title' => 'ASC'])
        ;

        // ORDER BY title depends on the collation (GBA/GameCube swap between databases).
        $titles = array_map(static fn($collection): ?string => $collection->getTitle(), $collections);
        sort($titles);
        $this->assertSame(
            ['DS Games', 'Ebooks', 'GBA Games', 'GameCube Games', 'Nintendo Switch Games', 'PSP Games', 'Wii Games'],
            $titles
        );
    }

    public function test_cant_redo_first_connection(): void
    {
        // Arrange
        UserFactory::createOne();

        // Act
        $this->client->request(Request::METHOD_GET, '/first-connection');

        // Assert
        $this->assertRouteSame('app_security_login');
    }
}
