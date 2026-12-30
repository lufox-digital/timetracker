<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\EventSubscriber\EntryEventSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Fixtures\Jira\FileJira;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\SavesTrackingEntries;

use function array_column;
use function array_values;
use function json_decode;
use function sprintf;

/**
 * #1251: the entry is saved whatever the ticket system answers, and the answer of the save names the
 * worklog that was not booked.
 *
 * @internal
 */
#[CoversClass(SaveEntryAction::class)]
#[CoversClass(EntryEventSubscriber::class)]
final class SaveEntryWorklogNotBookedTest extends AbstractWebTestCase
{
    use BooksAgentWork;
    use SavesTrackingEntries;

    private FileJira $jira;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $this->logInSession('unittest');
        // One container for every request of a test: it holds the Jira of the test.
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->forgetAgentWork();

        parent::tearDown();
    }

    public function testATicketJiraDoesNotHaveIsNamedAndTheEntryIsSaved(): void
    {
        $this->jira->lacks('SA-404');

        $answer = $this->save(['ticket' => 'SA-404']);

        $this->assertStatusCode(200);
        $id = $this->idIn($answer);
        self::assertSame([$this->notBooked($id, 'ticket_not_found', 'SA-404')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-404', null, 0], $this->linkOf($id));
        self::assertSame([], $this->jira->worklogs());
    }

    /** Any other failure of the push is named too, without what the ticket system said. */
    public function testAJiraThatRefusesTheRequestIsNamedWithoutItsWords(): void
    {
        $this->jira->refuse('GET issue/SA-1');

        $answer = $this->save(['ticket' => 'SA-1']);

        $this->assertStatusCode(200);
        $id = $this->idIn($answer);
        self::assertSame([$this->notBooked($id, 'failed', 'SA-1')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-1', null, 0], $this->linkOf($id));
    }

    /** The worklog of the first ticket is gone, so the row must not look sent any more. */
    public function testAChangeFromABookedToAMissingTicketIsNamedAndLeavesTheEntryToTheSync(): void
    {
        $this->jira->lacks('SA-404');
        $saved = $this->saved(['ticket' => 'SA-1']);
        self::assertCount(1, $this->jira->worklogs());

        $answer = $this->save($saved + ['ticket' => 'SA-404']);

        $this->assertStatusCode(200);
        self::assertSame([$this->notBooked($saved['id'], 'ticket_not_found', 'SA-404')], $answer['worklogNotBooked'] ?? null);
        self::assertSame([], $this->jira->worklogs());
        self::assertSame(['SA-404', null, 0], $this->linkOf($saved['id']));
    }

    /**
     * The worklog of the first ticket is deleted, then the booking on the second one fails. The row must
     * not name the deleted worklog, or the next save parks it as missing in Jira, books nothing, and has
     * nothing to tell.
     */
    public function testTheSaveAfterAFailedTicketChangeBooksTheWorklog(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->refuse('GET issue/SA-2');
        $answer = $this->save($saved + ['ticket' => 'SA-2']);
        self::assertSame([$this->notBooked($saved['id'], 'failed', 'SA-2')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-2', null, 0], $this->linkOf($saved['id']));
        self::assertSame([], $this->jira->worklogs());

        $this->jira->refuse();
        $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-2']);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame(['SA-2'], array_values(array_column($this->jira->worklogs(), 'issue')));
    }

    public function testACorrectedTicketIsBookedAndNamedNoMore(): void
    {
        $this->jira->lacks('SA-404');
        $saved = $this->saved(['ticket' => 'SA-404']);

        $answer = $this->save($saved + ['ticket' => 'SA-1']);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame(['SA-1'], array_values(array_column($this->jira->worklogs(), 'issue')));
    }

    /** The partial update of the API passes the answer of the save on. */
    public function testAPartialUpdateNamesItToo(): void
    {
        $this->jira->lacks('SA-404');
        $saved = $this->saved(['ticket' => 'SA-1']);

        $this->client->request(Request::METHOD_PATCH, sprintf('/api/v2/entries/%d', $saved['id']), [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{"ticket":"SA-404"}');

        $this->assertStatusCode(200);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertSame([$this->notBooked($saved['id'], 'ticket_not_found', 'SA-404')], $answer['worklogNotBooked'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>, int}>
     */
    public static function silentProvider(): iterable
    {
        yield 'the ticket exists' => [['ticket' => 'SA-1'], [], 1];
        yield 'no ticket' => [['ticket' => ''], [], 0];
        yield 'the ticket system books no time' => [['ticket' => 'SA-404'], ['UPDATE ticket_systems SET book_time = 0 WHERE id = 1'], 0];
        yield 'the user denied the connection' => [['ticket' => 'SA-404'], [
            'DELETE FROM users_ticket_systems WHERE user_id = 1 AND ticket_system_id = 1',
            "INSERT INTO users_ticket_systems (user_id, ticket_system_id, accesstoken, tokensecret, avoidconnection) VALUES (1, 1, '', '', 1)",
        ], 0];
    }

    /**
     * @param array<string, string> $values
     * @param list<string>          $settings
     */
    #[DataProvider('silentProvider')]
    public function testNothingIsNamedWhen(array $values, array $settings, int $worklogs): void
    {
        $this->jira->lacks('SA-404');
        foreach ($settings as $setting) {
            $this->database()->executeStatement($setting);
        }

        $answer = $this->save($values);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertCount($worklogs, $this->jira->worklogs());
        self::assertSame($worklogs > 0, $this->jira->calls() > 0);
    }

    /** The external key of a mirrored project is no ticket of the internal Jira, where the worklog goes. */
    public function testTheExternalKeyOfAMirroredProjectIsNotAsked(): void
    {
        $this->mirrorProjectOne();
        $this->jira->lacks('EXT-1');

        $answer = $this->save(['ticket' => 'EXT-1']);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertCount(1, $this->jira->worklogs());
    }

    /**
     * @return array<string, int|string>
     */
    private function notBooked(int $entryId, string $reason, string $ticket): array
    {
        return ['entryId' => $entryId, 'reason' => $reason, 'ticket' => $ticket, 'ticketSystemId' => 1, 'ticketSystemName' => 'testSystem'];
    }

    /**
     * @return array{mixed, mixed, mixed} the ticket, the worklog and whether it counts as sent
     */
    private function linkOf(int $entryId): array
    {
        $row = $this->storedRow($entryId);

        return [$row['ticket'], $row['worklog_id'], $row['synced_to_ticketsystem']];
    }
}
