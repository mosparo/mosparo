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
        $this->addSql('CREATE TEMPORARY TABLE __temp__user AS SELECT id, email, roles, password, googleAuthenticatorSecret, backup_codes, config_values, auth_source, auth_method, user_handle FROM user');
        $this->addSql('DROP TABLE user');
        $this->addSql('CREATE TABLE user (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, email VARCHAR(180) NOT NULL, roles CLOB NOT NULL, password VARCHAR(255) DEFAULT NULL, googleAuthenticatorSecret CLOB DEFAULT NULL, backup_codes CLOB NOT NULL, config_values CLOB NOT NULL, auth_source SMALLINT DEFAULT NULL, auth_method VARCHAR(255) DEFAULT NULL, user_handle VARCHAR(255) DEFAULT NULL)');
        $this->addSql('INSERT INTO user (id, email, roles, password, googleAuthenticatorSecret, backup_codes, config_values, auth_source, auth_method, user_handle) SELECT id, email, roles, password, googleAuthenticatorSecret, backup_codes, config_values, auth_source, auth_method, user_handle FROM __temp__user');
        $this->addSql('DROP TABLE __temp__user');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8D93D649E7927C74 ON user (email)');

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

        $this->addSql('CREATE TEMPORARY TABLE __temp__user AS SELECT id, email, roles, password, googleAuthenticatorSecret, backup_codes, config_values, auth_source, auth_method, user_handle FROM "user"');
        $this->addSql('DROP TABLE "user"');
        $this->addSql('CREATE TABLE "user" (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, email VARCHAR(180) NOT NULL, roles CLOB NOT NULL, password VARCHAR(255) DEFAULT NULL, googleAuthenticatorSecret VARCHAR(255) DEFAULT NULL, backup_codes CLOB NOT NULL, config_values CLOB NOT NULL, auth_source SMALLINT DEFAULT NULL, auth_method VARCHAR(255) DEFAULT NULL, user_handle VARCHAR(255) DEFAULT NULL)');
        $this->addSql('INSERT INTO "user" (id, email, roles, password, googleAuthenticatorSecret, backup_codes, config_values, auth_source, auth_method, user_handle) SELECT id, email, roles, password, googleAuthenticatorSecret, backup_codes, config_values, auth_source, auth_method, user_handle FROM __temp__user');
        $this->addSql('DROP TABLE __temp__user');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8D93D649E7927C74 ON "user" (email)');
    }
}
