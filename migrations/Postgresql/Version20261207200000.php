<?php

declare(strict_types=1);

namespace App\Migrations\Postgresql;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '[Postgresql] Add koi_authz_denial, the counter of refused requests (homelab_authz_denied_total).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Postgresql migration only. Skipped.');

        $this->addSql('CREATE TABLE koi_authz_denial (id CHAR(36) NOT NULL, reason VARCHAR(32) NOT NULL, action VARCHAR(128) NOT NULL, username VARCHAR(32) NOT NULL, role VARCHAR(16) NOT NULL, total INT NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_authz_denial ON koi_authz_denial (reason, action, username, role)');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(true, 'Always move forward.');
    }
}
