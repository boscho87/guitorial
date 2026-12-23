<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add User comeback reminder settings (days without practice, last sent).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD comeback_reminder_days INT DEFAULT 7 NOT NULL, ADD last_comeback_reminder_sent_at DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP comeback_reminder_days, DROP last_comeback_reminder_sent_at');
    }
}
