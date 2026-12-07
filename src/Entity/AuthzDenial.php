<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Count of refused requests, per reason, action, person and role.
 *
 * PHP forgets everything between requests and runs in several workers, so the
 * counter behind homelab_authz_denied_total lives in the database. The set of
 * rows is bounded: reasons and roles are fixed lists, actions are route names.
 * Written with DBAL by AuthzDenialRecorder; mapped here so the schema knows it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'koi_authz_denial')]
#[ORM\UniqueConstraint(name: 'uniq_authz_denial', columns: ['reason', 'action', 'username', 'role'])]
class AuthzDenial
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36, options: ['fixed' => true])]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $reason;

    #[ORM\Column(type: Types::STRING, length: 128)]
    private string $action;

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $username;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $role;

    #[ORM\Column(type: Types::INTEGER)]
    private int $total = 0;

    public function getId(): string
    {
        return $this->id;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getTotal(): int
    {
        return $this->total;
    }
}
