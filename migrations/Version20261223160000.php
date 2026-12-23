<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Exercise.reactivatedAt so a reactivation restarts the staleness clock.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exercise ADD reactivated_at DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exercise DROP reactivated_at');
    }
}
