<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nota facoltativa sulle pizze ordinate. ADD COLUMN a mano per non ricreare la tabella pizzas.
 */
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Nota delle pizze ordinate (pizzas.note)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pizzas ADD COLUMN note VARCHAR(200) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pizzas DROP COLUMN note');
    }
}
