<?php

declare(strict_types=1);

namespace App\Security\Identity;

use App\Entity\User;
use App\Enum\RoleEnum;
use App\Repository\UserRepository;
use App\Service\DefaultLibraryCollections;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Signs people in from their lab client certificate (see IdentityMode).
 *
 * - OU=admin: their own account, created on first visit with ROLE_ADMIN. Admins do everything.
 * - OU=member: the library owner's account (LIBRARY_OWNER), read-only. The library is one
 *   shared catalog; members browse it but every change is refused (ReadOnlyIdentityListener).
 *
 * Accounts made here have no usable password: the password sign-in, first connection and
 * registration pages are switched off while this mode is on.
 */
final class CertificateAuthenticator extends AbstractAuthenticator
{
    public const string ROLE_READONLY = 'ROLE_READONLY';

    /** Requests that must answer without a person: kubelet probes. */
    private const array ANONYMOUS_PATHS = ['/healthz'];

    /**
     * The identity of the request being authenticated: authenticate() and createToken()
     * run one after the other in the same request (also in FrankenPHP worker mode).
     */
    private ?CertificateIdentity $lastIdentity = null;

    /** Whether authenticate() just created the account (see onAuthenticationSuccess). */
    private bool $created = false;

    public function __construct(
        private readonly IdentityMode $identityMode,
        private readonly UserRepository $userRepository,
        private readonly ManagerRegistry $managerRegistry,
        private readonly DefaultLibraryCollections $defaultLibraryCollections,
    ) {
    }

    #[\Override]
    public function supports(Request $request): ?bool
    {
        return $this->identityMode->isEnabled()
            && !\in_array($request->getPathInfo(), self::ANONYMOUS_PATHS, true)
            && !$this->isMetricsListener($request);
    }

    #[\Override]
    public function authenticate(Request $request): Passport
    {
        $this->lastIdentity = null;
        $this->created = false;
        $identity = $this->identityMode->identityFrom($request);
        if (!$identity instanceof CertificateIdentity) {
            throw new CustomUserMessageAuthenticationException('A household certificate (OU=admin or OU=member) is required.');
        }

        $request->attributes->set(IdentityMode::REQUEST_ATTRIBUTE, $identity);
        $this->lastIdentity = $identity;

        if ($identity->isAdmin()) {
            $username = $identity->username();
        } else {
            $owner = $this->identityMode->ownerName();
            if (null === $owner) {
                throw new CustomUserMessageAuthenticationException('LIBRARY_OWNER is not set: members have no catalog to see.');
            }

            // The owner is an admin; the member still only gets a read-only token (createToken).
            $username = (new CertificateIdentity(CertificateIdentity::ROLE_ADMIN, $owner))->username();
        }

        return new SelfValidatingPassport(new UserBadge($username, fn (): User => $this->findOrCreateAdmin($username)));
    }

    #[\Override]
    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        $identity = $this->lastIdentity;

        $roles = null !== $identity && !$identity->isAdmin()
            ? [RoleEnum::ROLE_USER, self::ROLE_READONLY]
            : $user->getRoles();

        return new PostAuthenticationToken($user, $firewallName, $roles);
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // The new account's default collections get their cached counters when this response
        // ends (RefreshCachedValuesQueueListener); pages render them, so load the page again.
        if ($this->created && $request->isMethodSafe() && !str_starts_with($request->getPathInfo(), '/api')) {
            $this->created = false;

            return new RedirectResponse($request->getRequestUri());
        }

        return null;
    }

    #[\Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Not counted as a refusal: without a person's certificate there is nobody to blame
        // (device and probe certificates; probes use /healthz).
        $message = strtr($exception->getMessageKey(), $exception->getMessageData());

        if (str_starts_with($request->getPathInfo(), '/api')) {
            return new JsonResponse(['error' => $message], Response::HTTP_FORBIDDEN);
        }

        return new Response($message, Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * The metrics listener (docker/Caddyfile, METRICS_PORT) is reached by vmagent with no
     * certificate. Caddy sets HOMELAB_METRICS_LISTENER there; a client cannot set it (headers
     * only reach PHP as HTTP_*), unlike the port in the Host header.
     */
    public function isMetricsListener(Request $request): bool
    {
        return '1' === (string) $request->server->get('HOMELAB_METRICS_LISTENER');
    }

    private function findOrCreateAdmin(string $username): User
    {
        $manager = $this->managerRegistry->getManager();
        $user = $this->userRepository->findOneBy(['username' => $username]);

        if (!$user instanceof User) {
            $user = (new User())
                ->setUsername($username)
                ->setEmail($username . '@lab.internal')
                ->setPassword('!certificate-only')
                ->setEnabled(true)
                ->setTimezone(date_default_timezone_get())
                ->addRole(RoleEnum::ROLE_ADMIN)
            ;
            $manager->persist($user);
            $this->defaultLibraryCollections->createFor($user);
            $manager->flush();
            $this->created = true;
        } elseif (!$user->isAdmin()) {
            $user->addRole(RoleEnum::ROLE_ADMIN);
            $manager->flush();
        }

        return $user;
    }
}
