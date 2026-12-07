<?php

declare(strict_types=1);

namespace App\Security\Identity;

/**
 * Who is asking, as told by the client certificate.
 *
 * Traefik checks the certificate against the lab CA and forwards its subject in the
 * X-Forwarded-Tls-Client-Cert-Info header (passTLSClientCert middleware), URL-encoded:
 * Subject%3D%22OU%3Dadmin%2CCN%3Dalice%22. The OU is the role, the CN the person.
 * Device and probe certificates have no OU and are not people: they get no identity.
 */
final readonly class CertificateIdentity
{
    public const string HEADER = 'X-Forwarded-Tls-Client-Cert-Info';

    public const string ROLE_ADMIN = 'admin';

    public const string ROLE_MEMBER = 'member';

    private const string SUBJECT = '/^Subject="OU=(admin|member),CN=([a-z][a-z0-9-]{0,31})"(?:[;,]|$)/';

    public function __construct(
        public string $role,
        public string $name,
    ) {
    }

    public static function fromHeader(?string $header): ?self
    {
        if (null === $header || '' === $header) {
            return null;
        }

        if (1 !== preg_match(self::SUBJECT, rawurldecode($header), $matches)) {
            return null;
        }

        return new self($matches[1], $matches[2]);
    }

    /**
     * DEV_IDENTITY=role:name, for running the app without Traefik.
     */
    public static function fromDevValue(?string $value): ?self
    {
        if (null === $value || 1 !== preg_match('/^(admin|member):([a-z][a-z0-9-]{0,31})$/', $value, $matches)) {
            return null;
        }

        return new self($matches[1], $matches[2]);
    }

    public function isAdmin(): bool
    {
        return self::ROLE_ADMIN === $this->role;
    }

    /**
     * Koillection usernames are [a-z0-9_]{2,32}; certificate names may hold dashes.
     */
    public function username(): string
    {
        return str_pad(str_replace('-', '_', $this->name), 2, '_');
    }
}
