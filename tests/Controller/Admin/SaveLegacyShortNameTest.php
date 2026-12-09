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
 * Names shorter than three characters exist although the save DTOs require
 * three: v4 had no length rule for activities and teams, and the Jira/Tempo
 * sync creates customers and shadow users without one. Such a record must stay
 * editable while its name is unchanged; a new or changed name still needs three
 * characters (#1071 sweep, the grandfathering rule in src/AGENTS.md).
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveLegacyShortNameTest extends AbstractWebTestCase
{
    public function testActivityWithAnUnchangedShortNameCanBeSaved(): void
    {
        $this->db()->insert('activities', ['name' => 'QA', 'needs_ticket' => 0, 'factor' => 1]);
        $id = $this->lastId();

        $this->postJson('/activity/save', ['id' => $id, 'name' => 'QA', 'needsTicket' => true, 'factor' => 1.0]);

        $this->assertStatusCode(200);
        self::assertSame(1, $this->intOf('SELECT needs_ticket FROM activities WHERE id = ?', [$id]));
    }

    public function testActivityRenameToAShortNameIsRejected(): void
    {
        $this->db()->insert('activities', ['name' => 'QA', 'needs_ticket' => 0, 'factor' => 1]);
        $id = $this->lastId();

        $this->postJson('/activity/save', ['id' => $id, 'name' => 'QB', 'needsTicket' => false, 'factor' => 1.0]);

        $this->assertStatusCode(422);
        self::assertSame('QA', $this->db()->fetchOne('SELECT name FROM activities WHERE id = ?', [$id]));
    }

    public function testNewActivityWithAShortNameIsRejected(): void
    {
        $this->postJson('/activity/save', ['id' => 0, 'name' => 'QC', 'needsTicket' => false, 'factor' => 1.0]);

        $this->assertStatusCode(422);
        self::assertSame(0, $this->intOf("SELECT COUNT(*) FROM activities WHERE name = 'QC'"));
    }

    public function testTeamWithAnUnchangedShortNameCanBeSaved(): void
    {
        $this->db()->insert('teams', ['name' => 'IT', 'lead_user_id' => 1]);
        $id = $this->lastId();

        $this->postJson('/team/save', ['id' => $id, 'name' => 'IT', 'lead_user_id' => 2]);

        $this->assertStatusCode(200);
        self::assertSame(2, $this->intOf('SELECT lead_user_id FROM teams WHERE id = ?', [$id]));
    }

    public function testTeamRenameToAShortNameIsRejected(): void
    {
        $this->db()->insert('teams', ['name' => 'IT', 'lead_user_id' => 1]);
        $id = $this->lastId();

        $this->postJson('/team/save', ['id' => $id, 'name' => 'IS', 'lead_user_id' => 1]);

        $this->assertStatusCode(422);
        self::assertSame('IT', $this->db()->fetchOne('SELECT name FROM teams WHERE id = ?', [$id]));
    }

    public function testNewTeamWithAShortNameIsRejected(): void
    {
        $this->postJson('/team/save', ['id' => 0, 'name' => 'OP', 'lead_user_id' => 1]);

        $this->assertStatusCode(422);
        self::assertSame(0, $this->intOf("SELECT COUNT(*) FROM teams WHERE name = 'OP'"));
    }

    public function testCustomerWithAnUnchangedShortNameCanBeSaved(): void
    {
        // As CustomerUpserter creates it from a Tempo/Jira customer name.
        $this->db()->insert('customers', ['name' => '3M', 'active' => 1, 'global' => 1]);
        $id = $this->lastId();

        $this->postJson('/customer/save', ['id' => $id, 'name' => '3M', 'active' => false, 'global' => true, 'teams' => []]);

        $this->assertStatusCode(200);
        self::assertSame(0, $this->intOf('SELECT active FROM customers WHERE id = ?', [$id]));
    }

    public function testCustomerRenameToAShortNameIsRejected(): void
    {
        $this->db()->insert('customers', ['name' => '3M', 'active' => 1, 'global' => 1]);
        $id = $this->lastId();

        $this->postJson('/customer/save', ['id' => $id, 'name' => '3N', 'active' => true, 'global' => true, 'teams' => []]);

        $this->assertStatusCode(422);
        self::assertSame('3M', $this->db()->fetchOne('SELECT name FROM customers WHERE id = ?', [$id]));
    }

    public function testNewCustomerWithAShortNameIsRejected(): void
    {
        $this->postJson('/customer/save', ['id' => 0, 'name' => '3P', 'active' => true, 'global' => true, 'teams' => []]);

        $this->assertStatusCode(422);
        self::assertSame(0, $this->intOf("SELECT COUNT(*) FROM customers WHERE name = '3P'"));
    }

    public function testUserWithAnUnchangedShortUsernameCanBeSaved(): void
    {
        // As JiraAuthorMapper creates a shadow user from a short Jira author name.
        $this->db()->update('users', ['username' => 'Al'], ['id' => 5]);

        $this->postJson('/user/save', $this->userPayload('Al'));

        $this->assertStatusCode(200);
        self::assertSame('XYZ', $this->db()->fetchOne('SELECT abbr FROM users WHERE id = 5'));
    }

    public function testUserRenameToAShortUsernameIsRejected(): void
    {
        $this->postJson('/user/save', $this->userPayload('Bo'));

        $this->assertStatusCode(422);
        self::assertSame('noContract', $this->db()->fetchOne('SELECT username FROM users WHERE id = 5'));
    }

    /**
     * Fixture user 5 (noContract) with a new abbreviation, so a 200 is visible.
     *
     * @return array<string, mixed>
     */
    private function userPayload(string $username): array
    {
        return ['id' => 5, 'username' => $username, 'abbr' => 'XYZ', 'type' => 'ADMIN', 'locale' => 'de', 'active' => true, 'teams' => [1]];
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
