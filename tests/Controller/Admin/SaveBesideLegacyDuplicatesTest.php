<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Team, activity and customer names and user abbreviations carry no unique
 * index, so older data can hold two records with the same value. An update's
 * uniqueness check must exclude the record itself (#1074): the DTO validators
 * grandfather an unchanged value, and the team and activity save actions' own
 * duplicate check must do the same, or editing the second record of such a pair
 * fails with "already exists" although its name did not change. A check that
 * meets two legacy rows must report a violation, not fail with a 500.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveBesideLegacyDuplicatesTest extends AbstractWebTestCase
{
    public function testTeamUpdateWithUnchangedNameSucceedsBesideALegacyDuplicate(): void
    {
        $secondId = $this->insertDuplicatePair('teams', ['name' => 'Legacy Twin Team', 'lead_user_id' => 1]);

        $this->postJson('/team/save', ['id' => $secondId, 'name' => 'Legacy Twin Team', 'lead_user_id' => 2]);

        $this->assertStatusCode(200);
        self::assertSame(2, $this->intOf('SELECT lead_user_id FROM teams WHERE id = ?', [$secondId]));
    }

    public function testTeamRenameOntoAnExistingNameIsStillRejected(): void
    {
        $secondId = $this->insertDuplicatePair('teams', ['name' => 'Legacy Twin Team', 'lead_user_id' => 1]);
        $this->db()->insert('teams', ['name' => 'Other Team Name', 'lead_user_id' => 1]);

        $this->postJson('/team/save', ['id' => $secondId, 'name' => 'Other Team Name', 'lead_user_id' => 1]);

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertSame('Legacy Twin Team', $this->db()->fetchOne('SELECT name FROM teams WHERE id = ?', [$secondId]));
    }

    public function testActivityUpdateWithUnchangedNameSucceedsBesideALegacyDuplicate(): void
    {
        $secondId = $this->insertDuplicatePair('activities', ['name' => 'Legacy Twin Activity', 'needs_ticket' => 0, 'factor' => 1]);

        $this->postJson('/activity/save', ['id' => $secondId, 'name' => 'Legacy Twin Activity', 'needsTicket' => true, 'factor' => 1.0]);

        $this->assertStatusCode(200);
        self::assertSame(1, $this->intOf('SELECT needs_ticket FROM activities WHERE id = ?', [$secondId]));
    }

    public function testActivityRenameOntoAnExistingNameIsStillRejected(): void
    {
        $secondId = $this->insertDuplicatePair('activities', ['name' => 'Legacy Twin Activity', 'needs_ticket' => 0, 'factor' => 1]);
        $this->db()->insert('activities', ['name' => 'Other Activity Name', 'needs_ticket' => 0, 'factor' => 1]);

        $this->postJson('/activity/save', ['id' => $secondId, 'name' => 'Other Activity Name', 'needsTicket' => false, 'factor' => 1.0]);

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertSame('Legacy Twin Activity', $this->db()->fetchOne('SELECT name FROM activities WHERE id = ?', [$secondId]));
    }

    /**
     * Customers and users.abbr carry no unique index either. Renaming a record
     * onto a value that two legacy records share must be a validation error, not
     * a 500 from a uniqueness query that expected at most one row.
     */
    public function testCustomerRenameOntoALegacyDuplicatedNameIsAValidationError(): void
    {
        $this->insertDuplicatePair('customers', ['name' => 'Legacy Twin Customer', 'active' => 1, 'global' => 1]);
        $this->db()->insert('customers', ['name' => 'Solo Customer', 'active' => 1, 'global' => 1]);
        $soloId = $this->lastId();

        $this->postJson('/customer/save', ['id' => $soloId, 'name' => 'Legacy Twin Customer', 'active' => true, 'global' => true, 'teams' => []]);

        $this->assertStatusCode(422);
        self::assertSame('Solo Customer', $this->db()->fetchOne('SELECT name FROM customers WHERE id = ?', [$soloId]));
    }

    public function testUserAbbrChangeOntoALegacyDuplicatedAbbrIsAValidationError(): void
    {
        // The fixture users 2 (developer) and 4 already share the abbreviation NPL.
        self::assertSame(2, $this->intOf("SELECT COUNT(*) FROM users WHERE abbr = 'NPL'"));

        $this->postJson('/user/save', ['id' => 5, 'username' => 'noContract', 'abbr' => 'NPL', 'type' => 'ADMIN', 'locale' => 'de', 'active' => true, 'teams' => [1]]);

        $this->assertStatusCode(422);
        self::assertSame('NCO', $this->db()->fetchOne('SELECT abbr FROM users WHERE id = 5'));
    }

    /**
     * Insert the same row twice (a legacy duplicate) and return the second id.
     *
     * @param array<string, int|string> $row
     */
    private function insertDuplicatePair(string $table, array $row): int
    {
        $this->db()->insert($table, $row);
        $this->db()->insert($table, $row);

        return $this->lastId();
    }

    private function lastId(): int
    {
        $id = $this->db()->lastInsertId();
        self::assertIsNumeric($id);

        return (int) $id;
    }

    private function db(): Connection
    {
        self::assertNotNull($this->connection);

        return $this->connection;
    }

    /**
     * @param list<mixed> $params
     */
    private function intOf(string $sql, array $params = []): int
    {
        $value = $this->db()->fetchOne($sql, $params);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postJson(string $uri, array $payload): void
    {
        $this->client->request(Request::METHOD_POST, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
