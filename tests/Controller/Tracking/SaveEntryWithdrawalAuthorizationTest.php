<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Dto\EntrySaveDto;
use App\Entity\Entry;
use App\Entity\User;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Repository\UserRepository;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Doctrine\DBAL\Connection;
use Tests\AbstractWebTestCase;
use Tests\Traits\ActsAsApiTokenUser;

use function is_numeric;
use function json_decode;

/**
 * #1137: a token save that re-attributes a booked human entry to the agent withdraws its
 * worklog (ADR-025 §7). When Jira refuses the user's token there, the save answer names the
 * Jira to reconnect, as it does for every other Jira call of the save (#911).
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryWithdrawalAuthorizationTest extends AbstractWebTestCase
{
    use ActsAsApiTokenUser;

    /** whether Jira refuses the token on the delete */
    private bool $refuses = true;

    /** @var list<int> worklog ids Jira deleted */
    private array $deleted = [];

    public function testARefusedTokenDuringTheWithdrawalAsksForTheReconnect(): void
    {
        $this->useToken(['entries:write']);
        $user = $this->tokenUser();
        $this->stubJira();
        $connection = $this->connection();
        $connection->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $connection->executeStatement("UPDATE projects SET ticket_system = 1, jira_id = 'EXT' WHERE id = 1");

        $created = $this->save($this->dto(source: 'human'), $user);
        self::assertIsArray($created['result']);
        self::assertIsInt($created['result']['id']);
        $entryId = $created['result']['id'];
        self::assertSame(42, $this->storedWorklogId($entryId));
        self::assertArrayNotHasKey('jiraAuthorization', $created);

        $reattributed = $this->save($this->dto(source: 'agent', id: $entryId), $user);

        self::assertSame([[
            'ticketSystemId' => 1,
            'ticketSystemName' => 'testSystem',
            'url' => '/jira/connect/1',
        ]], $reattributed['jiraAuthorization'] ?? null);
        self::assertSame(42, $this->storedWorklogId($entryId), 'the worklog is still in Jira, so the entry stays linked');
    }

    /**
     * The entry stays an agent entry linked to its worklog after the refusal. The first save
     * after the reconnect withdraws the worklog, since the sync never pushes agent entries.
     */
    public function testTheFirstSaveAfterTheReconnectWithdrawsTheWorklog(): void
    {
        $this->useToken(['entries:write']);
        $user = $this->tokenUser();
        $this->stubJira();
        $connection = $this->connection();
        $connection->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $connection->executeStatement("UPDATE projects SET ticket_system = 1, jira_id = 'EXT' WHERE id = 1");
        $created = $this->save($this->dto(source: 'human'), $user);
        self::assertIsArray($created['result']);
        self::assertIsInt($created['result']['id']);
        $entryId = $created['result']['id'];
        $this->save($this->dto(source: 'agent', id: $entryId), $user);
        self::assertSame(42, $this->storedWorklogId($entryId));

        $this->refuses = false;
        $resaved = $this->save($this->dto(source: 'agent', id: $entryId), $user);

        self::assertArrayNotHasKey('jiraAuthorization', $resaved);
        self::assertSame([42], $this->deleted);
        self::assertNull($this->storedWorklogId($entryId));
    }

    private function dto(string $source, ?int $id = null): EntrySaveDto
    {
        return new EntrySaveDto(
            id: $id,
            date: '2024-03-14',
            start: '09:00:00',
            end: '10:00:00',
            ticket: 'EXT-1',
            description: 'worklog withdrawal',
            project_id: 1,
            customer_id: 1,
            activity_id: 1,
            source: $source,
        );
    }

    private function stubJira(): void
    {
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(static function (Entry $entry): void {
            $entry->setWorklogId(42);
            $entry->setSyncedToTicketsystem(true);
        });
        $api->method('deleteEntryJiraWorkLog')->willReturnCallback(function (Entry $entry): bool {
            if ($this->refuses) {
                throw new JiraApiUnauthorizedException('401 - Unauthorized', 401, 'https://jira.example.com/authorize');
            }

            $this->deleted[] = (int) $entry->getWorklogId();

            return true;
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    /**
     * @return array<mixed>
     */
    private function save(EntrySaveDto $dto, User $user): array
    {
        $response = self::getContainer()->get(SaveEntryAction::class)($dto, $user);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }

    private function tokenUser(): User
    {
        $user = self::getContainer()->get(UserRepository::class)->find(1);
        self::assertInstanceOf(User::class, $user);

        return $user;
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
}
