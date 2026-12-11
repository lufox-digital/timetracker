<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Entry;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

use function is_numeric;
use function json_decode;

/**
 * A booked entry whose ticket changes in the grid: its worklog on the old ticket is
 * deleted and a new one booked on the new ticket, and the entry is linked to the new
 * one (#1118).
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryTicketChangeTest extends AbstractWebTestCase
{
    private int $nextWorklogId = 42;

    /** @var list<int> */
    private array $deletedWorklogs = [];

    public function testATicketChangeLinksTheEntryToTheWorklogBookedOnTheNewTicket(): void
    {
        $this->logInSession('unittest');
        $this->stubJira();
        $connection = $this->connection();
        $connection->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $connection->executeStatement("UPDATE projects SET ticket_system = 1, jira_id = 'EXT' WHERE id = 1");
        $created = $this->save(['ticket' => 'EXT-1']);
        self::assertSame(42, $this->storedWorklogId($created['id']));

        $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-2']);

        self::assertSame([42], $this->deletedWorklogs, 'the worklog on the old ticket is deleted');
        self::assertSame(43, $this->storedWorklogId($created['id']), 'the entry names the worklog on the new ticket');
    }

    private function stubJira(): void
    {
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry): void {
            if (null === $entry->getWorklogId()) {
                $entry->setWorklogId($this->nextWorklogId++);
            }

            $entry->setSyncedToTicketsystem(true);
        });
        $api->method('deleteEntryJiraWorkLog')->willReturnCallback(function (Entry $entry): bool {
            $this->deletedWorklogs[] = (int) $entry->getWorklogId();
            $entry->setWorklogId(null);

            return true;
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function storedWorklogId(int $id): ?int
    {
        $value = $this->connection()->fetchOne('SELECT worklog_id FROM entries WHERE id = ?', [$id]);

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param array<string, string|int> $overrides
     *
     * @return array{id: int, version: int}
     */
    private function save(array $overrides): array
    {
        $this->client->request(Request::METHOD_POST, '/tracking/save', $overrides + [
            'date' => '2024-03-13',
            'start' => '09:00:00',
            'end' => '10:00:00',
            'project_id' => 1,
            'customer_id' => 1,
            'activity_id' => 1,
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertStatusCode(200);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertIsArray($data['result'] ?? null);
        $id = $data['result']['id'];
        $version = $data['result']['version'];
        self::assertIsInt($id);
        self::assertIsInt($version);

        return ['id' => $id, 'version' => $version];
    }
}
