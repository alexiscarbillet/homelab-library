<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Symfony\Component\HttpFoundation\Request;

/**
 * Whether people sign in with their lab certificate instead of a password.
 *
 * IDENTITY_REQUIRED=true: the header set by Traefik is trusted, and only that.
 * Otherwise DEV_IDENTITY=role:name signs everyone in as that person (local runs).
 * With neither, the upstream password sign-in is untouched.
 *
 * Read at request time, not at container build, so the same image serves both modes.
 */
final class IdentityMode
{
    public const string REQUEST_ATTRIBUTE = '_homelab_identity';

    public function isEnabled(): bool
    {
        return $this->isRequired() || null !== CertificateIdentity::fromDevValue(self::env('DEV_IDENTITY'));
    }

    public function isRequired(): bool
    {
        return \in_array(strtolower((string) self::env('IDENTITY_REQUIRED')), ['1', 'true', 'yes'], true);
    }

    public function identityFrom(Request $request): ?CertificateIdentity
    {
        if ($this->isRequired()) {
            return CertificateIdentity::fromHeader($request->headers->get(CertificateIdentity::HEADER));
        }

        return CertificateIdentity::fromDevValue(self::env('DEV_IDENTITY'));
    }

    /**
     * Whose catalog members see: the library belongs to one person (LIBRARY_OWNER).
     */
    public function ownerName(): ?string
    {
        $owner = self::env('LIBRARY_OWNER');

        return null !== $owner && 1 === preg_match('/^[a-z][a-z0-9-]{0,31}$/', $owner) ? $owner : null;
    }

    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
