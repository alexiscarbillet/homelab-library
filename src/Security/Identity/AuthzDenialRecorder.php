<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Uid\Uuid;

/**
 * Counts a refused request and logs it, for the AppAuthorizationDenied alert.
 *
 * Same labels and log line as the other lab apps: reason (read_only, role, no_identity),
 * action (the route), user and role (from the certificate).
 */
final readonly class AuthzDenialRecorder
{
    public const string RECORDED_ATTRIBUTE = '_homelab_authz_recorded';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function record(string $reason, string $action, ?CertificateIdentity $identity): void
    {
        $username = substr($identity?->name ?? 'unknown', 0, 32);
        $role = $identity?->role ?? 'none';
        $action = substr('' !== $action ? $action : 'unknown', 0, 128);

        $line = json_encode([
            'event' => 'authz_denied',
            'reason' => $reason,
            'action' => $action,
            'user' => $username,
            'role' => $role,
        ], \JSON_UNESCAPED_SLASHES);
        file_put_contents('php://stderr', $line . "\n");

        try {
            $this->increment($reason, $action, $username, $role);
        } catch (\Throwable) {
            // The refusal itself must not fail because the counter could not be written.
        }
    }

    /**
     * @return list<array{reason: string, action: string, username: string, role: string, total: int}>
     */
    public function totals(): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT reason, action, username, role, total FROM koi_authz_denial ORDER BY reason, action, username, role'
            );
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'reason' => (string) $row['reason'],
            'action' => (string) $row['action'],
            'username' => (string) $row['username'],
            'role' => (string) $row['role'],
            'total' => (int) $row['total'],
        ], $rows);
    }

    private function increment(string $reason, string $action, string $username, string $role): void
    {
        $where = ['reason' => $reason, 'action' => $action, 'username' => $username, 'role' => $role];
        $update = 'UPDATE koi_authz_denial SET total = total + 1 WHERE reason = :reason AND action = :action AND username = :username AND role = :role';

        if ($this->connection->executeStatement($update, $where) > 0) {
            return;
        }

        try {
            $this->connection->insert('koi_authz_denial', ['id' => Uuid::v7()->toRfc4122(), ...$where, 'total' => 1]);
        } catch (UniqueConstraintViolationException) {
            // Another worker inserted the row in between.
            $this->connection->executeStatement($update, $where);
        }
    }
}
