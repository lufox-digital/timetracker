<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Tables for the OAuth authorization server in front of the MCP endpoint (ADR-030).
 *
 * An approved client is a row in `api_tokens` that names its client and has no
 * token of its own, so `token_hash` becomes nullable. A client id is a URL, whose
 * path is case-sensitive, hence the binary collation. The issued codes, access
 * tokens and refresh tokens live in `oauth_tokens`, as SHA-256 hashes.
 */
final class Version20261224_AddOAuthServer extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Add oauth_clients and oauth_tokens, and link api_tokens to an OAuth client (ADR-030)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS oauth_clients (
                id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                name VARCHAR(100) NOT NULL,
                redirect_uris JSON NOT NULL,
                fetched_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS oauth_tokens (
                id INT AUTO_INCREMENT NOT NULL,
                api_token_id INT NOT NULL,
                kind VARCHAR(16) NOT NULL,
                token_hash VARCHAR(64) NOT NULL,
                scopes JSON NOT NULL,
                expires_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                revoked_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                UNIQUE INDEX uniq_oauth_token_hash (token_hash),
                INDEX idx_oauth_token_connection (api_token_id),
                PRIMARY KEY(id),
                CONSTRAINT FK_oauth_tokens_api_token FOREIGN KEY (api_token_id) REFERENCES api_tokens (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE api_tokens
                MODIFY token_hash VARCHAR(64) DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS oauth_client_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
                ADD INDEX IF NOT EXISTS idx_api_token_oauth_client (oauth_client_id),
                ADD CONSTRAINT FK_api_tokens_oauth_client FOREIGN KEY IF NOT EXISTS (oauth_client_id) REFERENCES oauth_clients (id) ON DELETE CASCADE
            SQL);
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE oauth_tokens');
        // The old column cannot hold a connection, which has no token of its own.
        $this->addSql('DELETE FROM api_tokens WHERE oauth_client_id IS NOT NULL');
        $this->addSql('ALTER TABLE api_tokens DROP FOREIGN KEY FK_api_tokens_oauth_client');
        $this->addSql('ALTER TABLE api_tokens DROP INDEX idx_api_token_oauth_client, DROP oauth_client_id, MODIFY token_hash VARCHAR(64) NOT NULL');
        $this->addSql('DROP TABLE oauth_clients');
    }
}
