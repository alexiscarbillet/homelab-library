<?php

declare(strict_types=1);

namespace App\Migrations\Mysql;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '[Mysql] Add koi_authz_denial, the counter of refused requests (homelab_authz_denied_total).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Mysql or Mariadb migration only. Skipped.');

        $this->addSql('CREATE TABLE koi_authz_denial (id CHAR(36) NOT NULL, reason VARCHAR(32) NOT NULL, action VARCHAR(128) NOT NULL, username VARCHAR(32) NOT NULL, role VARCHAR(16) NOT NULL, total INT NOT NULL, UNIQUE INDEX uniq_authz_denial (reason, action, username, role), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(true, 'Always move forward.');
    }
}
