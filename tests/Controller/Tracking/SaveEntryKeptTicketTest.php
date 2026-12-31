<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Entity\Entry;
use App\EventSubscriber\EntryEventSubscriber;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Closure;
use Doctrine\DBAL\Connection;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\SavesTrackingEntries;
use Throwable;

use function array_column;

/**
 * A removed ticket whose worklog Jira does not delete, for the failures besides a plain refusal (#1251).
 *
 * @internal
 */
#[CoversClass(EntryEventSubscriber::class)]
#[CoversClass(SaveEntryAction::class)]
final class SaveEntryKeptTicketTest extends AbstractWebTestCase
{
    use SavesTrackingEntries;

    /** @var Closure(): void */
    private Closure $onDelete;

    protected function setUp(): void
    {
        parent::setUp();

        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('canWriteWorklogs')->willReturn(true);
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(static function (Entry $entry): void {
            $entry->setWorklogId(42);
            $entry->setSyncedToTicketsystem(true);
        });
        $api->method('deleteEntryJiraWorkLog')->willReturnCallback(function (): bool {
            ($this->onDelete)();

            return true;
        });
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
        $this->connection()->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $this->connection()->executeStatement("UPDATE projects SET ticket_system = 1, jira_id = 'EXT' WHERE id = 1");
        $this->logInSession('unittest');
        $this->client->disableReboot();
    }

    /**
     * @return iterable<string, array{Throwable, bool}>
     */
    public static function failureProvider(): iterable
    {
        yield 'the token is refused' => [new JiraApiUnauthorizedException('401 - Unauthorized', 401, 'https://jira.example.com/authorize'), true];
        yield 'no answer within the time limit' => [new JiraApiException('Operation timed out', 0), false];
        yield 'an answer that cannot be read' => [new JsonException('Syntax error'), false];
    }

    #[DataProvider('failureProvider')]
    public function testTheTicketStays(Throwable $failure, bool $asksForAuthorization): void
    {
        $saved = $this->saved(['ticket' => 'EXT-1']);
        $this->onDelete = static fn (): never => throw $failure;

        $answer = $this->save($saved + ['ticket' => '']);

        $this->assertStatusCode(200);
        self::assertSame($asksForAuthorization, isset($answer['jiraAuthorization']));
        self::assertIsArray($answer['worklogNotBooked'] ?? null);
        self::assertSame(['ticket_kept'], array_column($answer['worklogNotBooked'], 'reason'));
        $entry = $this->storedEntry($saved['id']);
        self::assertSame(['EXT-1', 42], [$entry->getTicket(), $entry->getWorklogId()]);
    }

    /** Somebody else changed the entry while Jira was asked: that change stays, and the worklog is named. */
    public function testAnEntryChangedMeanwhileKeepsThatChange(): void
    {
        $saved = $this->saved(['ticket' => 'EXT-1']);
        $this->onDelete = function () use ($saved): never {
            $this->connection()->executeStatement("UPDATE entries SET description = 'C', version = version + 1 WHERE id = ?", [$saved['id']]);

            throw new JiraApiException('Service unavailable', 503);
        };

        $answer = $this->save($saved + ['ticket' => '']);

        $this->assertStatusCode(200);
        self::assertIsArray($answer['worklogNotBooked'] ?? null);
        self::assertSame([['worklog_left', 'EXT-1']], [[...array_column($answer['worklogNotBooked'], 'reason'), ...array_column($answer['worklogNotBooked'], 'ticket')]]);
        $entry = $this->storedEntry($saved['id']);
        self::assertSame(['', 'C'], [$entry->getTicket(), $entry->getDescription()]);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
