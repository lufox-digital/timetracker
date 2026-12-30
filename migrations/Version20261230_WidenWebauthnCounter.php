<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Widen `webauthn_credentials.counter` to BIGINT (ADR-018 D3).
 *
 * The signature counter of a passkey is an unsigned 32-bit number, and INT holds
 * only its lower half: a sign-in with a higher counter fails when it is stored.
 * Stored counters keep their value. A release that maps the column as INT reads
 * and writes the wider column too, so a rollback of the code needs no down().
 */
final class Version20261230_WidenWebauthnCounter extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Widen webauthn_credentials.counter to BIGINT for the full range of the signature counter';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webauthn_credentials MODIFY counter BIGINT NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // INT cannot hold a higher counter. The lowered value still lets that
        // passkey pass the check for an increasing counter.
        $this->addSql('UPDATE webauthn_credentials SET counter = 2147483647 WHERE counter > 2147483647');
        $this->addSql('ALTER TABLE webauthn_credentials MODIFY counter INT NOT NULL');
    }
}
