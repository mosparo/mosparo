<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261124102616 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE user CHANGE googleAuthenticatorSecret googleAuthenticatorSecret LONGTEXT DEFAULT NULL');

        // Encrypt the TOTP secrets that are still stored in plain text (values without "|").
        $rows = $this->connection->fetchAllAssociative("SELECT id, googleAuthenticatorSecret AS secret FROM user WHERE googleAuthenticatorSecret IS NOT NULL AND googleAuthenticatorSecret <> '' AND googleAuthenticatorSecret NOT LIKE '%|%'");
        foreach ($rows as $row) {
            $this->addSql('UPDATE user SET googleAuthenticatorSecret = ? WHERE id = ?', [
                $this->connection->convertToDatabaseValue($row['secret'], 'encrypted'),
                $row['id'],
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        // Decrypt the TOTP secrets (values with "|").
        $rows = $this->connection->fetchAllAssociative("SELECT id, googleAuthenticatorSecret AS secret FROM user WHERE googleAuthenticatorSecret IS NOT NULL AND googleAuthenticatorSecret <> '' AND googleAuthenticatorSecret LIKE '%|%'");
        foreach ($rows as $row) {
            $secret = $this->connection->convertToPHPValue($row['secret'], 'encrypted');
            $this->addSql('UPDATE user SET googleAuthenticatorSecret = ? WHERE id = ?', [
                $this->connection->convertToDatabaseValue($secret, 'string'),
                $row['id'],
            ]);
        }

        $this->addSql('ALTER TABLE `user` CHANGE googleAuthenticatorSecret googleAuthenticatorSecret VARCHAR(255) DEFAULT NULL');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
