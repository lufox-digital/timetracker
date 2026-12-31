<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Api\V2;

use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesTestEntries;
use Tests\Traits\MintsApiTokens;

use function json_decode;
use function sprintf;

/**
 * GET /api/v2/entries/{id} (ADR-022): one entry in the form of the v2 API.
 * 'unittest' is an admin, 'developer' (id 2) a developer.
 *
 * @internal
 */
final class GetEntryActionTest extends AbstractWebTestCase
{
    use CreatesTestEntries;
    use MintsApiTokens;

    public function testTheOwnerReadsTheEntry(): void
    {
        $entry = $this->createEntryFor('developer', ticket: 'SA-7', description: 'own entry');
        $this->logInSession('developer');

        $this->client->request(Request::METHOD_GET, sprintf('/api/v2/entries/%d', (int) $entry->getId()));

        $this->assertStatusCode(200);
        self::assertSame([
            'id' => $entry->getId(),
            'date' => '2026-07-06',
            'start' => '09:00',
            'end' => '10:00',
            'duration_minutes' => 60,
            'description' => 'own entry',
            'ticket' => 'SA-7',
            'ext_ticket' => null,
            'user_id' => 2,
            'customer_id' => 1,
            'project_id' => 1,
            'activity_id' => 1,
            'worklog_id' => null,
            'source' => 'human',
            'estimated' => false,
            'paired_entry_id' => null,
            'rule_owned' => null,
            'version' => 1,
        ], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testAnAdminReadsAForeignEntry(): void
    {
        $entry = $this->createEntryFor('developer');

        $this->client->request(Request::METHOD_GET, sprintf('/api/v2/entries/%d', (int) $entry->getId()));

        $this->assertStatusCode(200);
    }

    public function testAProjectLeadReadsAForeignEntry(): void
    {
        $entry = $this->createEntryFor('unittest');
        $this->testEntityManager()->getConnection()->executeStatement("UPDATE users SET type = 'PL' WHERE username = 'developer'");
        $this->testEntityManager()->clear();
        $this->logInSession('developer');

        $this->client->request(Request::METHOD_GET, sprintf('/api/v2/entries/%d', (int) $entry->getId()));

        $this->assertStatusCode(200);
    }

    public function testAForeignEntryIsNotFoundForADeveloper(): void
    {
        $entry = $this->createEntryFor('unittest');
        $this->logInSession('developer');

        $this->client->request(Request::METHOD_GET, sprintf('/api/v2/entries/%d', (int) $entry->getId()));
        $this->assertStatusCode(404);
        $foreign = $this->client->getResponse()->getContent();

        // The same answer as for an entry that does not exist.
        $this->client->request(Request::METHOD_GET, '/api/v2/entries/999999');
        $this->assertStatusCode(404);
        self::assertSame($foreign, $this->client->getResponse()->getContent());
        $this->assertMessage('Kein Eintrag für ID.');
    }

    public function testATokenNeedsEntriesRead(): void
    {
        $path = sprintf('/api/v2/entries/%d', (int) $this->createEntryFor('unittest')->getId());

        self::assertSame(200, $this->requestWithToken($path, $this->mintToken(['entries:read'])));
        self::assertSame(403, $this->requestWithToken($path, $this->mintToken(['reporting:read'])));
    }
}
