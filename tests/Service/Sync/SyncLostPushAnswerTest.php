<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Controller\Api\V2\ResolveWorklogSyncConflictAction;
use App\Controller\Tracking\DeleteEntryAction;
use App\Dto\ResolveConflictDto;
use App\Entity\Activity;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\SyncRun;
use App\Entity\SyncRunItem;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Entity\WorklogSyncState;
use App\Enum\DeploymentType;
use App\Enum\EntrySource;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Enum\TicketSystemType;
use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogCreateAttemptState;
use App\Enum\WorklogSyncStatus;
use App\Event\EntryEvent;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Service\ClockInterface as AppClock;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Security\TokenEncryptionService;
use App\Service\Sync\ConflictResolutionService;
use App\Service\Sync\ImportWorklogsService;
use App\Service\Sync\OpenWorklogCreate;
use App\Service\Sync\SyncWorklogsService;
use App\Service\Sync\VerifyWorklogsService;
use App\Service\Sync\WorklogCreateAttempts;
use App\Service\Sync\WorklogCreateReconciler;
use App\Service\Sync\WorklogWriteService;
use App\ValueObject\Sync\ResolutionResult;
use ArrayObject;
use Closure;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request as HttpRequest;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function sprintf;
use function str_contains;
use function strtoupper;

use const JSON_THROW_ON_ERROR;

/**
 * #1110: Jira books a pushed worklog, but its answer never reaches TimeTracker (timeout,
 * connection reset). The entry stores no worklog id and the run fails; the next run must
 * not book the entry a second time. The real Jira client runs here against a stateful fake
 * Jira at the HTTP level, so what run 1 wrote there, run 2 reads back.
 *
 * @internal
 */
final class SyncLostPushAnswerTest extends AbstractWebTestCase
{
    use CreatesWorklogSyncFixtures;

    private const string DAY = '2030-05-14';

    /** @var array<int, array{issueKey: string, author: string, worklog: array<string, mixed>}> the fake Jira's worklogs by id */
    private array $jiraWorklogs = [];

    private int $nextWorklogId = 9001;

    /** When set, Jira books the next new worklog but the answer to that POST is lost. */
    private bool $loseNextCreateAnswer = false;

    /** @var array<string, int> issue keys whose worklog list Jira answers without the list (200) or with this status */
    private array $brokenWorklogLists = [];

    /** When set, Jira answers "myself" with this: an HTTP status, 0 for a lost connection, or 200 for a body that is no JSON */
    private ?int $brokenMyself = null;

    /** When set, Jira refuses every PUT with 403, as for a worklog the token owner may not edit. */
    private bool $refuseUpdates = false;

    /** When set, Jira refuses every worklog DELETE with 403. */
    private bool $refuseDeletes = false;

    /** When set, Jira lets only a worklog's author delete it, as a project's permission scheme may. */
    private bool $onlyAuthorsDelete = false;

    /** @var list<string> every write request the client sent, as "METHOD url" */
    private array $writes = [];

    /** When set, Jira answers as Jira Cloud does: users and worklog authors carry an account id but no name. */
    private bool $cloud = false;

    /** How often a ticket's worklog list was read. */
    private int $worklogListReads = 0;

    /** @var list<int> the ticket systems an API was built for */
    private array $apisCreatedFor = [];

    /** Runs once when Jira next answers a worklog list, as a request running meanwhile would. */
    private ?Closure $onWorklogListRead = null;

    /** Worklogs Jira reports beyond those it lists: a list longer than one page. */
    private int $extraWorklogTotal = 0;

    /** @var list<int> worklogs Jira counts in an issue's total but leaves out of its list, as for a visibility restriction */
    private array $restrictedWorklogIds = [];

    /** @var array<string, string> issues Jira moved to another project: old key => new key */
    private array $movedIssues = [];

    /** @var array<string, int> issue keys whose GET Jira fails, with the HTTP status */
    private array $brokenIssues = [];

    /** @var list<array{string, bool}> each request, and whether it carried a timeout */
    private array $requestLog = [];

    /** The user whose token Jira refuses (401), if any. */
    private ?string $refusedTokenOwner = null;

    /** DELETE requests for a worklog, refused ones included. */
    private int $deleteAttempts = 0;

    /** When set with loseNextCreateAnswer, Jira books the lost create only on landTheLostCreate(). */
    private bool $landLater = false;

    /** @var array{string, string, int, array<mixed>}|null the lost create Jira has not booked yet */
    private ?array $landing = null;

    /** When set, Jira applies the next worklog PUT, but its answer is lost. */
    private bool $losePutAnswer = false;

    /** When set, Jira applies the next worklog PUT and answers it with an empty object. */
    private bool $emptyPutAnswer = false;

    /** When set, the next worklog DELETE gets no answer, and Jira does not delete. */
    private bool $loseDeleteAnswer = false;

    /** Runs once Jira applied a worklog PUT, as a request running meanwhile would. */
    private ?Closure $onWorklogPut = null;

    /** Runs once Jira applied a worklog DELETE, as a request running meanwhile would. */
    private ?Closure $onWorklogDelete = null;

    /** Runs once when Jira next answers an issue read, as a request running meanwhile would. */
    private ?Closure $onIssueRead = null;

    /** The status Jira answers the next worklog PUT with, without applying it. */
    private ?int $putStatus = null;

    /** How many worklog PUTs Jira applied: each stamps the worklog's "updated" anew. */
    private int $appliedPuts = 0;

    /** @var array<string, list<string>> issue keys whose worklogs Jira answers 404 for, by token owner */
    private array $hiddenIssues = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWorklogSyncFixtures();
        $this->project->setJiraId('TIM');
        $this->ticketSystem->setBookTime(true);
        $this->entityManager->flush();

        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturnCallback($this->jiraClient(...));
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    /**
     * #1110 review 2, cell "claim | cooling": Jira had not booked the lost create yet when the
     * next run looked, and books it afterwards. The row stays leased after the lost answer, so
     * that run neither decides it nor books the entry a second time.
     */
    public function testACreateWhoseAnswerWasJustLostIsNotDecidedWhileItMayStillLand(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->landLater = true;
        $this->sync();

        $second = $this->sync();
        $this->landTheLostCreate();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($second));
        self::assertCount(1, $this->jiraWorklogs);
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    public function testASecondRunLinksTheWorklogWhosePushAnswerWasLostInsteadOfBookingItAgain(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;

        $first = $this->sync();
        $this->leaseRunsOut();

        // A write without any HTTP answer fails the run (#1095); Jira holds the worklog all the same.
        self::assertSame(SyncRunStatus::FAILED, $first->getStatus(), self::describe($first));
        self::assertCount(1, $this->jiraWorklogs);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());

        $second = $this->sync();

        self::assertCount(1, $this->jiraWorklogs, 'Jira must hold one worklog for the entry, not two');
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId(), self::describe($second));
        self::assertSame(1, $this->developerEntryCount(), 'the booked worklog must not come back as an imported entry');
        self::assertSame(SyncRunStatus::COMPLETED, $second->getStatus(), self::describe($second));
        self::assertSame(1, $second->getCounters()['pushed'] ?? 0, self::describe($second));
        self::assertArrayNotHasKey('already_linked', $second->getCounters(), self::describe($second));
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
    }

    /**
     * The lost push ran under the author's own token (saving the entry, or a self-sync); a
     * project owner's sync-all run retries it under the PO's token. The worklog is still the
     * entry's, by its marker, start and duration, though the PO did not write it.
     */
    public function testARunUnderAProjectOwnersTokenLinksTheWorklogTheAuthorsLostPushBooked(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();

        $run = $this->sync(asProjectOwner: true);

        self::assertCount(1, $this->jiraWorklogs, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(1, $this->developerEntryCount());
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
    }

    /**
     * The lost push ran under a project owner's token in a sync-all run, so Jira names the PO
     * as the worklog's author; the author's own run retries it. The PO is someone whose token
     * may push the entry, so the worklog is the entry's.
     */
    public function testTheAuthorsRunLinksTheWorklogASyncAllProjectOwnersLostPushBooked(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();

        $run = $this->sync();

        self::assertCount(1, $this->jiraWorklogs, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
    }

    /**
     * Jira refuses the update of the worklog the entry would take over. The entry must stay
     * unlinked: a stored id would name a worklog TimeTracker never got to write.
     */
    public function testARefusedUpdateOfTheTakenOverWorklogLeavesTheEntryUnlinked(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->refuseUpdates = true;

        $run = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * An earlier sync imported the worklog of the lost push as an entry of its own before
     * this fix. Taking it over would link two entries to one worklog: the entry stays
     * unlinked, nothing is written, and the error names both entries.
     */
    public function testAWorklogAnotherEntryAlreadyHoldsIsNotTakenOver(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $imported = clone $this->reloadEntry($entryId);
        $this->entityManager->persist($imported->setWorklogId(9001));
        $this->entityManager->flush();
        $importedId = (int) $imported->getId();

        $run = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(9001, $this->reloadEntry($importedId)->getWorklogId());
        self::assertStringContainsString(WorklogCreateAttemptReason::LINKED_ELSEWHERE->message(), self::describe($run));
        self::assertStringContainsString('Entry ' . $entryId, self::describe($run));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function brokenWorklogListProvider(): iterable
    {
        yield 'an answer without the worklog list' => [200];
        yield 'a 503' => [503];
    }

    /**
     * The read of one ticket's worklogs before a create fails. That entry is an error item
     * and stays unlinked; the run goes on and books the other entries.
     */
    #[DataProvider('brokenWorklogListProvider')]
    public function testAFailedWorklogListReadFailsOnlyThatEntry(int $answer): void
    {
        $broken = $this->sentCreate($this->createSyncEntry($this->developer, self::DAY)->setTicket('TIM-2'), 'TIM-2');
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $brokenId = (int) $broken->getId();
        $entryId = (int) $entry->getId();
        $this->brokenWorklogLists['TIM-2'] = $answer;

        $run = $this->sync();

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertNull($this->reloadEntry($brokenId)->getWorklogId());
        self::assertStringContainsString('TIM-2', self::describe($run));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function brokenMyselfProvider(): iterable
    {
        yield 'a 503' => [503];
        yield 'a lost connection' => [0];
        yield 'an answer that is no JSON' => [200];
    }

    /**
     * A worklog of the lost push is on the ticket, and the read of the token owner's identity
     * that decides whether it counts fails. That entry is an error item and stays unlinked, as
     * for a failed worklog read; the run goes on and nothing is booked.
     */
    #[DataProvider('brokenMyselfProvider')]
    public function testAFailedIdentityReadBeforeACreateFailsOnlyThatEntry(int $answer): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->brokenMyself = $answer;

        // A project owner's run: it reads the developer's worklogs without asking "myself".
        $run = $this->sync(asProjectOwner: true);

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertStringContainsString('TIM-1', self::describe($run));
    }

    /**
     * A third Jira user writes a worklog that carries the entry's marker at its start and
     * duration. It is neither the token owner's nor the entry author's, so it is not taken
     * over: the entry gets a worklog of its own.
     */
    public function testAWorklogCarryingTheMarkerByAThirdUserIsNotTakenOver(): void
    {
        $entry = $this->sentCreate($this->createSyncEntry($this->developer, self::DAY), 'TIM-1');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->jiraWorklogs[501] = ['issueKey' => 'TIM-1', 'author' => 'mallory', 'worklog' => $this->worklogJson(501, '#' . $entryId . ': Development: work', self::DAY . 'T09:00:00.000+0000', 3600, 'mallory')];

        $this->sync();

        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * The push of a marked entry is refused (here: its worklog was changed in Jira). The run
     * read that worklog as one without a linked entry; it carries the entry's marker, so it must
     * not come back as an imported entry of its own, or the time is booked twice in TimeTracker.
     */
    public function testAWorklogCarryingTheMarkerOfAnEntryWhosePushWasRefusedIsNotImported(): void
    {
        $activity = $this->entityManager->find(Activity::class, 1);
        self::assertInstanceOf(Activity::class, $activity);
        $this->ticketSystem->setSyncDefaultActivity($activity);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        // The import maps the worklog's author to the developer by the stored account id.
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setRemoteAccountId('acc-developer'));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        // The user shortened the entry since, so the import's duplicate check (same user,
        // ticket, day and duration) does not catch the worklog either.
        $this->reloadEntry($entryId)->setEnd('09:30')->setDuration(30);
        $this->entityManager->flush();
        $edited = $this->jiraWorklogs[9001]['worklog'];
        $edited['updated'] = '2030-05-15T08:00:00.000+0000';
        $this->jiraWorklogs[9001]['worklog'] = $edited;

        $run = $this->sync();

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertArrayNotHasKey('imported', $run->getCounters(), self::describe($run));
        self::assertSame(['lost_push_open' => 1, 'errors' => 1, 'lost_push_held' => 1], array_filter($run->getCounters(), static fn (int $count): bool => 0 !== $count), self::describe($run));
        $held = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::REMOTE_ONLY === $item->getKind()));
        self::assertCount(1, $held, self::describe($run));
        self::assertSame(9001, $held[0]->getRemoteWorklogId());
        self::assertStringContainsString((string) $entryId, $held[0]->getReason());
    }

    /**
     * After a lost push the user sets the entry to zero minutes. A worklog without duration is
     * deleted, and the one the lost push booked is the entry's: it is deleted in Jira, the mark
     * is cleared, and it does not come back as an imported entry.
     */
    public function testTheWorklogOfALostPushIsDeletedWhenTheEntryIsSetToZeroMinutes(): void
    {
        $activity = $this->entityManager->find(Activity::class, 1);
        self::assertInstanceOf(Activity::class, $activity);
        $this->ticketSystem->setSyncDefaultActivity($activity);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setRemoteAccountId('acc-developer'));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setEnd('09:00')->setDuration(0);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertArrayNotHasKey('lost_push_held', $run->getCounters(), self::describe($run));
        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame([], $this->jiraWorklogs);
        $reloaded = $this->reloadEntry($entryId);
        self::assertNull($reloaded->getWorklogId());
        self::assertFalse($this->hasOpenCreate((int) $reloaded->getId()));
        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
    }

    /**
     * Jira moved the issue the lost create went to into another project: its key changed, its
     * id did not. The worklog was also changed in Jira, so the push books nothing; the
     * worklog, now listed under the new key, is still held back by the issue id.
     */
    public function testTheWorklogOfALostPushOnAnIssueMovedInJiraIsHeldBackByTheIssueId(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->moveIssue('TIM-1', 'NEW-1');
        // Changed in Jira after it was booked: the takeover rules refuse it.
        $edited = $this->jiraWorklogs[9001]['worklog'];
        $edited['updated'] = '2030-05-15T08:00:00.000+0000';
        $this->jiraWorklogs[9001]['worklog'] = $edited;

        $run = $this->sync();

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(['lost_push_open' => 1, 'errors' => 1, 'lost_push_held' => 1], array_filter($run->getCounters(), static fn (int $count): bool => 0 !== $count), self::describe($run));
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
    }

    public function testAnImportRunHoldsBackTheWorklogOfALostPushOnAnIssueMovedInJira(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->moveIssue('TIM-1', 'NEW-1');
        $service = self::getContainer()->get(ImportWorklogsService::class);
        self::assertInstanceOf(ImportWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();

        $run = $service->import($developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), 1, ['developer']);

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(['lost_push_held' => 1], array_filter($run->getCounters(), static fn (int $count): bool => 0 !== $count), self::describe($run));
        self::assertNotNull($entry->getId());
    }

    /**
     * Verify reports the worklog of an unresolved lost push as held, as the import treats it,
     * not as an import candidate (CodeRabbit on #1130).
     */
    public function testVerifyReportsTheWorklogOfAnUnresolvedLostPushAsHeld(): void
    {
        $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $service = self::getContainer()->get(VerifyWorklogsService::class);
        self::assertInstanceOf(VerifyWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();

        $run = $service->verify($developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertSame(1, $run->getCounters()['lost_push_held'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('remote_only', $run->getCounters(), self::describe($run));
    }

    /**
     * An import for other users skips the worklog of a lost push like any other worklog of an
     * author outside its targets: it is not reported as held in that run (CodeRabbit on #1130).
     */
    public function testAnImportRunForOtherUsersDoesNotReportTheHeldWorklogOfAnotherAuthor(): void
    {
        $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $service = self::getContainer()->get(ImportWorklogsService::class);
        self::assertInstanceOf(ImportWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();

        $run = $service->import($developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), 1, ['unittest']);

        self::assertSame(['skipped_author' => 1], array_filter($run->getCounters(), static fn (int $count): bool => 0 !== $count), self::describe($run));
        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
    }

    /**
     * The user follows Jira's move and sets the entry to the issue's new key: it is the issue
     * the create went to, so its worklog is taken over, not deleted and booked again.
     */
    public function testAnEntrySetToTheNewKeyOfItsMovedIssueTakesItsLostPushWorklogOver(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->moveIssue('TIM-1', 'NEW-1');
        $this->reloadEntry($entryId)->setTicket('NEW-1');
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/NEW-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
    }

    /**
     * The worklog sits on the issue the lost create was sent to, also after the entry moved to
     * another ticket.
     *
     * @return iterable<string, array{string}>
     */
    public static function ticketAfterTheLostPushProvider(): iterable
    {
        yield 'same ticket' => ['TIM-1'];
        yield 'moved to another ticket' => ['TIM-2'];
    }

    /**
     * A standalone import run (tt:import-worklogs) meets the worklog a lost push booked before
     * any push resolved it. The entry changed since, so the duplicate check (same user, ticket,
     * day and duration) does not catch it; its marker does: it is reported, not imported.
     */
    #[DataProvider('ticketAfterTheLostPushProvider')]
    public function testAnImportRunDoesNotImportTheWorklogOfAnUnresolvedLostPush(string $ticketAfter): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setTicket($ticketAfter)->setEnd('09:30')->setDuration(30);
        $this->entityManager->flush();
        $service = self::getContainer()->get(ImportWorklogsService::class);
        self::assertInstanceOf(ImportWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();

        $run = $service->import($developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), 1, ['developer']);

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(['lost_push_held' => 1], array_filter($run->getCounters(), static fn (int $count): bool => 0 !== $count), self::describe($run));
        $held = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::REMOTE_ONLY === $item->getKind()));
        self::assertCount(1, $held, self::describe($run));
        self::assertSame(9001, $held[0]->getRemoteWorklogId());
    }

    /**
     * The marker alone holds nothing back: a worklog is imported when the entry it names was
     * never sent, or sits on another ticket.
     *
     * @return iterable<string, array{bool, string}>
     */
    public static function noUnresolvedLostPushProvider(): iterable
    {
        yield 'entry never sent' => [false, 'TIM-1'];
        yield 'entry on another ticket' => [true, 'TIM-2'];
    }

    #[DataProvider('noUnresolvedLostPushProvider')]
    public function testAnImportRunImportsAMarkedWorklogWithoutAnUnresolvedLostPush(bool $sent, string $entryTicket): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setTicket($entryTicket)->setEnd('09:30')->setDuration(30);
        if ($sent) {
            $this->sentCreate($entry, $entryTicket);
        }

        $this->entityManager->flush();
        $this->jiraWorklogs[501] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(501, '#' . $entry->getId() . ': Development: work', self::DAY . 'T09:00:00.000+0000', 3600)];
        $service = self::getContainer()->get(ImportWorklogsService::class);
        self::assertInstanceOf(ImportWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();

        $run = $service->import($developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), 1, ['developer']);

        self::assertSame(2, $this->developerEntryCount(), self::describe($run));
        self::assertArrayNotHasKey('lost_push_held', $run->getCounters(), self::describe($run));
    }

    /**
     * A project owner's sync-all run pushes the developer's entry and loses the answer; the
     * worklog is the project owner's. The project owner's own run then reads it among their
     * worklogs with no entry of theirs: it carries the marker of the developer's unresolved
     * entry and is held back, not imported as the project owner's entry.
     */
    public function testAProjectOwnersOwnRunDoesNotImportTheWorklogOfTheirLostPushForAnotherUser(): void
    {
        $activity = $this->entityManager->find(Activity::class, 1);
        self::assertInstanceOf(Activity::class, $activity);
        $this->ticketSystem->setSyncDefaultActivity($activity);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        // The import maps the project owner's worklogs to them by the stored account id.
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setRemoteAccountId('acc-unittest'));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setEnd('09:30')->setDuration(30);
        $this->entityManager->flush();
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);
        $this->freshRunArguments();
        $projectOwner = $this->entityManager->find(User::class, $this->admin->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $projectOwner);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        $countEntries = fn (): int => $this->entityManager->getRepository(Entry::class)->count(['user' => $projectOwner]);
        $before = $countEntries();

        $run = $service->syncUser($projectOwner, $projectOwner, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertSame($before, $countEntries(), self::describe($run));
        self::assertSame(1, $run->getCounters()['lost_push_held'] ?? 0, self::describe($run));
    }

    /**
     * After a lost push the entry leaves the push path: it is turned into agent walltime, its
     * ticket is cleared, or it is deleted. Nothing pushes it again, so saving or deleting it
     * looks up the worklog the lost push left, deletes it in Jira and clears the mark; no later
     * run imports or holds that worklog.
     */
    #[DataProvider('leavingThePushPathProvider')]
    public function testAnEntryLeavingThePushPathAfterALostPushHasItsWorklogDeleted(string $change): void
    {
        // Saving and deleting an entry write worklogs only to a ticket system of type Jira.
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setRemoteAccountId('acc-developer'));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        self::assertSame([9001], array_keys($this->jiraWorklogs));

        $entry = $this->reloadEntry($entryId);
        $previous = clone $entry;
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        if ('deleted' === $change) {
            $dispatcher->dispatch(new EntryEvent($entry), EntryEvent::DELETED);
            $this->entityManager->remove($entry);
        } else {
            match ($change) {
                'agent walltime' => $entry->setSource(EntrySource::AGENT),
                'ticket cleared' => $entry->setTicket(''),
                default => $entry->setProject($this->projectWithoutJira()),
            };
            $this->entityManager->flush();
            $dispatcher->dispatch(new EntryEvent($entry, ['previous' => $previous]), EntryEvent::UPDATED);
        }

        $this->entityManager->flush();

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertSame([], $this->jiraWorklogs);
        if ('deleted' !== $change) {
            self::assertFalse($this->hasOpenCreate($entryId));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function leavingThePushPathProvider(): iterable
    {
        yield 'agent walltime' => ['agent walltime'];
        yield 'ticket cleared' => ['ticket cleared'];
        yield 'moved to a project without a Jira' => ['moved to a project without a Jira'];
        yield 'deleted' => ['deleted'];
    }

    /**
     * Deleting an entry whose lost push's worklog Jira will not let be removed goes through: a
     * delete never waits for Jira (#1110). The create stays open, the import holds its worklog
     * back, and the first sync run Jira lets remove it does.
     */
    public function testADeleteWhoseLostPushCannotBeWithdrawnLeavesItToTheNextSyncRun(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->refuseDeletes = true;

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());
        self::assertSame(0, $this->developerEntryCount());
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertTrue($this->hasOpenCreate($entryId));

        $held = $this->sync();

        self::assertSame(1, $held->getCounters()['lost_push_held'] ?? 0, self::describe($held));
        self::assertSame(1, $held->getCounters()['lost_push_unresolved'] ?? 0, self::describe($held));
        // The create left open is an error item: the run counts it and ends with errors.
        self::assertSame(1, $held->getCounters()['errors'] ?? 0, self::describe($held));
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $held->getStatus(), self::describe($held));
        self::assertStringContainsString('entry ' . $entryId, self::describe($held));
        self::assertSame(0, $this->developerEntryCount());
        self::assertTrue($this->hasOpenCreate($entryId));

        $this->refuseDeletes = false;
        $run = $this->sync();

        self::assertSame([], $this->jiraWorklogs, self::describe($run));
        self::assertFalse($this->hasOpenCreate($entryId));
        self::assertSame(0, $this->developerEntryCount());
        self::assertSame(['DELETE issue/10001/worklog/9001'], array_slice($this->writes, -1));
    }

    /**
     * The lost create ran under a project owner's token in a sync-all run, and Jira lets only
     * a worklog's author delete it: the worklog is withdrawn with the project owner's token,
     * not the entry author's.
     */
    public function testTheWorklogOfASyncAllRunsLostPushIsWithdrawnWithTheTokenThatSentIt(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->onlyAuthorsDelete = true;

        $this->saveAsAgentWalltime($entryId);

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertSame([], $this->jiraWorklogs);
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * The project owner whose sync-all run sent the lost create has since paused the
     * connection: the entry author's token withdraws the worklog instead, and the worklog the
     * owner wrote is recognised as the entry's by the sender recorded with the mark.
     */
    public function testWithoutAUsableTokenOfTheSenderTheAuthorsTokenWithdrawsTheWorklog(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $ownerConnection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $ownerConnection);
        $ownerConnection->setAvoidConnection(true);
        $this->entityManager->flush();

        $this->saveAsAgentWalltime($entryId);

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertSame([], $this->jiraWorklogs);
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * The user removed the worklog of the lost push in Jira by hand after Jira refused to let
     * TimeTracker delete it with the entry: the next sync run finds nothing left to withdraw and
     * closes the create without a write.
     */
    public function testAnOpenCreateOfADeletedEntryIsClosedOnceItsWorklogWasDeletedInJiraByHand(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->refuseDeletes = true;
        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());
        self::assertTrue($this->hasOpenCreate($entryId));
        $writes = $this->writes;

        unset($this->jiraWorklogs[9001]);
        $run = $this->sync();

        self::assertFalse($this->hasOpenCreate($entryId), self::describe($run));
        self::assertSame($writes, $this->writes);
        self::assertSame(0, $this->developerEntryCount());
    }

    /**
     * Booking to Jira is switched off on the ticket system the create went to. That stops new
     * bookings, not the withdrawal of TimeTracker's own lost create: deleting the entry removes
     * the worklog with the author's usable token and goes through.
     */
    public function testADeleteWithdrawsTheWorklogOfALostPushWhileBookingIsOff(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->setBookTime(false);

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());
        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertSame(0, $this->developerEntryCount());
    }

    /**
     * Two paired entries: the requested one is linked to a worklog, its partner carries a lost
     * push whose issue cannot be read. The delete removes both and the linked worklog; the
     * partner's create stays open for the next sync run (#1110: a delete never waits for Jira).
     */
    public function testAPairedDeleteLeavesThePartnersLostPushToTheNextSyncRun(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $linked = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $marked = $this->sentCreate($this->createSyncEntry($this->developer, self::DAY)->setTicket('TIM-2')->setStart('10:00:00')->setEnd('11:00:00'), 'TIM-2');
        $this->entityManager->flush();
        $linkedId = (int) $linked->getId();
        $markedId = (int) $marked->getId();
        $this->brokenWorklogLists['TIM-2'] = 500;
        $this->sync();
        self::assertSame(9001, $this->reloadEntry($linkedId)->getWorklogId());
        $this->entityManager->clear();
        $linked = $this->entityManager->find(Entry::class, $linkedId);
        $marked = $this->entityManager->find(Entry::class, $markedId);
        self::assertInstanceOf(Entry::class, $linked);
        self::assertInstanceOf(Entry::class, $marked);
        $linked->pairWith($marked);
        $this->entityManager->flush();

        self::assertSame(200, $this->deleteThroughTheAction($linkedId)->getStatusCode());

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/TIM-1/worklog/9001'], $this->writes);
        self::assertSame([], $this->jiraWorklogs);
        self::assertSame(0, $this->developerEntryCount());
        self::assertTrue($this->hasOpenCreate($markedId));
    }

    /**
     * The sync-all project owner whose token sent the lost create has paused the connection,
     * so the author's token withdraws, and Jira answers 404 for the marked issue: to this
     * token the issue may only be hidden. The delete goes through; the create and the worklog
     * stay for the sender to resolve.
     */
    public function testA404ForTheMarkedIssueUnderAnotherTokenThanTheSendersKeepsTheCreateOpen(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->pauseConnectionOf($this->admin);
        $this->brokenWorklogLists['TIM-1'] = 404;

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());

        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertTrue($this->hasOpenCreate($entryId));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * A worklog on the create's issue carries the entry's marker but another user wrote it. The
     * create was sent under the developer's token, so Jira would name the developer: the
     * worklog is not the create's. Deleting the entry leaves it alone and closes the create.
     */
    public function testAMarkedWorklogOfAnotherAuthorIsLeftAloneWhenTheEntryIsDeleted(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->sentCreate($this->createSyncEntry($this->developer, self::DAY), 'TIM-1', null, (int) $this->developer->getId());
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->jiraWorklogs[501] = ['issueKey' => 'TIM-1', 'author' => 'mallory', 'worklog' => $this->worklogJson(501, '#' . $entryId . ': Development: work', self::DAY . 'T09:00:00.000+0000', 3600, 'mallory')];

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());

        self::assertSame([], $this->writes);
        self::assertSame([501], array_keys($this->jiraWorklogs));
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * Without any usable Jira connection, of the sender or of the author, nothing can be
     * withdrawn: the delete goes through and the create stays open until a connection is.
     */
    public function testWithoutAnyUsableConnectionTheCreateOfADeletedEntryStaysOpen(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->pauseConnectionOf($this->developer);

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame(0, $this->developerEntryCount());
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * The project owner has a linked entry whose worklog was deleted in Jira, and their sync-all
     * run booked a worklog for the developer's entry whose answer was lost, with the same start
     * and duration. The owner's own run must not take that worklog for a move of their entry:
     * it is held back for the developer's entry.
     */
    public function testAProjectOwnersRunDoesNotRelinkTheirEntryToAWorklogHeldForAnotherEntry(): void
    {
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true)->setRemoteAccountId('acc-unittest'));
        $ownersEntry = $this->createSyncEntry($this->admin, self::DAY);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $ownersEntryId = (int) $ownersEntry->getId();
        $entryId = (int) $entry->getId();
        $this->syncOwnRunOfTheProjectOwner();
        self::assertSame(9001, $this->reloadEntry($ownersEntryId)->getWorklogId());
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        self::assertSame([9001, 9002], array_keys($this->jiraWorklogs));
        unset($this->jiraWorklogs[9001]);

        $run = $this->syncOwnRunOfTheProjectOwner();

        self::assertNotSame(9002, $this->entityManager->find(Entry::class, $ownersEntryId)?->getWorklogId(), self::describe($run));
        self::assertSame(1, $run->getCounters()['lost_push_held'] ?? 0, self::describe($run));

        // The developer's next run gives the worklog to the developer's entry, under the
        // owner's token that sent it; the owner's own run leaves other users' creates alone.
        $developersRun = $this->sync();

        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId(), self::describe($developersRun));
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * Booking is switched off after a lost push: the entry no longer books on the ticket system,
     * so the run deletes the worklog its lost create booked, and the entry is booked anew once
     * booking is on again (#1110: one rule for an entry that does not book there).
     */
    public function testALostPushWorklogIsWithdrawnWhileBookingIsOff(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->setBookTime(false);

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes, self::describe($run));
        self::assertFalse($this->hasOpenCreate($entryId));
        self::assertSame([], $this->jiraWorklogs);
        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
    }

    /**
     * The worklog the lost push left was changed in Jira, so the takeover rules refuse to
     * delete it when the entry leaves the push path. It stays, and so does the mark: the
     * import keeps holding the worklog back, and the next save of the entry tries again. A
     * delete of the entry goes through and leaves the create open.
     */
    #[DataProvider('leavingThePushPathProvider')]
    public function testAnEntryLeavingThePushPathKeepsItsMarkWhileTheDeleteIsRefused(string $change): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $edited = $this->jiraWorklogs[9001]['worklog'];
        $edited['updated'] = '2030-05-15T08:00:00.000+0000';
        $this->jiraWorklogs[9001]['worklog'] = $edited;

        $entry = $this->reloadEntry($entryId);
        $previous = clone $entry;
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        if ('deleted' === $change) {
            self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());
        } else {
            match ($change) {
                'agent walltime' => $entry->setSource(EntrySource::AGENT),
                'ticket cleared' => $entry->setTicket(''),
                default => $entry->setProject($this->projectWithoutJira()),
            };
            $this->entityManager->flush();
            $dispatcher->dispatch(new EntryEvent($entry, ['previous' => $previous]), EntryEvent::UPDATED);
        }

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * CodeRabbit on #1130: a decision about to delete the worklog a lost create left on TIM-1
     * looks up the issue the entry moved to; meanwhile its lease runs out and another process
     * claims the row. The decision does not send its DELETE: the other one decides the row.
     */
    public function testADecisionWhoseLeaseWasTakenDuringItsLookupsSendsNoDelete(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setTicket('TIM-2');
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        $this->onIssueRead = static function () use ($connection, $entryId): void {
            $connection->executeStatement("UPDATE worklog_create_attempts SET lease_token = 'another', lease_until = '2099-01-01 00:00:00' WHERE entry_ref = ?", [$entryId]);
        };
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertNull($this->onIssueRead, 'the decision looked up the issue the entry names');
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame('another', $connection->fetchOne('SELECT lease_token FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
    }

    /**
     * CodeRabbit on #1130: a decision deletes the worklog a lost create left on TIM-1, which the
     * entry, moved to TIM-2, no longer books; while the DELETE is in Jira, a save moves the entry
     * back to TIM-1. The create is not closed as decided: the next decision finds no worklog on
     * TIM-1 and closes it, and the next push books the entry there.
     */
    public function testADecisionDoesNotCloseTheCreateWhenTheEntryReturnsToItsIssueDuringTheDelete(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setTicket('TIM-2');
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        $this->onWorklogDelete = static function () use ($connection, $entryId): void {
            $connection->executeStatement("UPDATE entries SET ticket = 'TIM-1', version = version + 1 WHERE id = ?", [$entryId]);
        };
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);
        $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertTrue($this->hasOpenCreate($entryId));
        $this->entityManager->clear();

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertFalse($this->hasOpenCreate($entryId));
        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001', 'POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * After a lost push on TIM-1 the user moves the entry to TIM-2. The next run deletes the
     * worklog the lost push left on TIM-1, books the entry on TIM-2, and the old worklog does
     * not come back as an imported entry.
     */
    public function testAfterATicketChangeTheWorklogOfALostPushIsDeletedOnTheOldTicket(): void
    {
        $activity = $this->entityManager->find(Activity::class, 1);
        self::assertInstanceOf(Activity::class, $activity);
        $this->ticketSystem->setSyncDefaultActivity($activity);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setRemoteAccountId('acc-developer'));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setTicket('TIM-2');
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001', 'POST issue/TIM-2/worklog'], $this->writes, self::describe($run));
        self::assertSame([9002], array_keys($this->jiraWorklogs));
        self::assertSame('TIM-2', $this->jiraWorklogs[9002]['issueKey']);
        $reloaded = $this->reloadEntry($entryId);
        self::assertSame(9002, $reloaded->getWorklogId());
        self::assertFalse($this->hasOpenCreate((int) $reloaded->getId()));
        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
    }

    /**
     * After a lost push on TIM-1, sent by a sync-all project owner, the issue is deleted in Jira,
     * which deletes its worklogs, and the user moves the entry to TIM-2. Jira answers 404 for
     * TIM-1 to the owner's token and to the developer's: no worklog is left there to take over
     * or delete, so the entry is booked on TIM-2 instead of failing every run.
     */
    public function testAMovedEntryWhoseOldIssueIsGoneIsBookedOnItsNewTicket(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        unset($this->jiraWorklogs[9001]);
        $this->brokenWorklogLists['TIM-1'] = 404;
        $this->reloadEntry($entryId)->setTicket('TIM-2');
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'POST issue/TIM-2/worklog'], $this->writes, self::describe($run));
        $reloaded = $this->reloadEntry($entryId);
        self::assertSame(9002, $reloaded->getWorklogId());
        self::assertFalse($this->hasOpenCreate((int) $reloaded->getId()));
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
    }

    /**
     * Two worklogs on the ticket both carry the entry's marker (an earlier duplicate). Neither
     * is a guess TimeTracker may take, and a third would add to the duplicates: nothing is
     * written, and the run names the worklogs.
     */
    public function testTwoWorklogsCarryingTheEntrysMarkerAreReportedAndNothingIsBooked(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->copyWorklog(9001, 9002);

        $run = $this->sync();

        self::assertCount(2, $this->jiraWorklogs);
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(1, $this->developerEntryCount());
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        $errors = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::ERROR === $item->getKind()));
        self::assertCount(1, $errors, self::describe($run));
        self::assertStringContainsString(WorklogCreateAttemptReason::SEVERAL->message(), $errors[0]->getReason());
    }

    /**
     * Someone edited the worklog in Jira after the lost push, so Jira's updated stamp is later
     * than its created stamp. Taking it over would overwrite the edit, booking another would
     * duplicate it: the entry is an error item naming the worklog, and nothing is written.
     */
    public function testAWorklogEditedInJiraAfterTheLostPushIsReportedAndNothingIsWritten(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $edited = $this->jiraWorklogs[9001]['worklog'];
        $edited['comment'] = '#' . $entryId . ': edited in Jira';
        $edited['updated'] = '2030-05-15T08:00:00.000+0000';
        $this->jiraWorklogs[9001]['worklog'] = $edited;

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame('#' . $entryId . ': edited in Jira', $this->jiraWorklogs[9001]['worklog']['comment']);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        $errors = array_values(array_filter($run->getItems()->toArray(), static fn (SyncRunItem $item): bool => SyncItemKind::ERROR === $item->getKind()));
        self::assertCount(1, $errors, self::describe($run));
        self::assertStringContainsString(WorklogCreateAttemptReason::EDITED->message(), $errors[0]->getReason());
    }

    /**
     * A worklog booked by hand at the entry's start and duration, but without the entry's
     * marker in its comment, is not the entry's: the entry gets its own worklog.
     */
    public function testAWorklogBookedByHandWithTheSameStartAndDurationIsNotTakenForTheEntrys(): void
    {
        $entry = $this->sentCreate($this->createSyncEntry($this->developer, self::DAY), 'TIM-1');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->jiraWorklogs[501] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(501, 'meeting', self::DAY . 'T09:00:00.000+0000', 3600)];

        $this->sync();

        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * The user changed the entry after the lost push: another start, duration and description.
     * The worklog is still the entry's, by its marker, and taking it over writes the entry's
     * current values to it instead of failing every later save.
     */
    public function testAChangeToTheEntryAfterALostPushIsWrittenToTheWorklogItTakesOver(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $changed = $this->reloadEntry($entryId);
        $changed->setStart('09:30')->setEnd('10:00')->setDuration(30)->setDescription('changed after the lost push');
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertCount(1, $this->jiraWorklogs);
        self::assertSame(1800, $this->jiraWorklogs[9001]['worklog']['timeSpentSeconds']);
        self::assertSame(self::DAY . 'T09:30:00.000+0000', $this->jiraWorklogs[9001]['worklog']['started']);
        $comment = $this->jiraWorklogs[9001]['worklog']['comment'];
        self::assertIsString($comment);
        self::assertStringEndsWith('changed after the lost push', $comment);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
    }

    /**
     * Saving an entry pushes it in the same request, and a failed push there is logged, not
     * flushed. The mark of a sent create must reach the database all the same, or the next
     * save books the worklog a second time.
     */
    public function testTheMarkOfASentCreateIsStoredEvenWhenNothingIsFlushedAfterTheLostAnswer(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $fresh = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $fresh);

        try {
            $this->jiraClient($developer, $ticketSystem)->updateEntryJiraWorkLog($fresh);
            self::fail('Expected the lost answer to fail the push');
        } catch (JiraApiException) {
            // The answer was lost: the create stays open.
        }

        self::assertTrue($this->hasOpenCreate($entryId));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * #1110 review 2, cell "POST answered": Jira answered the create, and the request that sent
     * it has not stored the link yet. A decision running meanwhile (here a delete of the entry)
     * must not take the row: it would delete the worklog the request is about to link.
     */
    public function testAnAnsweredCreateIsNotDecidedBeforeItsLinkIsStored(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $fresh = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $fresh);
        // Booked and answered; the link is in memory only, its write still to come.
        $this->jiraClient($developer, $ticketSystem)->updateEntryJiraWorkLog($fresh);
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settle($entryId, null, goingAway: true, requestPath: false);

        self::assertCount(1, $leftOpen);
        self::assertSame(WorklogCreateAttemptReason::BUSY, $leftOpen[0][1]);
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertCount(1, $this->jiraWorklogs);
    }

    /**
     * #1110 review 2, cell "PUT lost": the update that takes the worklog over reaches Jira, but
     * its answer is lost. It may still land, so the row stays leased and pending; once the lease
     * runs out, the next decision knows the worklog's change for its own update and takes the
     * worklog over instead of parking it as edited in Jira.
     */
    public function testATakeOverWhoseUpdateAnswerWasLostIsTakenOverOnceItsLeaseRunsOut(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->losePutAnswer = true;
        $this->sync();

        $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertSame(['state' => 'pending', 'reason' => 'put_failed'], $this->openCreateState($entryId));

        $this->leaseRunsOut();
        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review 2, cells "PUT lost" and "PUT refused" by Jira's status: a 5xx or a 408 tells
     * nothing about whether the update landed, so the row stays leased and pending; any other
     * 4xx is a refusal that changed nothing, and the create is left for a person.
     *
     * @param array{state: string, reason: string} $expected
     */
    #[DataProvider('updateFailureProvider')]
    public function testATakeOverUpdateFailingWithAStatusIsKeptByWhatTheStatusTells(int $status, array $expected, bool $leased): void
    {
        $clock = $this->freezeTheOutboxClock();
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->putStatus = $status;

        $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertSame($expected, $this->openCreateState($entryId));
        // Against the frozen clock that wrote lease_until, not the database's or a later reading.
        $now = $clock->now()->format('Y-m-d H:i:s');
        self::assertSame($leased, false !== $this->entityManager->getConnection()->fetchOne('SELECT id FROM worklog_create_attempts WHERE entry_ref = ? AND lease_until > ?', [$entryId, $now]));
    }

    /**
     * @return iterable<string, array{int, array{state: string, reason: string}, bool}>
     */
    public static function updateFailureProvider(): iterable
    {
        yield 'service unavailable' => [503, ['state' => 'pending', 'reason' => 'put_failed'], true];
        yield 'request timeout' => [408, ['state' => 'pending', 'reason' => 'put_failed'], true];
        yield 'bad request' => [400, ['state' => 'unresolved', 'reason' => 'put_refused'], false];
    }

    /**
     * #1110 review 2, cell "PUT ok, link not stored": the update that takes the worklog over
     * succeeds, but another request linked the entry meanwhile. The next decision knows the
     * worklog's change for its own update, not an edit in Jira, and deletes the worklog the
     * entry no longer books.
     */
    public function testAWorklogTheDecisionsOwnUpdateChangedIsNotTakenForAnEditInJira(): void
    {
        [$entryId, $reconciler] = $this->takeOverWhilePutRuns('UPDATE entries SET worklog_id = 8000, synced_to_ticketsystem = 1 WHERE id = ?');
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertSame(8000, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review 2, cell "DELETE lost": the delete that withdraws the worklog of a deleted
     * entry gets no answer. It may still land, so the row stays leased and pending; the delete
     * is tried again only once the lease runs out.
     */
    public function testAWithdrawalWhoseDeleteAnswerWasLostIsRetriedOnlyOnceItsLeaseRunsOut(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->loseDeleteAnswer = true;
        $this->deleteThroughTheAction($entryId);

        $this->sync();

        self::assertSame(1, $this->deleteAttempts);
        self::assertSame(['state' => 'pending', 'reason' => 'delete_failed'], $this->openCreateState($entryId));

        $this->leaseRunsOut();
        $this->sync();

        self::assertSame(2, $this->deleteAttempts);
        self::assertSame([], $this->jiraWorklogs);
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review 2, cell "401 under another user's token during a push": the developer's own
     * sync lost the create's answer, and Jira now refuses the developer's token. A project
     * owner's run pushes the entry under the owner's token. The refusal concerns the
     * developer, not the owner: the push is refused as not resolved, and the owner's run goes on
     * instead of failing as if the owner had to reconnect.
     */
    public function testARefusedTokenOfAnotherUserDuringAPushRefusesOnlyThatEntry(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->refusedTokenOwner = (string) $this->developer->getUsername();

        $run = $this->sync(asProjectOwner: true);

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
        self::assertSame(['state' => 'pending', 'reason' => 'no_token'], $this->openCreateState($entryId));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * #1110 review 2, cell "issue read 404 under the sender's token": Jira answers 404 for the
     * issue to the project owner who sent the create, as it does for an issue the owner lost
     * access to. The author's token still sees it: the issue is not gone, the create stays open
     * for a person, and the entry is not booked a second time.
     */
    public function testA404UnderTheSendersTokenForAnIssueTheAuthorSeesKeepsTheCreateOpen(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->hiddenIssues[(string) $this->admin->getUsername()] = ['TIM-1'];

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(['state' => 'unresolved', 'reason' => 'not_visible'], $this->openCreateState($entryId));
    }

    /**
     * #1110 review 2, decided by the user: the developer sent the create for their own entry, so
     * no second token can confirm the issue's 404. A sender who cannot see the issue cannot book
     * a second worklog there either: the 404 counts as the issue being gone, the create closes,
     * and the entry is booked on its new ticket. The accepted risk: if the developer regains
     * access to TIM-1 while it still holds the first worklog, Jira holds the time twice.
     */
    public function testA404UnderTheOwnTokenOfASenderWhoIsTheAuthorClosesTheCreate(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        unset($this->jiraWorklogs[9001]);
        $this->brokenWorklogLists['TIM-1'] = 404;
        $this->reloadEntry($entryId)->setTicket('TIM-2');
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'POST issue/TIM-2/worklog'], $this->writes, self::describe($run));
        self::assertFalse($this->hasOpenCreate($entryId));
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
        // The sender's own 404 settles it: the issue is not asked a second time.
        self::assertSame(1, $this->worklogListReads);
    }

    /**
     * The issue answers 404 to the sender's token and to the author's: it is gone, with its
     * worklogs. Deleting the entry closes the create.
     */
    public function testA404UnderTheSendersAndTheAuthorsTokenClosesTheCreate(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->admin)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret('')->setSyncAll(true));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        unset($this->jiraWorklogs[9001]);
        $this->hiddenIssues = [(string) $this->admin->getUsername() => ['TIM-1'], (string) $this->developer->getUsername() => ['TIM-1']];

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review 2, cell "author not comparable under the sender's token": the worklog the lost
     * create booked names its author by display name only (no account id, no user name, no
     * email), as Jira does for some users. Whether the sender wrote it cannot be told, so the
     * entry's deletion leaves it alone and keeps the create open instead of closing it as if it
     * had booked nothing.
     */
    public function testAWorklogWhoseAuthorCannotBeComparedKeepsTheCreateOpen(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog']['author'] = ['displayName' => 'Developer'];

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->openCreateState($entryId));
    }

    /**
     * The same on Jira Cloud, where the sender's account id is stored: a worklog without an
     * author account id is not one of somebody else's.
     */
    public function testACloudWorklogWithoutAnAuthorAccountIdKeepsTheCreateOpen(): void
    {
        $entryId = $this->loseACloudCreateOfTheDeveloper('acc-developer');
        $this->jiraWorklogs[9001]['worklog']['author'] = ['displayName' => 'Developer'];

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->openCreateState($entryId));
    }

    /**
     * CodeRabbit on #1130: on Jira Cloud the developer reconnected as another Atlassian account
     * after the stored one (acc-old-account), and a create under the new account lost its
     * answer. Its worklog's author is the new account: compared with the stored id it looked
     * like someone else's, the create was closed, and the next push booked the entry again. The
     * sender's token now tells its account first; a different one leaves the create open.
     */
    public function testACloudCreateUnderAnotherAccountThanTheStoredOneStaysOpen(): void
    {
        $entryId = $this->loseACloudCreateOfTheDeveloper('acc-old-account');

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->openCreateState($entryId));
    }

    /**
     * CodeRabbit on #1130: the same reconnect, but Jira does not tell the sender's token which
     * account it is when the entry is deleted. The stored id may be the one the sender left:
     * compared with it, the sender's worklog looked like someone else's, the create was closed,
     * and the worklog stayed in Jira without an entry.
     */
    public function testACloudCreateWhoseSendersAccountJiraDoesNotNameStaysOpen(): void
    {
        $entryId = $this->loseACloudCreateOfTheDeveloper('acc-old-account');
        $this->brokenMyself = 503;

        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->openCreateState($entryId));
    }

    /**
     * CodeRabbit on #1130: on Jira Cloud the project owner's push lost its answer, and the
     * owner's connection is paused, so the author's token decides. Only the sender's own token
     * tells which account the sender books under; compared with a stored id the sender has
     * since left, the sender's worklog looked like someone else's, and the author's run booked
     * the entry again.
     */
    public function testOnJiraCloudTheAuthorsTokenCannotTellTheSendersAccountAndKeepsTheCreateOpen(): void
    {
        $this->cloud = true;
        $this->ticketSystem->setDeploymentType(DeploymentType::CLOUD);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setRemoteAccountId('acc-old-account')->setAvoidConnection(true);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->openCreateState($entryId));
    }

    /**
     * A new entry, never sent before, is booked with one create; the ticket's worklogs are not
     * read, however many it holds.
     */
    public function testANewEntryIsBookedWithoutReadingTheTicketsWorklogs(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $fresh = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $fresh);

        $this->jiraClient($developer, $ticketSystem)->updateEntryJiraWorkLog($fresh);
        $this->entityManager->flush();

        self::assertSame(0, $this->worklogListReads);
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        $linked = $this->reloadEntry($entryId);
        self::assertSame(9001, $linked->getWorklogId());
        // The create is answered: a link stored by a caller that does not delete its row is
        // recognised by the next decision instead of being looked for anew.
        self::assertEquals(9001, $this->entityManager->getConnection()->fetchOne('SELECT answered_worklog_id FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
    }

    /**
     * On Jira Cloud a worklog names its author by account id only, and connecting Jira stores
     * no account id. The author's own run stores the account id its worklog search read, even
     * though its create then loses its answer; so the project owner's run that retries the
     * lost push recognises the author's worklog.
     */
    public function testOnJiraCloudAProjectOwnersRunLinksTheWorklogTheAuthorsLostPushBooked(): void
    {
        $this->cloud = true;
        $this->ticketSystem->setDeploymentType(DeploymentType::CLOUD);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret(''));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();

        $run = $this->sync(asProjectOwner: true);

        $authorRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $authorRow);
        self::assertSame('acc-developer', $authorRow->getRemoteAccountId());
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * The push after an authorization (JiraOAuthCallbackAction) decides the user's lost
     * creates first, then pushes: the entry takes its worklog over instead of being refused
     * until the next save or sync run.
     */
    public function testThePushAfterAnAuthorizationTakesOverTheWorklogWhoseAnswerWasLost(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settleOfAuthor($developer, $ticketSystem, 10);
        $this->jiraClient($developer, $ticketSystem)->updateEntriesJiraWorkLogsLimited(10, 1);

        self::assertSame([], $leftOpen);
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * Own review on #1130: the push after an authorization while a create's answer is lost and
     * its lease still runs. The create is reported busy, and the push books nothing beside it.
     */
    public function testThePushAfterAnAuthorizationBooksNothingWhileALostCreateCools(): void
    {
        // The push after an authorization books the entries of the last days only.
        $clock = self::getContainer()->get(AppClock::class);
        self::assertInstanceOf(AppClock::class, $clock);
        $entry = $this->createSyncEntry($this->developer, $clock->today()->format('Y-m-d'));
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $this->loseNextCreateAnswer = true;
        $this->jiraClient($developer, $ticketSystem)->updateEntriesJiraWorkLogsLimited(10, 1);
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        [$developer, $ticketSystem] = $this->freshRunArguments();
        $leftOpen = $reconciler->settleOfAuthor($developer, $ticketSystem, 10);
        $this->jiraClient($developer, $ticketSystem)->updateEntriesJiraWorkLogsLimited(10, 1);

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertCount(1, $leftOpen);
        self::assertSame(WorklogCreateAttemptReason::BUSY, $leftOpen[0][1]);
        self::assertCount(1, $this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
    }

    /**
     * #1144: a create whose lease another request holds right now (its create in flight, or a
     * decision of a save) is that request's to finish, not an error of the sync run. A create
     * waiting out a lost answer holds its lease without a token and is still reported.
     */
    #[DataProvider('leaseOfAnOpenCreateProvider')]
    public function testARunReportsAnOpenCreateOnlyWhenNoRequestWorksOnIt(?string $leaseToken, bool $reported): void
    {
        $entryId = $this->deletedEntryWithAnUndeletableLostCreate();
        $this->entityManager->getConnection()->executeStatement("UPDATE worklog_create_attempts SET lease_token = ?, lease_until = '2999-01-01 00:00:00' WHERE entry_ref = ?", [$leaseToken, $entryId]);

        $run = $this->sync();

        self::assertSame($reported, str_contains(self::describe($run), 'entry ' . $entryId . ' may have reached Jira'), self::describe($run));
        self::assertSame($reported ? SyncRunStatus::COMPLETED_WITH_ERRORS : SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
        self::assertSame(1, $run->getCounters()['lost_push_open'] ?? 0, self::describe($run));
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function leaseOfAnOpenCreateProvider(): iterable
    {
        yield 'held by another request' => ['another request', false];
        yield 'waiting out a lost answer' => [null, true];
    }

    /**
     * #1144, the issue's case: a save of the entry books it while the run goes on. The run's push
     * of the entry finds its create in flight and leaves the entry to that save, without an error.
     */
    public function testARunLeavesAnEntryWhoseCreateIsInFlightToTheRequestThatSendsIt(): void
    {
        $entry = $this->sentCreate($this->createSyncEntry($this->developer, self::DAY), 'TIM-1');
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->entityManager->getConnection()->executeStatement("UPDATE worklog_create_attempts SET lease_token = 'another request', lease_until = '2999-01-01 00:00:00' WHERE entry_ref = ?", [$entryId]);

        $run = $this->sync();

        self::assertSame([], $this->writes, self::describe($run));
        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus(), self::describe($run));
        self::assertArrayNotHasKey('errors', $run->getCounters(), self::describe($run));
        self::assertSame(1, $run->getCounters()['push_in_flight'] ?? 0, self::describe($run));
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * #1144: another request opens a create of the entry, or books it and links it, after the
     * run's push decided the entry's open creates: the push books nothing and is no error.
     */
    #[DataProvider('createOfAnotherRequestProvider')]
    public function testARunLeavesAnEntryToTheRequestThatOpensOrLinksItsCreateMeanwhile(string $meanwhile): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->openOrLinkACreateOfTheEntryOnTheIssueRead($entryId, $meanwhile, 'another request');

        $run = $this->sync();

        self::assertNull($this->onIssueRead, 'the push read the issue before its create');
        self::assertSame([], $this->writes, self::describe($run));
        self::assertArrayNotHasKey('errors', $run->getCounters(), self::describe($run));
        self::assertSame(1, $run->getCounters()['push_in_flight'] ?? 0, self::describe($run));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function createOfAnotherRequestProvider(): iterable
    {
        yield 'create opened' => ['opened'];
        yield 'entry linked' => ['linked'];
    }

    /**
     * Another request acts on the entry when the next decision reads the issue: it opens a create
     * of the entry under its own lease ('opened'; without a lease token, the create lost its
     * answer), or books the entry and links it ('linked').
     */
    private function openOrLinkACreateOfTheEntryOnTheIssueRead(int $entryId, string $meanwhile, ?string $leaseToken): void
    {
        $userId = (int) $this->developer->getId();
        $connection = $this->entityManager->getConnection();
        $this->onIssueRead = function () use ($connection, $entryId, $userId, $meanwhile, $leaseToken): void {
            $this->onIssueRead = null;
            if ('linked' === $meanwhile) {
                $connection->executeStatement('UPDATE entries SET worklog_id = 7777 WHERE id = ?', [$entryId]);

                return;
            }

            $connection->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'lease_token' => $leaseToken, 'lease_until' => '2999-01-01 00:00:00']);
        };
    }

    /**
     * #1144: of two open creates of the entry, one is busy and one is left open for a person.
     * The run's push is refused naming the one left open, an error of the run.
     */
    public function testARunReportsTheCreateLeftOpenBesideABusyOne(): void
    {
        $entryId = $this->entryWithAnUnattributableCreate();
        $userId = (int) $this->developer->getId();
        $connection = $this->entityManager->getConnection();
        // The busy one first, as the entry's creates are decided in the order they were opened.
        $connection->executeStatement('UPDATE worklog_create_attempts SET id = id + 1000 WHERE entry_ref = ?', [$entryId]);
        $connection->insert('worklog_create_attempts', ['id' => 1, 'entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'lease_token' => 'another request', 'lease_until' => '2999-01-01 00:00:00']);

        $run = $this->sync();

        self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('push_in_flight', $run->getCounters(), self::describe($run));
        self::assertStringContainsString(WorklogCreateAttemptReason::UNATTRIBUTABLE->message(), self::describe($run));
    }

    /**
     * #1144: of two open creates of the entry, the older is in flight and the newer waits out a
     * lost answer. The run's push is refused naming the one waiting, an error of the run.
     */
    public function testARunReportsTheCreateWaitingOutALostAnswerBesideOneInFlight(): void
    {
        $entryId = $this->entryWithAnUnattributableCreate();
        $userId = (int) $this->developer->getId();
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("UPDATE worklog_create_attempts SET id = id + 1000, lease_token = NULL, lease_until = '2999-01-01 00:00:00' WHERE entry_ref = ?", [$entryId]);
        $connection->insert('worklog_create_attempts', ['id' => 1, 'entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'lease_token' => 'another request', 'lease_until' => '2999-01-01 00:00:00']);

        $run = $this->sync();

        self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('push_in_flight', $run->getCounters(), self::describe($run));
        self::assertStringContainsString('Entry ' . $entryId . ' is not booked', self::describe($run));
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
    }

    /**
     * #1144: the cron's pass over the open creates of a ticket system leaves out a create whose
     * lease another request holds, as a single run does.
     */
    public function testACronRunReportsNoOpenCreateAnotherRequestWorksOn(): void
    {
        $entryId = $this->deletedEntryWithAnUndeletableLostCreate();
        $this->entityManager->getConnection()->executeStatement("UPDATE worklog_create_attempts SET lease_token = 'another request', lease_until = '2999-01-01 00:00:00' WHERE entry_ref = ?", [$entryId]);
        $connection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $connection);
        $connection->setSyncEnabled(true);
        $this->entityManager->flush();
        [, $ticketSystem] = $this->freshRunArguments();
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $runs = $service->syncTicketSystem($ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertNotSame([], $runs);
        foreach ($runs as $run) {
            self::assertStringNotContainsString('entry ' . $entryId . ' may have reached Jira', self::describe($run));
        }
    }

    /**
     * #1154: the entry's create waits out a lost answer, so the run's push cannot claim it, and its
     * lease runs out before the run looks at the refusal. Nobody works on the create: the run
     * reports it as an error, not as in flight elsewhere.
     */
    public function testARunReportsACreateWhoseLeaseRanOutAfterItsClaimFailed(): void
    {
        $clock = $this->leaseRunsOutAfterAFailedClaim();
        $entry = $this->sentCreate($this->createSyncEntry($this->developer, self::DAY), 'TIM-1');
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->entityManager->getConnection()->executeStatement('UPDATE worklog_create_attempts SET lease_token = NULL, lease_until = ? WHERE entry_ref = ?', [$clock->now()->modify('+100 seconds')->format('Y-m-d H:i:s'), $entryId]);

        $run = $this->sync();

        self::assertSame([], $this->writes, self::describe($run));
        self::assertArrayNotHasKey('push_in_flight', $run->getCounters(), self::describe($run));
        self::assertStringContainsString('Entry ' . $entryId . ' is not booked', self::describe($run));
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus(), self::describe($run));
    }

    /**
     * #1154: as above, in the cron's pass over the open creates of a ticket system. The create the
     * pass could not claim and whose lease ran out meanwhile is reported as left open.
     */
    public function testACronRunReportsAnOpenCreateWhoseLeaseRanOutAfterItsClaimFailed(): void
    {
        $clock = $this->leaseRunsOutAfterAFailedClaim();
        $entryId = $this->deletedEntryWithAnUndeletableLostCreate();
        $this->entityManager->getConnection()->executeStatement('UPDATE worklog_create_attempts SET lease_token = NULL, lease_until = ? WHERE entry_ref = ?', [$clock->now()->modify('+100 seconds')->format('Y-m-d H:i:s'), $entryId]);
        $connection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $connection);
        $connection->setSyncEnabled(true);
        $this->entityManager->flush();
        [, $ticketSystem] = $this->freshRunArguments();
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $runs = $service->syncTicketSystem($ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertNotSame([], $runs);
        self::assertStringContainsString('entry ' . $entryId . ' may have reached Jira', implode("\n", array_map(self::describe(...), $runs)));
    }

    /**
     * #1154: another request opens a create of the entry after the run's push decided the entry's
     * open creates, and loses its answer. Nobody works on that create: the push's refusal is an
     * error of the run, not a create in flight elsewhere.
     */
    public function testARunReportsTheCreateAnotherRequestOpenedAndLostTheAnswerOfMeanwhile(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->openOrLinkACreateOfTheEntryOnTheIssueRead($entryId, 'opened', null);

        $run = $this->sync();

        self::assertNull($this->onIssueRead, 'the push read the issue before its create');
        self::assertSame([], $this->writes, self::describe($run));
        self::assertArrayNotHasKey('push_in_flight', $run->getCounters(), self::describe($run));
        self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
    }

    /**
     * The outbox's clock, and a claim the lease of a row refuses: the lease then runs out (the
     * clock moves past it) before the caller looks at the row again.
     */
    private function leaseRunsOutAfterAFailedClaim(): MockClock
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $allowed = self::getContainer()->getParameter('app.worklog_create_attempts.allowed_outer_transactions');
        self::assertIsNumeric($allowed);
        $clock = new MockClock();
        self::getContainer()->set(WorklogCreateAttempts::class, new class($entityManager, $clock, (int) $allowed) extends WorklogCreateAttempts {
            public function __construct(EntityManagerInterface $entityManager, private readonly MockClock $mockClock, int $allowed)
            {
                parent::__construct($entityManager, $mockClock, $allowed);
            }

            public function claim(int $id): ?string
            {
                $token = parent::claim($id);
                if (null === $token) {
                    $this->mockClock->sleep(200);
                }

                return $token;
            }
        });

        return $clock;
    }

    /**
     * #1144: a run whose push of the entry is refused because the entry's create waits out a lost
     * answer reports that create once, with the refusal, not a second time as left open.
     */
    public function testARunReportsTheCreateItsPushWasRefusedForOnce(): void
    {
        // The second run must fall within the cooling lease the first one wrote.
        $this->freezeTheOutboxClock();
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        self::assertTrue($this->hasOpenCreate($entryId));

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
        self::assertArrayNotHasKey('lost_push_unresolved', $run->getCounters(), self::describe($run));
        self::assertStringContainsString('Entry ' . $entryId . ' is not booked', self::describe($run));
    }

    /**
     * Own review on #1130: a create is refused while any row of the entry is open that "local
     * wins" did not set aside under its lease, also one that holds no lease token.
     *
     * @param array<string, string> $row
     */
    #[DataProvider('openRowWithoutTokenProvider')]
    public function testACreateIsRefusedWhileARowWithoutALeaseTokenIsOpen(array $row): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $userId = (int) $this->developer->getId();
        $connection = $this->entityManager->getConnection();
        $connection->insert('worklog_create_attempts', $row + ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId]);

        try {
            $this->attempts()->open($entry, (int) $this->ticketSystem->getId(), 'TIM-1', null, $userId, null);
            self::fail('Expected the create to be refused');
        } catch (JiraApiException $jiraApiException) {
            self::assertSame(409, $jiraApiException->getCode());
            self::assertStringContainsString('may have reached Jira without an answer', $jiraApiException->getMessage());
        }

        self::assertCount(1, $connection->fetchFirstColumn('SELECT id FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function openRowWithoutTokenProvider(): iterable
    {
        yield 'released' => [['state' => 'pending']];
        yield 'answer lost, cooling' => [['state' => 'pending', 'lease_until' => '2999-01-01 00:00:00']];
        yield 'unresolved' => [['state' => 'unresolved', 'reason' => 'unattributable']];
    }

    /** "Local wins" sets a row it holds aside: its forced push opens a create beside it. */
    public function testACreateGoesThroughBesideARowSetAsideUnderItsLease(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $userId = (int) $this->developer->getId();
        $connection = $this->entityManager->getConnection();
        $connection->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'unresolved', 'reason' => 'unattributable', 'lease_token' => 'held', 'lease_until' => '2999-01-01 00:00:00']);
        $heldId = (int) $connection->lastInsertId();
        $attempts = $this->attempts();
        $attempts->setAside($heldId, 'held');

        try {
            [$id] = $attempts->open($entry, (int) $this->ticketSystem->getId(), 'TIM-1', null, $userId, null);
        } finally {
            $attempts->putBack($heldId);
        }

        self::assertGreaterThan($heldId, $id);
    }

    /**
     * Jira stamps created and updated in milliseconds and gives a new worklog the same value
     * for both (measured on Jira Server 9.12). A difference within the second still counts as
     * unedited, in case another Jira stamps them a moment apart; no person edits that fast.
     */
    public function testAWorklogUpdatedWithinTheSecondOfItsCreationIsTakenOver(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $stored = $this->jiraWorklogs[9001];
        $stored['worklog']['created'] = '2030-05-14T10:05:00.120+0000';
        $stored['worklog']['updated'] = '2030-05-14T11:05:00.950+0100';
        $this->jiraWorklogs[9001] = $stored;

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * On Jira Server a worklog names its author by Jira user name, and the import stores that
     * name as the user's remote id where it differs from the TimeTracker username. A check
     * under the author's token, the sender's (a project owner's) being paused, still
     * recognises the sender's worklog by it.
     */
    public function testAServerWorklogOfTheSenderIsRecognisedByTheJiraUserNameStoredForThem(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog']['author'] = ['name' => 'sebastian.mendel'];
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setRemoteAccountId('sebastian.mendel')->setAvoidConnection(true);
        $this->entityManager->flush();

        // The sender's connection is paused: the author's token checks the worklog.
        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * #1110 security review: a Jira Server user whose name equals the sender's TimeTracker
     * username is another person when the sender's own Jira name is stored. Their worklog,
     * carrying the entry's marker, is not the sender's: the check under the author's token
     * neither takes it over nor deletes it.
     */
    public function testAWorklogOfAnotherJiraUserNamedLikeTheSenderIsNotTheSenders(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog']['author'] = ['name' => (string) $this->admin->getUsername()];
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setRemoteAccountId('sebastian.mendel')->setAvoidConnection(true);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertNotContains('PUT issue/TIM-1/worklog/9001', $this->writes, self::describe($run));
        self::assertNotContains('DELETE issue/10001/worklog/9001', $this->writes, self::describe($run));
        self::assertArrayHasKey(9001, $this->jiraWorklogs);
        self::assertNotSame(9001, $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * Code review on #1130: the sender was renamed in Jira Server after their Jira name was
     * stored. Under the author's token the worklog's author no longer matches the stored name;
     * that proves nothing unless another user's connection names that author. Read as someone
     * else's, the create was closed and the entry booked twice.
     *
     * @param list<string> $writes
     */
    #[DataProvider('renamedSenderProvider')]
    public function testAServerWorklogUnderTheSendersNewJiraNameKeepsTheCreateOpenUnlessAnotherUserClaimsIt(bool $claimedByAnother, array $writes): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog']['author'] = ['name' => 'sebastian.mendel.renamed'];
        $this->entityManager->clear();
        $rows = $this->entityManager->getRepository(UserTicketsystem::class);
        $senderRow = $rows->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        $authorRow = $rows->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        self::assertInstanceOf(UserTicketsystem::class, $authorRow);
        $senderRow->setRemoteAccountId('sebastian.mendel')->setAvoidConnection(true);
        $authorRow->setRemoteAccountId($claimedByAnother ? 'sebastian.mendel.renamed' : null);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame($writes, $this->writes, self::describe($run));
        if (!$claimedByAnother) {
            self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->openCreateState($entryId));
        }
    }

    /**
     * @return iterable<string, array{bool, list<string>}>
     */
    public static function renamedSenderProvider(): iterable
    {
        yield 'nobody claims the new name' => [false, ['POST issue/TIM-1/worklog']];
        yield "the new name is the author's" => [true, ['POST issue/TIM-1/worklog', 'POST issue/TIM-1/worklog']];
    }

    /**
     * With no Jira id stored for the sender, a Server worklog whose author name is the sender's
     * TimeTracker username is the sender's, as JiraAuthorMapper matches it, unless another
     * user's connection has that name stored as its Jira id.
     */
    #[DataProvider('usernameClaimProvider')]
    public function testWithoutAStoredIdTheSendersUsernameNamesTheirWorklogUnlessAnotherUserClaimsIt(bool $claimedByAnother): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $adminName = (string) $this->admin->getUsername();
        $this->jiraWorklogs[9001]['worklog']['author'] = ['name' => strtoupper($adminName)];
        $this->entityManager->clear();
        $rows = $this->entityManager->getRepository(UserTicketsystem::class);
        $senderRow = $rows->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        $authorRow = $rows->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        self::assertInstanceOf(UserTicketsystem::class, $authorRow);
        $senderRow->setRemoteAccountId(null)->setAvoidConnection(true);
        $authorRow->setRemoteAccountId($claimedByAnother ? $adminName : null);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(!$claimedByAnother, in_array('PUT issue/TIM-1/worklog/9001', $this->writes, true), self::describe($run));
        self::assertSame(!$claimedByAnother, 9001 === $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * Round 6: with no Jira id stored for the sender, a Server worklog whose author name is not
     * the sender's TimeTracker username may still be theirs (a Jira name that differs from the
     * username, which nothing stores on Server). It is not taken for someone else's, which would
     * close the create as "booked nothing" and book the time twice: the create stays open.
     */
    public function testWithoutAStoredIdAServerWorklogUnderAnotherNameLeavesTheCreateUnattributed(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog']['author'] = ['name' => 'jira-name-of-the-sender'];
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setRemoteAccountId(null)->setAvoidConnection(true);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(WorklogCreateAttemptReason::UNATTRIBUTABLE->value, $this->entityManager->getConnection()->fetchOne('SELECT reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]), self::describe($run));
    }

    /**
     * Round 6, the other direction: a worklog without the entry's marker is never asked about,
     * so an unknown Server author on it does not hold the create. The create is decided as
     * having booked nothing and is sent again.
     */
    public function testWithoutAStoredIdAnUnmarkedServerWorklogOfAnUnknownAuthorDoesNotHoldTheCreate(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog'] = ['comment' => 'booked by hand', 'author' => ['name' => 'jira-name-of-someone']] + $this->jiraWorklogs[9001]['worklog'];
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setRemoteAccountId(null)->setAvoidConnection(true);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertFalse($this->entityManager->getConnection()->fetchOne('SELECT reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]), self::describe($run));
    }

    /**
     * A Jira name stored on another connection of the sender (the schema allows two to one ticket
     * system) is no other user's claim: the worklog stays unknown rather than somebody else's.
     */
    public function testWithoutAStoredIdANameStoredOnAnotherConnectionOfTheSenderIsNoClaim(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog']['author'] = ['name' => 'jira-name-of-the-sender'];
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()], ['id' => 'ASC']);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setRemoteAccountId(null)->setAvoidConnection(true);
        $admin = $this->entityManager->find(User::class, $this->admin->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $admin);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        $this->entityManager->persist(new UserTicketsystem()->setUser($admin)->setTicketSystem($ticketSystem)->setAccessToken('')->setTokenSecret('')->setAvoidConnection(true)->setRemoteAccountId('jira-name-of-the-sender'));
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(WorklogCreateAttemptReason::UNATTRIBUTABLE->value, $this->entityManager->getConnection()->fetchOne('SELECT reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]), self::describe($run));
    }

    /**
     * A worklog whose author another user's connection names as its Jira id (by user name, or by
     * account id where Jira gives one) is that user's, also when the sender has no stored id: it
     * is left alone and the create is decided without it.
     *
     * @param array<string, string> $author
     */
    #[DataProvider('otherUsersAuthorProvider')]
    public function testWithoutAStoredIdAServerWorklogOfAnotherConnectedUserIsNotTheSenders(array $author, string $storedForTheDeveloper): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog']['author'] = $author;
        $this->entityManager->clear();
        $rows = $this->entityManager->getRepository(UserTicketsystem::class);
        $senderRow = $rows->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        $authorRow = $rows->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        self::assertInstanceOf(UserTicketsystem::class, $authorRow);
        $senderRow->setRemoteAccountId(null)->setAvoidConnection(true);
        $authorRow->setRemoteAccountId($storedForTheDeveloper);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertNotContains('PUT issue/TIM-1/worklog/9001', $this->writes, self::describe($run));
        self::assertNotContains('DELETE issue/10001/worklog/9001', $this->writes, self::describe($run));
        self::assertNotSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->entityManager->getConnection()->fetchOne('SELECT reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]), self::describe($run));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function otherUsersAuthorProvider(): iterable
    {
        yield 'by user name' => [['name' => 'jira-name-of-the-developer'], 'jira-name-of-the-developer'];
        yield 'by account id' => [['accountId' => 'jira-id-of-the-developer'], 'jira-id-of-the-developer'];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function usernameClaimProvider(): iterable
    {
        yield 'unclaimed' => [false];
        yield 'claimed by another user' => [true];
    }

    /**
     * #1110 F2: another request linked the entry to a worklog after this request loaded it (a
     * grid save, say). A create from the stale state would book a second worklog: it is
     * refused before anything is sent.
     */
    public function testACreateIsRefusedWhenTheEntryWasLinkedAfterTheRequestLoadedIt(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->entityManager->getConnection()->executeStatement('UPDATE entries SET worklog_id = 8000 WHERE id = ?', [$entryId]);

        try {
            $this->attempts()->open($entry, (int) $this->ticketSystem->getId(), 'TIM-1', null, $this->developer->getId(), null);
            self::fail('Expected the create to be refused');
        } catch (JiraApiException $jiraApiException) {
            self::assertSame(409, $jiraApiException->getCode());
            self::assertStringContainsString('linked to worklog 8000 meanwhile', $jiraApiException->getMessage());
        }

        self::assertFalse($this->hasOpenCreate($entryId));
        [$id] = $this->attempts()->open($entry, (int) $this->ticketSystem->getId(), 'TIM-1', null, $this->developer->getId(), 8000);
        self::assertGreaterThan(0, $id);
    }

    /**
     * The entry was linked to another worklog since its lost create (a later save booked it
     * anew): the worklog the lost create booked is a duplicate and is deleted; the link stays.
     */
    public function testAnEntryLinkedToAnotherWorklogSinceItsLostCreateHasTheMarkedWorklogDeleted(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->copyWorklog(9001, 9002);
        $this->jiraWorklogs[9002]['worklog']['comment'] = 'booked by the grid';
        $this->entityManager->getConnection()->executeStatement('UPDATE entries SET worklog_id = 9002, synced_to_ticketsystem = 1 WHERE id = ?', [$entryId]);

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame([9002], array_keys($this->jiraWorklogs));
        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review 4, cell "marked worklogs: one linked to the entry, one free": the entry is
     * linked to one worklog carrying its marker, listed first; another worklog of the sender
     * carries the marker too. That one is a duplicate: it is deleted, the entry keeps its link.
     */
    public function testAFreeMarkedWorklogBesideTheOneTheEntryIsLinkedToIsDeleted(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->copyWorklog(9001, 9002);
        $this->entityManager->getConnection()->executeStatement('UPDATE entries SET worklog_id = 9001, synced_to_ticketsystem = 1 WHERE id = ?', [$entryId]);
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9002'], $this->writes);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review 4, same cell, the entry linked to that worklog already when the create was
     * sent (link_before): the free worklog is still the duplicate, never taken over in place of
     * the linked one.
     */
    public function testAFreeMarkedWorklogIsNotTakenOverInPlaceOfTheOneTheEntryWasLinkedToBefore(): void
    {
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret(''));
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $entry->setWorklogId(9001)->setSyncedToTicketsystem(true);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->jiraWorklogs[9001] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(9001, '#' . $entryId . ': Development: work', self::DAY . 'T09:00:00.000+0000', 3600)];
        $this->copyWorklog(9001, 9002);
        $this->sentCreate($entry, 'TIM-1');
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertSame(['DELETE issue/TIM-1/worklog/9002'], $this->writes);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 F3: every step of a create checks its lease token. A step whose lease another
     * process took over writes nothing; the holder renews its lease, also when the renewal
     * changes no column (MariaDB counts changed rows only).
     */
    public function testAStepWhoseLeaseWasTakenOverWritesNothing(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $attempts = $this->attempts();
        [$id, $token] = $attempts->open($entry, (int) $this->ticketSystem->getId(), 'TIM-1', null, $this->developer->getId(), null);

        self::assertNull($attempts->claim($id), 'a lease that holds cannot be claimed');
        $attempts->answered($id, 'not-the-lease', 9001);
        $attempts->answerLost($id, 'not-the-lease');
        $row = $this->entityManager->getConnection()->fetchAssociative('SELECT state, answered_worklog_id FROM worklog_create_attempts WHERE id = ?', [$id]);
        self::assertSame(['state' => 'pending', 'answered_worklog_id' => null], $row);
        self::assertFalse($attempts->renew($id, 'not-the-lease'));
        self::assertTrue($attempts->renew($id, $token));
        self::assertTrue($attempts->renew($id, $token), 'a renewal within the same second changes no column');
        $open = $attempts->openFor($entryId);
        self::assertCount(1, $open);
        self::assertFalse($attempts->linkAndResolve($open[0], 'not-the-lease', 9001, 'TIM-1', $this->reloadEntry($entryId)->getVersion()));
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 F4: the import looks the hold-back up per worklog, after reading Jira. A create
     * opened while the import runs (after its worklog list was read) still holds its worklog
     * back.
     */
    public function testACreateOpenedWhileAnImportRunsHoldsItsWorklogBack(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setEnd('09:30')->setDuration(30);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->jiraWorklogs[501] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(501, '#' . $entryId . ': Development: work', self::DAY . 'T09:00:00.000+0000', 1800)];
        $this->onWorklogListRead = function () use ($entryId): void {
            $this->entityManager->getConnection()->insert('worklog_create_attempts', [
                'entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1',
                'sent_by_user_id' => $this->developer->getId(), 'author_user_id' => $this->developer->getId(), 'state' => 'pending',
            ]);
        };
        $service = self::getContainer()->get(ImportWorklogsService::class);
        self::assertInstanceOf(ImportWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();

        $run = $service->import($developer, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), 1, ['developer']);

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(1, $run->getCounters()['lost_push_held'] ?? 0, self::describe($run));
    }

    /**
     * #1110 F5: the entry's link names a worklog deleted in Jira by hand. Resolving a sync
     * conflict by force (ConflictResolutionService) clears it in memory and books a new
     * worklog, whose answer is lost. The create remembers the link the row held, so the next
     * forced push links the new worklog over it.
     */
    public function testAStaleLinkClearedInMemoryStillLetsTheNextRunLinkTheLostCreatesWorklog(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setWorklogId(8000)->setSyncedToTicketsystem(true);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;

        try {
            $this->forcePush($entryId);
            self::fail('Expected the lost answer to fail the push');
        } catch (JiraApiException) {
            // The answer was lost: the create stays open.
        }

        self::assertSame(8000, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        $this->leaseRunsOut();

        $this->forcePush($entryId);

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertCount(1, $this->jiraWorklogs);
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * CodeRabbit on #1130: the worklog a forced re-creation booked is held back while its
     * answer is lost, so a sync run inside the create's lease must not take the absence of the
     * entry's old worklog for a deletion in Jira: the entry is kept, and the decision after the
     * lease links it to the new worklog.
     */
    public function testASyncRunKeepsAnEntryWhoseForcedRecreationLostItsAnswer(): void
    {
        // A description of its own: the stored base then equals the entry, so the old worklog's
        // absence alone would delete it.
        $entryId = $this->entryWhoseForcedRecreationLostItsAnswer();

        $run = $this->sync();

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(0, $run->getCounters()['deleted_local'] ?? 0, self::describe($run));
        self::assertSame(1, $run->getCounters()['absence_lost_push'] ?? 0, self::describe($run));
        $this->leaseRunsOut();

        $run = $this->sync();

        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId(), self::describe($run));
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * CodeRabbit on #1130: as above, but the entry was changed locally since its last sync, so
     * the old worklog's absence would park it as orphaned rather than delete it. It is neither
     * parked nor deleted while the re-creation is open, and the decision after the lease links
     * it to the new worklog.
     */
    public function testASyncRunDoesNotParkAChangedEntryWhoseForcedRecreationLostItsAnswer(): void
    {
        $entryId = $this->entryWhoseForcedRecreationLostItsAnswer();
        $this->reloadEntry($entryId)->setDescription('planning, changed since the sync');
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(0, $run->getCounters()['orphaned'] ?? 0, self::describe($run));
        self::assertSame(1, $run->getCounters()['absence_lost_push'] ?? 0, self::describe($run));
        self::assertNotSame(WorklogSyncStatus::ORPHANED->value, $this->entityManager->getConnection()->fetchOne('SELECT status FROM worklog_sync_state WHERE entry_id = ?', [$entryId]));
        $this->leaseRunsOut();

        $run = $this->sync();

        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId(), self::describe($run));
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * CodeRabbit on #1130: a dry run in the create's lease counts the unchanged entry of a lost
     * re-creation as held, not as an entry it would delete.
     */
    public function testADryRunDoesNotCountAnEntryWhoseForcedRecreationLostItsAnswerAsDeleted(): void
    {
        $entryId = $this->entryWhoseForcedRecreationLostItsAnswer();

        $run = $this->sync(dryRun: true);

        self::assertSame(0, $run->getCounters()['would_delete_local'] ?? 0, self::describe($run));
        self::assertSame(1, $run->getCounters()['absence_lost_push'] ?? 0, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * CodeRabbit on #1130: a save changes the entry while a decision takes the worklog of its
     * lost create over, after the PUT left with the values the decision loaded. The link is not
     * stored for an entry that changed since: Jira would keep the old values. The next decision
     * recognises the PUT as its own write and sends the entry's current values.
     */
    public function testATakeOverDoesNotLinkAnEntryThatChangedDuringItsPut(): void
    {
        [$entryId, $reconciler] = $this->takeOverWhilePutRuns("UPDATE entries SET description = 'changed during the PUT', version = version + 1 WHERE id = ?");

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertTrue($this->hasOpenCreate($entryId));
        $this->leaseRunsOut();
        $this->entityManager->clear();

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        $comment = $this->jiraWorklogs[9001]['worklog']['comment'] ?? null;
        self::assertIsString($comment);
        self::assertStringContainsString('changed during the PUT', $comment);
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * CodeRabbit on #1130: a save changes the entry's ticket while a decision takes the worklog
     * of its lost create over on the old ticket. The link is not stored for an entry that no
     * longer names that ticket; the next decision deletes the worklog, which the entry does not
     * book any more.
     */
    public function testATakeOverDoesNotLinkAWorklogOnATicketTheEntryLeftMeanwhile(): void
    {
        [$entryId, $reconciler] = $this->takeOverWhilePutRuns("UPDATE entries SET ticket = 'TIM-2' WHERE id = ?");

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertTrue($this->hasOpenCreate($entryId));
        $this->leaseRunsOut();
        $this->entityManager->clear();

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * CodeRabbit on #1130: Jira answers the takeover's PUT with 200 but without the worklog. That
     * answer does not confirm the update, which may still land: the row cools down as after a
     * lost PUT instead of being resolved, and the next decision takes the worklog over.
     */
    public function testATakeOverWhosePutAnswerNamesNoWorklogIsNotResolved(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->emptyPutAnswer = true;
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(['state' => 'pending', 'reason' => 'put_failed'], $this->openCreateState($entryId));
        $this->leaseRunsOut();

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
    }

    /**
     * CodeRabbit on #1130: the create's answer named its worklog, but the link was not stored.
     * Someone then removed the marker from the worklog's comment in Jira. The worklog the answer
     * named is still the create's: it counts as edited, and nothing is booked again.
     */
    public function testTheAnsweredWorklogOfACreateStillCountsWithoutItsMarker(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->entityManager->getConnection()->executeStatement('UPDATE worklog_create_attempts SET answered_worklog_id = 9001 WHERE entry_ref = ?', [$entryId]);
        $this->leaseRunsOut();
        $this->jiraWorklogs[9001]['worklog'] = ['comment' => 'booked by hand', 'updated' => '2030-05-15T08:00:00.000+0000'] + $this->jiraWorklogs[9001]['worklog'];

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(['state' => 'unresolved', 'reason' => 'edited'], $this->openCreateState($entryId), self::describe($run));
        self::assertSame(1, $this->developerEntryCount(), self::describe($run));
    }

    /**
     * Code review on #1130: the create's answer named its worklog, but the link was not stored,
     * and the user who sent it has since been deleted. The answer alone tells the worklog is the
     * create's: it is taken over instead of the create staying unattributable for good.
     */
    public function testTheAnsweredWorklogOfACreateWhoseSenderIsDeletedIsTakenOver(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->entityManager->getConnection()->executeStatement('UPDATE worklog_create_attempts SET answered_worklog_id = 9001, sent_by_user_id = NULL WHERE entry_ref = ?', [$entryId]);
        $this->leaseRunsOut();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * Code review on #1130: on Jira Cloud the project owner's create was answered, the link not
     * stored, and the owner's connection is paused, so the author's token decides. That token
     * cannot tell the owner's account, but the answer already named the worklog: it is taken
     * over.
     */
    public function testOnJiraCloudTheAnsweredWorklogOfAPausedSendersCreateIsTakenOver(): void
    {
        $this->cloud = true;
        $this->ticketSystem->setDeploymentType(DeploymentType::CLOUD);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->entityManager->getConnection()->executeStatement('UPDATE worklog_create_attempts SET answered_worklog_id = 9001 WHERE entry_ref = ?', [$entryId]);
        $this->leaseRunsOut();
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setAvoidConnection(true);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1130, decided by the maintainer: "local wins" closes a create a fresh decision leaves
     * unresolved and books the entry. Jira holds a worklog with the entry's marker whose author
     * cannot be told (its sender was deleted); booking the entry anew may book it twice, a risk
     * the maintainer accepted.
     * The answer names why the create was open.
     */
    public function testLocalWinsClosesAnUnresolvedCreateAndBooksTheEntry(): void
    {
        $entryId = $this->entryWithAnUnattributableCreate();

        $result = $this->localWins($entryId);

        self::assertTrue($result->resolved, $result->reason);
        self::assertSame([WorklogCreateAttemptReason::UNATTRIBUTABLE->message()], $result->closedCreates);
        self::assertSame(['POST issue/TIM-1/worklog', 'POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1130, decided by the maintainer: "local wins" is the way out for a create whose issue's
     * worklogs cannot be read, which no decision ever closes (a Jira total higher than the
     * worklogs it lists, say). The create is closed and the entry booked.
     */
    public function testLocalWinsClosesACreateWhoseWorklogsCannotBeReadAndBooksTheEntry(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->brokenWorklogLists['TIM-1'] = 500;
        $run = $this->sync();
        self::assertSame(['state' => 'pending', 'reason' => 'lookup_failed'], $this->openCreateState($entryId), self::describe($run));

        $result = $this->localWins($entryId);

        self::assertTrue($result->resolved, $result->reason);
        self::assertSame([WorklogCreateAttemptReason::LOOKUP_FAILED->message()], $result->closedCreates);
        self::assertSame(['POST issue/TIM-1/worklog', 'POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * Own review on #1130: "local wins" leaves a create unresolved, but its forced POST loses the
     * answer. The create is not closed: the next resolution still finds it, and still warns that
     * Jira may hold its worklog.
     */
    public function testLocalWinsKeepsTheCreateOpenWhenTheForcedWriteFails(): void
    {
        $entryId = $this->entryWithAnUnattributableCreate();
        $openId = $this->entityManager->getConnection()->fetchOne('SELECT id FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]);
        $this->loseNextCreateAnswer = true;

        try {
            $this->localWins($entryId);
            self::fail('Expected the lost answer to fail the forced push');
        } catch (JiraApiException) {
            // The forced POST lost its answer.
        }

        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->entityManager->getConnection()->fetchAssociative('SELECT state, reason FROM worklog_create_attempts WHERE id = ?', [$openId]));
        self::assertSame(['POST issue/TIM-1/worklog', 'POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * Own review on #1130: of two open creates of the entry, the second is in flight. "Local
     * wins" is refused, and the first is not closed either.
     */
    public function testLocalWinsClosesNoCreateWhileAnotherCreateOfTheEntryIsBusy(): void
    {
        $entryId = $this->entryWithAnUnattributableCreate();
        $connection = $this->entityManager->getConnection();
        $openId = $connection->fetchOne('SELECT id FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]);
        $userId = (int) $this->developer->getId();
        $connection->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => $userId, 'author_user_id' => $userId, 'state' => 'pending', 'lease_token' => 'held-elsewhere', 'lease_until' => '2999-01-01 00:00:00']);

        $result = $this->localWins($entryId);

        // #1142: a refusal the conflict dialog shows, not a Jira error.
        self::assertFalse($result->resolved);
        self::assertSame(ConflictResolutionService::CREATE_IN_FLIGHT, $result->reason);
        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $connection->fetchAssociative('SELECT state, reason FROM worklog_create_attempts WHERE id = ?', [$openId]));
        self::assertCount(2, $connection->fetchFirstColumn('SELECT id FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * #1130: a create whose POST may still land (its lease runs) is not closed by "local
     * wins": the resolution is refused as before, and nothing is booked.
     */
    public function testLocalWinsIsRefusedWhileACreateIsBusy(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();

        $result = $this->localWins($entryId);

        // #1142: a refusal the conflict dialog shows, not a Jira error.
        self::assertFalse($result->resolved);
        self::assertSame(ConflictResolutionService::CREATE_IN_FLIGHT, $result->reason);
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * #1142: the conflict dialog's request is answered with 422 and the refusal in the user's
     * language, not with 502 and Jira's English message.
     */
    public function testLocalWinsAnswersARefusalInTheUsersLanguageWhileACreateIsBusy(): void
    {
        // "Local wins" must fall within the cooling lease the run wrote.
        $this->freezeTheOutboxClock();
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $localeSwitcher = self::getContainer()->get(LocaleSwitcher::class);
        self::assertInstanceOf(LocaleSwitcher::class, $localeSwitcher);
        $localeSwitcher->setLocale('de');
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $translator);
        $german = $translator->trans(ConflictResolutionService::CREATE_IN_FLIGHT, locale: 'de');

        $response = $this->resolveThroughTheAction($entryId, 'local');

        self::assertNotSame(ConflictResolutionService::CREATE_IN_FLIGHT, $german);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['message' => $german], json_decode((string) $response->getContent(), true, 4, JSON_THROW_ON_ERROR));
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
    }

    /**
     * #1142: a create of the entry opened by another request after "local wins" decided the
     * entry's creates, or one that linked the entry meanwhile, refuses the forced push the same
     * way. The entry is orphaned: it names a worklog Jira no longer holds, which the push clears
     * before its create. The refusal leaves the row as the other request stored it, also after
     * a later flush of the same entity manager.
     */
    #[DataProvider('createOfAnotherRequestProvider')]
    public function testLocalWinsIsRefusedWhenACreateOfTheEntryOpensMeanwhile(string $meanwhile): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $entry->setWorklogId(4242)->setSyncedToTicketsystem(true);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->openOrLinkACreateOfTheEntryOnTheIssueRead($entryId, $meanwhile, 'held-elsewhere');

        $result = $this->localWins($entryId);

        self::assertNull($this->onIssueRead, 'the forced push read the issue before its create');
        self::assertFalse($result->resolved);
        self::assertSame(ConflictResolutionService::CREATE_IN_FLIGHT, $result->reason);
        self::assertSame([], $this->writes);
        $storedLink = $this->entityManager->getConnection()->fetchOne('SELECT worklog_id FROM entries WHERE id = ?', [$entryId]);
        self::assertIsNumeric($storedLink, 'the refused push cleared the link');
        self::assertSame('linked' === $meanwhile ? 7777 : 4242, (int) $storedLink);
    }

    /**
     * #1130: "local wins" decides an unresolved create afresh before it closes it. The sync
     * found two worklogs of the sender with the entry's marker; the user deleted the extra one
     * in Jira, and the entry takes the other over instead of booking a second one.
     */
    public function testLocalWinsTakesOverTheWorklogAFreshDecisionFinds(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->jiraWorklogs[9005] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => ['id' => '9005'] + $this->jiraWorklogs[9001]['worklog']];
        $run = $this->sync();
        self::assertSame(['state' => 'unresolved', 'reason' => 'several'], $this->openCreateState($entryId), self::describe($run));
        unset($this->jiraWorklogs[9005]);

        $result = $this->localWins($entryId);

        self::assertTrue($result->resolved, $result->reason);
        self::assertSame([], $result->closedCreates);
        self::assertSame([9001], array_keys($this->jiraWorklogs));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 F6: a save reads one page of the issue's worklogs at most and leaves a longer list
     * to the sync run, which reads it whole.
     */
    public function testASaveLeavesAnIssueWithMoreThanOnePageOfWorklogsToTheSync(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->extraWorklogTotal = 1500;
        $reads = $this->worklogListReads;

        $this->saveUnchanged($entryId);

        self::assertSame($reads + 1, $this->worklogListReads);
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertSame(WorklogCreateAttemptReason::LEFT_TO_SYNC->value, $this->entityManager->getConnection()->fetchOne('SELECT reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
    }

    /**
     * Jira's total may count worklogs the token cannot see (a visibility restriction; whether it
     * does is not documented). A decision must not read such a shorter list as complete: the
     * create's worklog may be among the hidden ones, and "booked nothing" would book it twice.
     * The row stays open; the run's own read of the issue goes on as before.
     */
    public function testALostCreateStaysOpenWhileTheIssueListsFewerWorklogsThanItsTotal(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->restrictedWorklogIds = [9001];

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(WorklogCreateAttemptReason::LOOKUP_FAILED->value, $this->entityManager->getConnection()->fetchOne('SELECT reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]), self::describe($run));
        self::assertSame(1, $run->getCounters()['lost_push_open'] ?? 0, self::describe($run));
        self::assertSame(WorklogCreateAttemptState::PENDING->value, $this->entityManager->getConnection()->fetchOne('SELECT state FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]), self::describe($run));
        // The open row is the run's only error: its own read of the issue is not one.
        self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
    }

    /**
     * A save does not ask Jira again about an unresolved create while nothing the decision
     * depends on changed; a changed entry is decided again.
     */
    public function testASaveDoesNotRetryAnUnresolvedCreateWhoseInputsDidNotChange(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->copyWorklog(9001, 9002);
        $this->sync();
        $reads = $this->worklogListReads;

        $this->saveUnchanged($entryId);

        self::assertSame($reads, $this->worklogListReads);

        $this->reloadEntry($entryId)->setTicket('TIM-2');
        $this->entityManager->flush();
        $this->saveUnchanged($entryId);

        self::assertSame($reads + 1, $this->worklogListReads);
    }

    /**
     * #1110 review 4, cell "save of an unresolved create whose reason depends on Jira only":
     * the documented recovery (fix the duplicates in Jira, then save) books on that save once
     * the cool-down since the last check is over; within it the save reads nothing.
     */
    public function testASaveAfterTheDuplicateWasRemovedInJiraTakesTheWorklogOverOnceTheCoolDownIsOver(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->copyWorklog(9001, 9002);
        $this->sync();
        self::assertSame(['state' => 'unresolved', 'reason' => 'several'], $this->openCreateState($entryId));
        unset($this->jiraWorklogs[9002]);
        $reads = $this->worklogListReads;

        $this->saveUnchanged($entryId);

        self::assertSame($reads, $this->worklogListReads);
        self::assertTrue($this->hasOpenCreate($entryId));

        $this->entityManager->getConnection()->executeStatement("UPDATE worklog_create_attempts SET last_tried_at = '2000-01-01 00:00:00' WHERE entry_ref = ?", [$entryId]);
        $this->saveUnchanged($entryId);

        self::assertSame($reads + 1, $this->worklogListReads);
        self::assertFalse($this->hasOpenCreate($entryId));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertSame([9001], array_keys($this->jiraWorklogs));
    }

    /**
     * #1110 review 4, same cell: a create left open for want of a token does not depend on Jira;
     * a save does not try it again, however long ago it was tried.
     */
    public function testASaveDoesNotRetryACreateLeftOpenForWantOfAToken(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->entityManager->getConnection()->executeStatement('UPDATE users_ticket_systems SET avoidconnection = 1 WHERE user_id = ?', [$this->developer->getId()]);
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);
        $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);
        self::assertSame(['state' => 'unresolved', 'reason' => 'no_token'], $this->openCreateState($entryId));
        $this->entityManager->getConnection()->executeStatement("UPDATE worklog_create_attempts SET last_tried_at = '2000-01-01 00:00:00' WHERE entry_ref = ?", [$entryId]);

        $reconciler->settle($entryId, $this->reloadEntry($entryId));

        self::assertSame('2000-01-01 00:00:00', $this->entityManager->getConnection()->fetchOne('SELECT last_tried_at FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
    }

    /**
     * #1110 F7: the sync run decides the open creates least recently tried first (never tried
     * before all), so creates that stay unresolved do not starve newer ones.
     */
    public function testOpenCreatesAreDecidedLeastRecentlyTriedFirst(): void
    {
        $entries = [];
        foreach (['10:00', '11:00', '12:00'] as $start) {
            $entries[] = $this->createSyncEntry($this->developer, self::DAY)->setStart($start)->setEnd($start);
        }

        $this->entityManager->flush();
        foreach ($entries as $entry) {
            $this->sentCreate($entry, 'TIM-1');
        }

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE worklog_create_attempts SET last_tried_at = ? WHERE entry_ref = ?', ['2030-05-14 12:00:00', $entries[0]->getId()]);
        $connection->executeStatement('UPDATE worklog_create_attempts SET last_tried_at = ? WHERE entry_ref = ?', ['2030-05-14 08:00:00', $entries[1]->getId()]);

        $order = array_map(static fn (OpenWorklogCreate $attempt): int => $attempt->entryRef, $this->attempts()->oldestTried((int) $this->ticketSystem->getId(), 2));

        self::assertSame([(int) $entries[2]->getId(), (int) $entries[1]->getId()], $order);
    }

    /**
     * #1110 F8: on Jira Cloud no account id is stored for the sender yet (the answer that would
     * have named it was lost). The sender's own token asks Jira who it is before the create is
     * left unattributable, and the worklog is taken over.
     */
    public function testOnJiraCloudTheSendersTokenAsksJiraWhoItIsBeforeTheCreateIsLeftUnattributable(): void
    {
        $this->cloud = true;
        $this->ticketSystem->setDeploymentType(DeploymentType::CLOUD);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        $row = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $row);
        self::assertSame('acc-developer', $row->getRemoteAccountId());
    }

    /**
     * The lost create went to another ticket system than the one the entry books on now: it is
     * decided through that ticket system's API, its worklog deleted there, and the entry is
     * booked here.
     */
    public function testALostCreateOnAnotherTicketSystemIsDecidedThroughThatSystem(): void
    {
        $other = new TicketSystem()->setName('old jira')->setUrl('https://old.example.com')->setType(TicketSystemType::JIRA)->setBookTime(true)
            ->setTicketUrl('https://old.example.com/browse/{ticket}')->setLogin('old')->setPassword('old');
        $this->entityManager->persist($other);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($other)->setAccessToken('token')->setTokenSecret(''));
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->jiraWorklogs[501] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(501, '#' . $entryId . ': Development: work', self::DAY . 'T09:00:00.000+0000', 3600)];
        $this->entityManager->getConnection()->insert('worklog_create_attempts', [
            'entry_ref' => $entryId, 'ticket_system_id' => (int) $other->getId(), 'issue_key' => 'TIM-1',
            'sent_by_user_id' => $this->developer->getId(), 'author_user_id' => $this->developer->getId(), 'state' => 'pending',
        ]);

        $run = $this->sync();

        self::assertContains((int) $other->getId(), $this->apisCreatedFor, self::describe($run));
        self::assertSame(['DELETE issue/TIM-1/worklog/501', 'POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertNotNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review 4, cell "worklog decided on another ticket system": worklog ids are unique
     * per Jira only. A decision on another ticket system marks its worklog as decided there
     * only, and a run forgets the decisions of earlier runs, so the run of this ticket system
     * still imports its own worklog with the same id.
     */
    public function testAWorklogDecidedOnAnotherTicketSystemCountsAsDecidedThereOnlyAndUntilTheNextRun(): void
    {
        $other = new TicketSystem()->setName('old jira')->setUrl('https://old.example.com')->setType(TicketSystemType::JIRA)->setBookTime(true)
            ->setTicketUrl('https://old.example.com/browse/{ticket}')->setLogin('old')->setPassword('old');
        $this->entityManager->persist($other);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($other)->setAccessToken('token')->setTokenSecret(''));
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->jiraWorklogs[501] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(501, '#' . $entryId . ': Development: work', self::DAY . 'T09:00:00.000+0000', 3600)];
        $this->entityManager->getConnection()->insert('worklog_create_attempts', [
            'entry_ref' => $entryId, 'ticket_system_id' => (int) $other->getId(), 'issue_key' => 'TIM-1',
            'sent_by_user_id' => $this->developer->getId(), 'author_user_id' => $this->developer->getId(), 'state' => 'pending',
        ]);
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);
        $reconciler->settle($entryId, null, true, false);
        self::assertSame(['DELETE issue/TIM-1/worklog/501'], $this->writes);

        self::assertTrue($reconciler->decidedWorklog((int) $other->getId(), 501));
        self::assertFalse($reconciler->decidedWorklog((int) $this->ticketSystem->getId(), 501));

        $this->sync();

        self::assertFalse($reconciler->decidedWorklog((int) $other->getId(), 501));
    }

    /**
     * The project mirrors into an internal Jira (#1118): its entries book there, not on the
     * project's own Jira. A lost create on the own Jira is withdrawn there.
     */
    public function testALostCreateOnTheOwnJiraIsWithdrawnWhenTheEntryBooksOnTheInternalJira(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $internal = new TicketSystem()->setName('internal mirror')->setUrl('https://internal.example.com')->setType(TicketSystemType::JIRA)->setBookTime(true)
            ->setTicketUrl('https://internal.example.com/browse/{ticket}')->setLogin('internal')->setPassword('internal');
        $this->entityManager->persist($internal);
        $this->entityManager->flush();
        $project = $this->entityManager->find(Project::class, $this->project->getId());
        self::assertInstanceOf(Project::class, $project);
        $project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $internal->getId());
        $this->entityManager->flush();
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId));

        self::assertSame([], $leftOpen);
        self::assertSame(['POST issue/TIM-1/worklog', 'DELETE issue/10001/worklog/9001'], $this->writes);
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /** The open creates of a ticket system go with it: nothing is left to decide there. */
    public function testTheOpenCreatesOfADeletedTicketSystemGoWithIt(): void
    {
        $other = new TicketSystem()->setName('old jira')->setUrl('https://old.example.com')->setType(TicketSystemType::JIRA)->setBookTime(true)
            ->setTicketUrl('https://old.example.com/browse/{ticket}')->setLogin('old')->setPassword('old');
        $this->entityManager->persist($other);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->entityManager->getConnection()->insert('worklog_create_attempts', [
            'entry_ref' => $entryId, 'ticket_system_id' => (int) $other->getId(), 'issue_key' => 'TIM-1',
            'sent_by_user_id' => $this->developer->getId(), 'author_user_id' => $this->developer->getId(), 'state' => 'pending',
        ]);

        $this->entityManager->remove($other);
        $this->entityManager->flush();

        self::assertFalse($this->hasOpenCreate($entryId));
        self::assertSame([], $this->writes);
    }

    /**
     * On Jira Cloud a worklog names its author by account id only. The sender (a project owner
     * in a sync-all run) has none stored, and their connection is paused: the author's token
     * cannot tell whether the sender wrote the marked worklog, so the create stays open and
     * nothing is written or booked.
     */
    public function testOnJiraCloudAWorklogTheAuthorsTokenCannotAttributeKeepsTheCreateOpen(): void
    {
        $this->cloud = true;
        $this->ticketSystem->setDeploymentType(DeploymentType::CLOUD);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->entityManager->clear();
        $senderRow = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $senderRow);
        $senderRow->setRemoteAccountId(null)->setAvoidConnection(true);
        $this->entityManager->flush();

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertNull($this->reloadEntry($entryId)->getWorklogId());
        self::assertSame(WorklogCreateAttemptReason::UNATTRIBUTABLE->value, $this->entityManager->getConnection()->fetchOne('SELECT reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]));
    }

    /**
     * #1110: a user's own sync run decides and reports only the open creates of that user's
     * entries. Another user's run neither tries the developer's lost create nor lists it.
     */
    public function testAnotherUsersRunNeitherDecidesNorReportsTheDevelopersLostCreate(): void
    {
        $entryId = $this->deletedEntryWithAnUndeletableLostCreate();
        $this->connectAgain($this->admin);
        $triedAt = $this->lastTriedAt($entryId);

        $run = $this->syncOwnRunOfTheProjectOwner();

        self::assertSame($triedAt, $this->lastTriedAt($entryId), self::describe($run));
        self::assertStringNotContainsString('entry ' . $entryId, self::describe($run));
        self::assertArrayNotHasKey('lost_push_unresolved', $run->getCounters(), self::describe($run));

        $own = $this->sync();

        self::assertSame(1, $own->getCounters()['lost_push_unresolved'] ?? 0, self::describe($own));
        self::assertStringContainsString('entry ' . $entryId, self::describe($own));
    }

    /**
     * #1110: the cron decides each open create of a ticket system once, not once per user
     * run, and lists one left open only in the run of the user whose entry it is.
     */
    public function testACronRunDecidesEachLostCreateOnceAndReportsItOnlyInItsAuthorsRun(): void
    {
        $entryId = $this->deletedEntryWithAnUndeletableLostCreate();
        $this->connectAgain($this->admin);
        foreach ([$this->developer, $this->admin] as $user) {
            $connection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $user->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
            self::assertInstanceOf(UserTicketsystem::class, $connection);
            $connection->setSyncEnabled(true);
        }

        $this->entityManager->flush();
        [, $ticketSystem] = $this->freshRunArguments();
        $this->deleteAttempts = 0;
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $runs = $service->syncTicketSystem($ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertSame(1, $this->deleteAttempts);
        $reporting = [];
        foreach ($runs as $run) {
            if (str_contains(self::describe($run), 'entry ' . $entryId . ' may have reached Jira')) {
                $reporting[] = $run->getScope()['target'] ?? null;
                self::assertSame(1, $run->getCounters()['errors'] ?? 0, self::describe($run));
            }
        }

        self::assertCount(2, $runs);
        self::assertSame([$this->developer->getUsername()], $reporting);
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review: a worklog carrying the entry's marker that no open create holds (booked
     * before the outbox existed, say) is not the push's to forget. Jira then holds it besides
     * the worklog the push booked, and the run must not hide it: it goes on to the import.
     */
    public function testAMarkedWorklogNoCreateHoldsStaysVisibleToTheRun(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        // As before the outbox: Jira holds the worklog, no row records its create.
        $this->entityManager->getConnection()->executeStatement('DELETE FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]);

        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'POST issue/TIM-1/worklog'], $this->writes, self::describe($run));
        self::assertSame(9002, $this->reloadEntry($entryId)->getWorklogId());
        // Without a default import activity it is reported as a worklog with no matching entry.
        self::assertSame(1, $run->getCounters()['remote_only'] ?? 0, self::describe($run));
        self::assertSame(1, $this->developerEntryCount());
    }

    /**
     * #1110 review: Jira refuses the token of the project owner who sent the lost create. The
     * developer saving the entry is not the one to reconnect: the developer's own token decides
     * the create, and the worklog is taken over.
     */
    public function testARefusedSendersTokenLeavesTheDecisionToTheAuthorsToken(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->refusedTokenOwner = (string) $this->admin->getUsername();

        $this->saveUnchanged($entryId, 'changed after the lost answer');

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * Jira refuses the sender's token and the author has no usable connection: the create stays
     * open for want of a token, and the refusal does not reach whoever decided it.
     */
    public function testARefusedSendersTokenWithoutAnAuthorsTokenKeepsTheCreateOpen(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync(asProjectOwner: true);
        $this->leaseRunsOut();
        $this->refusedTokenOwner = (string) $this->admin->getUsername();
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertCount(1, $leftOpen);
        self::assertSame(WorklogCreateAttemptReason::NO_TOKEN, $leftOpen[0][1]);
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * Jira refuses the token of the developer who sent their own lost create: the developer is
     * the one to reconnect, and the refusal reaches them.
     */
    public function testARefusedTokenOfTheAuthorWhoSentTheCreateReachesTheCaller(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->refusedTokenOwner = (string) $this->developer->getUsername();
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);
        $this->requestLog = [];

        try {
            $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);
            self::fail('Expected the refusal to reach the caller');
        } catch (JiraApiUnauthorizedException) {
            // Expected: the caller asks for a reconnect; what follows counts the requests.
        }

        // Asked once: the same token is not tried again as the author's.
        self::assertCount(1, $this->requestLog);
    }

    /**
     * #1110 review: the entry names another issue, and Jira fails to tell that issue's id
     * (403, a 5xx). The create stays open as a failed lookup; nothing escapes to fail the run.
     *
     * @param int<400, 599> $status
     */
    #[DataProvider('failedIssueLookupProvider')]
    public function testAFailedLookupOfTheEntrysNewIssueKeepsTheCreateOpen(int $status): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setTicket('TIM-2');
        $this->entityManager->flush();
        $this->brokenIssues['TIM-2'] = $status;
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertCount(1, $leftOpen);
        self::assertSame(WorklogCreateAttemptReason::LOOKUP_FAILED, $leftOpen[0][1]);
        self::assertSame(['POST issue/TIM-1/worklog'], $this->writes);
        self::assertTrue($this->hasOpenCreate($entryId));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function failedIssueLookupProvider(): iterable
    {
        yield 'forbidden' => [403];
        yield 'bad gateway' => [502];
    }

    /**
     * #1110 review: the entry still has the sync state of a worklog it was linked to before
     * (its base stamped by that worklog). Taking over the lost create's worklog outside a push
     * (here a save's pass before the push) must give the state the new worklog's base, else the
     * push that follows parks the entry as a conflict nobody caused.
     */
    public function testATakeOverRebasesTheEntrysSyncState(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $linked = $this->reloadEntry($entryId);
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        $this->entityManager->persist(new WorklogSyncState()->setEntry($linked)->setTicketSystem($ticketSystem)->setStatus(WorklogSyncStatus::IN_SYNC)->setBasePayload(['issue_key' => 'TIM-1', 'started_ts' => 1_900_000_000, 'duration_minutes' => 60, 'comment' => 'the worklog linked before'])->setBaseUpdatedAt('2020-01-01T00:00:00.000+0000')->setLastSyncedAt(new DateTimeImmutable('2020-01-01')));
        $this->entityManager->flush();

        $this->saveUnchanged($entryId, 'changed after the lost answer');
        $this->reloadEntry($entryId)->setDescription('changed again');
        $this->entityManager->flush();
        $run = $this->sync();

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001', 'PUT issue/TIM-1/worklog/9001'], $this->writes, self::describe($run));
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
        $state = $this->entityManager->getConnection()->fetchAssociative('SELECT status, base_updated_at FROM worklog_sync_state WHERE entry_id = ?', [$entryId]);
        // The stamp of the second update, the push's.
        self::assertSame(['status' => WorklogSyncStatus::IN_SYNC->value, 'base_updated_at' => '2030-05-14T19:02:00.000+0000'], $state);
        $comment = $this->jiraWorklogs[9001]['worklog']['comment'] ?? null;
        self::assertIsString($comment);
        self::assertStringEndsWith('changed again', $comment);
    }

    /**
     * #1110 review 2, cell "PUT ok, link stored": a decision outside any run that flushes (the
     * cron's pass with no user run after it, an OAuth callback without entries) takes the lost
     * create's worklog over. The entry's sync state gets the worklog's base in the database, in
     * the transaction that stores the link, not only in memory.
     */
    public function testATakeOverWritesTheSyncStatesBaseWithTheLinkWithoutAFlush(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $linked = $this->reloadEntry($entryId);
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        $this->entityManager->persist(new WorklogSyncState()->setEntry($linked)->setTicketSystem($ticketSystem)->setStatus(WorklogSyncStatus::CONFLICT)->setBasePayload(['issue_key' => 'TIM-1', 'started_ts' => 1_900_000_000, 'duration_minutes' => 60, 'comment' => 'the worklog linked before'])->setBaseUpdatedAt('2020-01-01T00:00:00.000+0000')->setConflictRemotePayload(['comment' => 'x'])->setLastSyncedAt(new DateTimeImmutable('2020-01-01')));
        $this->entityManager->flush();
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        self::assertSame([], $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false));

        self::assertSame(['POST issue/TIM-1/worklog', 'PUT issue/TIM-1/worklog/9001'], $this->writes);
        $state = $this->entityManager->getConnection()->fetchAssociative('SELECT status, base_updated_at, conflict_remote_payload FROM worklog_sync_state WHERE entry_id = ?', [$entryId]);
        self::assertSame(['status' => WorklogSyncStatus::IN_SYNC->value, 'base_updated_at' => '2030-05-14T19:01:00.000+0000', 'conflict_remote_payload' => null], $state);
        $managed = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]);
        self::assertInstanceOf(WorklogSyncState::class, $managed);
        self::assertSame('2030-05-14T19:01:00.000+0000', $managed->getBaseUpdatedAt());
    }

    /**
     * The same takeover, but Jira's answer to the update names no "updated" stamp: no base can be
     * given, so the entry's sync state goes, in the database too, and the managed copy is
     * detached; the next push gives the entry a new base.
     */
    public function testATakeOverWhoseAnswerHasNoStampRemovesTheSyncStateWithoutAFlush(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $linked = $this->reloadEntry($entryId);
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        $this->entityManager->persist(new WorklogSyncState()->setEntry($linked)->setTicketSystem($ticketSystem)->setStatus(WorklogSyncStatus::IN_SYNC)->setBasePayload(['issue_key' => 'TIM-1'])->setBaseUpdatedAt('2020-01-01T00:00:00.000+0000')->setLastSyncedAt(new DateTimeImmutable('2020-01-01')));
        $this->entityManager->flush();
        $this->onWorklogPut = function (): void {
            $stored = $this->jiraWorklogs[9001];
            unset($stored['worklog']['updated']);
            $this->jiraWorklogs[9001] = $stored;
        };
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        self::assertSame([], $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false));

        self::assertFalse($this->entityManager->getConnection()->fetchOne('SELECT id FROM worklog_sync_state WHERE entry_id = ?', [$entryId]));
        $this->entityManager->flush();
        self::assertNull($this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]));
    }

    /**
     * #1110 review: the project mirrors into an internal Jira, and its entry is already linked
     * to the worklog its create on the internal Jira booked (the create's answer arrived, the
     * row is not resolved yet). The pass over the create must see that link and keep the
     * worklog, not take it for a free one and delete it.
     */
    public function testAMirroredEntryLinkedToItsCreatesWorklogKeepsIt(): void
    {
        $internal = new TicketSystem()->setName('internal mirror')->setUrl('https://internal.example.com')->setType(TicketSystemType::JIRA)->setBookTime(true)
            ->setTicketUrl('https://internal.example.com/browse/{ticket}')->setLogin('internal')->setPassword('internal');
        $this->entityManager->persist($internal);
        $this->entityManager->persist(new UserTicketsystem()->setUser($this->developer)->setTicketSystem($internal)->setAccessToken('token')->setTokenSecret(''));
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $project = $this->entityManager->find(Project::class, $this->project->getId());
        self::assertInstanceOf(Project::class, $project);
        $project->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem((string) $internal->getId());
        $entryId = (int) $entry->getId();
        $this->entityManager->getConnection()->insert('worklog_create_attempts', [
            'entry_ref' => $entryId, 'ticket_system_id' => (int) $internal->getId(), 'issue_key' => 'TIM-1',
            'sent_by_user_id' => $this->developer->getId(), 'author_user_id' => $this->developer->getId(), 'state' => 'pending',
        ]);
        $entry->setWorklogId(9001)->setSyncedToTicketsystem(true);
        $this->entityManager->flush();
        $this->jiraWorklogs[9001] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(9001, '#' . $entryId . ': Development: work', self::DAY . 'T09:00:00.000+0000', 3600)];
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $leftOpen = $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        self::assertSame([], $leftOpen);
        self::assertSame([], $this->writes);
        self::assertArrayHasKey(9001, $this->jiraWorklogs);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
    }

    /**
     * #1110 review: only the worklog create and the requests deciding a lost create carry the
     * bound a lease relies on; the sync's own reads (searches, worklog pages) keep Guzzle's
     * default of no time limit, as before the outbox.
     */
    public function testOnlyTheCreateAndTheDecisionOfALostCreateAreTimeBounded(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->reloadEntry($entryId)->setDescription('changed after the lost answer');
        $this->entityManager->flush();
        $this->saveUnchanged($entryId);
        $this->sync();

        $bounded = [];
        $unbounded = [];
        foreach ($this->requestLog as [$request, $isBounded]) {
            if ($isBounded) {
                $bounded[$request] = true;
            } else {
                $unbounded[$request] = true;
            }
        }

        self::assertArrayHasKey('POST issue/TIM-1/worklog', $bounded);
        self::assertArrayNotHasKey('POST issue/TIM-1/worklog', $unbounded);
        self::assertArrayHasKey('PUT issue/TIM-1/worklog/9001', $bounded);
        self::assertArrayHasKey('GET issue/10001/worklog?maxResults=1000&startAt=0', $bounded);
        self::assertArrayHasKey('GET issue/TIM-1/worklog?maxResults=1000&startAt=0', $unbounded);
        self::assertArrayHasKey('POST search/', $unbounded);
    }

    /**
     * The cron decides the open creates of authors none of its runs is for (their sync is off,
     * and no project owner syncs all): the developer's deleted entry's lost create is withdrawn
     * although only the project owner's run takes place.
     */
    public function testACronRunDecidesTheLostCreateOfAnAuthorWithoutARun(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->pauseConnectionOf($this->developer);
        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());
        self::assertTrue($this->hasOpenCreate($entryId));
        $this->connectAgain($this->admin);
        $connection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->admin->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $connection);
        $connection->setSyncEnabled(true);
        $developersConnection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $developersConnection);
        $developersConnection->setAvoidConnection(false)->setSyncEnabled(false);
        $this->entityManager->flush();
        [, $ticketSystem] = $this->freshRunArguments();
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $runs = $service->syncTicketSystem($ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertCount(1, $runs);
        self::assertFalse($this->hasOpenCreate($entryId), self::describe($runs[0]));
        self::assertSame([], $this->jiraWorklogs);
        self::assertStringNotContainsString('entry ' . $entryId, self::describe($runs[0]));
    }

    /**
     * #1110 review 2, cell "exception in the cron's pass": deciding one open create fails with
     * something other than a Jira error (here a lock wait timeout of the database). The cron's
     * pass goes on with the next create, and the user runs follow.
     */
    public function testAFailureDecidingOneLostCreateLeavesTheCronsOtherDecisionsAndRunsToRun(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        // The developer's connection is paused, so the delete cannot withdraw the worklog itself.
        $this->pauseConnectionOf($this->developer);
        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());
        self::assertTrue($this->hasOpenCreate($entryId));
        $this->entityManager->getConnection()->executeStatement("UPDATE worklog_create_attempts SET last_tried_at = '2030-01-02 00:00:00' WHERE entry_ref = ?", [$entryId]);
        // The open create of an entry deleted long ago, never tried: decided first.
        $failingId = 999_999;
        $this->entityManager->getConnection()->insert('worklog_create_attempts', ['entry_ref' => $failingId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => (int) $this->developer->getId(), 'author_user_id' => (int) $this->developer->getId(), 'state' => 'pending']);
        // Only the first read fails: the hook clears itself before it throws.
        $this->onWorklogListRead = function (): never {
            $this->onWorklogListRead = null;

            throw new RuntimeException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction');
        };
        $developersConnection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $developersConnection);
        $developersConnection->setAvoidConnection(false)->setSyncEnabled(true);
        $this->entityManager->flush();
        [, $ticketSystem] = $this->freshRunArguments();
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $runs = $service->syncTicketSystem($ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertNotSame([], $runs);
        self::assertTrue($this->hasOpenCreate($failingId));
        self::assertFalse($this->hasOpenCreate($entryId), self::describe($runs[0]));
    }

    /**
     * #1110 review 2, the same cell outside the per-create catch: reading the open creates
     * fails (the database). The cron logs it and its user runs go on.
     */
    public function testAFailureReadingTheOpenCreatesLeavesTheCronsUserRunsToRun(): void
    {
        $this->connect($this->developer);
        $this->entityManager->flush();
        $connection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $connection);
        $connection->setSyncEnabled(true);
        $this->entityManager->flush();
        $reconciler = self::createStub(WorklogCreateReconciler::class);
        $reconciler->method('settleOldest')->willThrowException(new RuntimeException('SQLSTATE[HY000]: General error: 1213 Deadlock found when trying to get lock'));
        self::getContainer()->set(WorklogCreateReconciler::class, $reconciler);
        [, $ticketSystem] = $this->freshRunArguments();
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $runs = $service->syncTicketSystem($ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertCount(1, $runs);
        self::assertNotSame(SyncRunStatus::FAILED, $runs[0]->getStatus(), self::describe($runs[0]));
    }

    /**
     * #1110 review 2, cell "the release after an exception fails too": deciding the create
     * fails, and so does releasing it afterwards (the database is gone). The caller learns of the
     * first failure, the one that says what went wrong; the claim's lease runs out by itself.
     */
    public function testAFailingReleaseAfterAFailedDecisionReportsTheFirstFailure(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $allowed = self::getContainer()->getParameter('app.worklog_create_attempts.allowed_outer_transactions');
        self::assertIsNumeric($allowed);
        self::getContainer()->set(WorklogCreateAttempts::class, new class($entityManager, $clock, (int) $allowed) extends WorklogCreateAttempts {
            public function release(int $id, string $token, WorklogCreateAttemptState $state, ?WorklogCreateAttemptReason $reason, ?string $decidedFor): bool
            {
                throw new RuntimeException('the database is gone');
            }
        });
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->entityManager->getConnection()->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => (int) $this->developer->getId(), 'author_user_id' => (int) $this->developer->getId(), 'state' => 'pending']);
        $this->onWorklogListRead = static function (): never {
            throw new RuntimeException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction');
        };
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        try {
            $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);
            self::fail('The failed decision was not reported.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('1205 Lock wait timeout exceeded', $runtimeException->getMessage());
        }
    }

    /**
     * CodeRabbit on #1130: a decision read the create's row before it claimed it; meanwhile the
     * creator recorded Jira's answer (worklog 9001), and an edit in Jira removed the marker from
     * the worklog's comment. The decision goes by the row as it holds it after the claim: the
     * answered worklog is the create's, and the next push does not book the entry again.
     */
    public function testADecisionUsesTheRowAsItHoldsItAfterTheClaim(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $allowed = self::getContainer()->getParameter('app.worklog_create_attempts.allowed_outer_transactions');
        self::assertIsNumeric($allowed);
        $answered = new ArrayObject();
        self::getContainer()->set(WorklogCreateAttempts::class, new class($entityManager, $clock, (int) $allowed, $answered) extends WorklogCreateAttempts {
            /** @param ArrayObject<int, int> $answered the worklog the creator records as answered before the next claim */
            public function __construct(private readonly EntityManagerInterface $writer, ClockInterface $clock, int $allowedOuterTransactions, private readonly ArrayObject $answered)
            {
                parent::__construct($writer, $clock, $allowedOuterTransactions);
            }

            public function claim(int $id): ?string
            {
                if ($this->answered->offsetExists(0)) {
                    $this->writer->getConnection()->executeStatement('UPDATE worklog_create_attempts SET answered_worklog_id = ? WHERE id = ?', [$this->answered->offsetGet(0), $id]);
                    $this->answered->offsetUnset(0);
                }

                return parent::claim($id);
            }
        });
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->entityManager->getConnection()->insert('worklog_create_attempts', ['entry_ref' => $entryId, 'ticket_system_id' => (int) $this->ticketSystem->getId(), 'issue_key' => 'TIM-1', 'sent_by_user_id' => (int) $this->developer->getId(), 'author_user_id' => (int) $this->developer->getId(), 'state' => 'pending']);
        $this->jiraWorklogs[9001] = ['issueKey' => 'TIM-1', 'author' => 'developer', 'worklog' => $this->worklogJson(9001, 'Development: work', self::DAY . 'T09:00:00.000+0000', 3600)];
        $answered[] = 9001;
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);

        $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);
        $this->entityManager->clear();
        $run = $this->sync();

        self::assertCount(0, $answered, 'the creator recorded the answer before the claim');
        self::assertNotContains('POST issue/TIM-1/worklog', $this->writes, self::describe($run));
        self::assertSame([9001], array_keys($this->jiraWorklogs));
    }

    /**
     * #1110 review 3: the cron's pass could not read the issue (a 503) and left the create open;
     * the developer's run that follows pushes the entry, which takes the worklog over. The run
     * reports no error for the create its own push resolved.
     */
    public function testACronRunDoesNotReportACreateItsOwnPushResolved(): void
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $developersConnection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $developersConnection);
        $developersConnection->setSyncEnabled(true);
        $this->entityManager->flush();
        // Only the cron's read fails: the hook clears itself before it throws.
        $this->onWorklogListRead = function (): never {
            $this->onWorklogListRead = null;

            throw new ServerException('Service Unavailable', new Request('GET', 'issue/TIM-1/worklog'), new Response(503));
        };
        [, $ticketSystem] = $this->freshRunArguments();
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $runs = $service->syncTicketSystem($ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertCount(1, $runs);
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        self::assertFalse($this->hasOpenCreate($entryId));
        self::assertSame(SyncRunStatus::COMPLETED, $runs[0]->getStatus(), self::describe($runs[0]));
    }

    /**
     * A deleted entry whose lost create's worklog Jira will not let be deleted: its create
     * stays open.
     */
    private function deletedEntryWithAnUndeletableLostCreate(): int
    {
        $this->ticketSystem->setType(TicketSystemType::JIRA);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->refuseDeletes = true;
        self::assertSame(200, $this->deleteThroughTheAction($entryId)->getStatusCode());
        self::assertTrue($this->hasOpenCreate($entryId));

        return $entryId;
    }

    /** Connects the user to the ticket system after the entity manager was cleared. */
    private function connectAgain(User $user): void
    {
        $fresh = $this->entityManager->find(User::class, $user->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $fresh);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        $this->entityManager->persist(new UserTicketsystem()->setUser($fresh)->setTicketSystem($ticketSystem)->setAccessToken('token')->setTokenSecret(''));
        $this->entityManager->flush();
    }

    private function lastTriedAt(int $entryId): mixed
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT last_tried_at FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]);
    }

    /**
     * An entry whose create lost its answer, and whose sender was deleted since: the sync leaves
     * the create unresolved, as no worklog can be told to be the sender's.
     */
    private function entryWithAnUnattributableCreate(): int
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $this->entityManager->getConnection()->executeStatement('UPDATE worklog_create_attempts SET sent_by_user_id = NULL WHERE entry_ref = ?', [$entryId]);
        $run = $this->sync();
        self::assertSame(['state' => 'unresolved', 'reason' => 'unattributable'], $this->openCreateState($entryId), self::describe($run));

        return $entryId;
    }

    /** Resolves the entry's parked sync state with "local wins", as the conflict list does. */
    private function localWins(int $entryId): ResolutionResult
    {
        [$developer, $state] = $this->parkedState($entryId);
        $service = self::getContainer()->get(ConflictResolutionService::class);
        self::assertInstanceOf(ConflictResolutionService::class, $service);
        $result = $service->resolve($state, 'local', $developer);
        $this->entityManager->flush();

        return $result;
    }

    /**
     * The entry's sync state, parked as orphaned, as the conflict list shows it.
     *
     * @return array{User, WorklogSyncState} the entry's user and the state
     */
    private function parkedState(int $entryId): array
    {
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $entry = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $entry);
        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entryId]);
        if (!$state instanceof WorklogSyncState) {
            $state = new WorklogSyncState()->setEntry($entry)->setTicketSystem($ticketSystem)->setLastSyncedAt(new DateTimeImmutable(self::DAY));
            $this->entityManager->persist($state);
        }

        $state->setStatus(WorklogSyncStatus::ORPHANED);
        $this->entityManager->flush();

        return [$developer, $state];
    }

    /** Resolves the entry's parked sync state through the conflict dialog's request. */
    private function resolveThroughTheAction(int $entryId, string $winner): HttpResponse
    {
        [$developer, $state] = $this->parkedState($entryId);
        $action = self::getContainer()->get(ResolveWorklogSyncConflictAction::class);
        self::assertInstanceOf(ResolveWorklogSyncConflictAction::class, $action);

        return $action((int) $state->getId(), new ResolveConflictDto($winner), $developer);
    }

    /** Pushes the entry as resolving a sync conflict by force does. */
    private function forcePush(int $entryId): void
    {
        $service = self::getContainer()->get(WorklogWriteService::class);
        self::assertInstanceOf(WorklogWriteService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $entry = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $entry);
        $service->forcePush($this->jiraClient($developer, $ticketSystem), $entry, $ticketSystem);
        $this->entityManager->flush();
    }

    private function attempts(): WorklogCreateAttempts
    {
        $attempts = self::getContainer()->get(WorklogCreateAttempts::class);
        self::assertInstanceOf(WorklogCreateAttempts::class, $attempts);

        return $attempts;
    }

    /** Saves the entry as the grid does, with a new description if given: the save request's events run. */
    private function saveUnchanged(int $entryId, ?string $description = null): void
    {
        $entry = $this->reloadEntry($entryId);
        $previous = clone $entry;
        if (null !== $description) {
            $entry->setDescription($description);
            $this->entityManager->flush();
        }

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch(new EntryEvent($entry, ['previous' => $previous]), EntryEvent::UPDATED);
        $this->entityManager->flush();
    }

    /**
     * The real client, its HTTP replaced by the fake Jira.
     */
    private function jiraClient(User $user, TicketSystem $ticketSystem): JiraOAuthApiService
    {
        $managerRegistry = self::getContainer()->get('doctrine');
        $router = self::getContainer()->get('router');
        $tokenEncryptionService = self::getContainer()->get(TokenEncryptionService::class);
        self::assertInstanceOf(ManagerRegistry::class, $managerRegistry);
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertInstanceOf(TokenEncryptionService::class, $tokenEncryptionService);

        $this->apisCreatedFor[] = (int) $ticketSystem->getId();
        $client = self::createStub(Client::class);
        $tokenOwner = (string) $user->getUsername();
        $client->method('request')->willReturnCallback(fn (string $method, string $url, array $options = []): ResponseInterface => $this->answer($tokenOwner, $method, $url, $options));

        $worklogCreateAttempts = self::getContainer()->get(WorklogCreateAttempts::class);
        self::assertInstanceOf(WorklogCreateAttempts::class, $worklogCreateAttempts);

        $api = new class($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $client) extends JiraOAuthApiService {
            public function __construct(
                User $user,
                TicketSystem $ticketSystem,
                ManagerRegistry $managerRegistry,
                RouterInterface $router,
                TokenEncryptionService $tokenEncryptionService,
                private readonly Client $fakeJira,
            ) {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            protected function getClient(string $tokenMode = 'user', ?string $oAuthToken = null): Client
            {
                return $this->fakeJira;
            }
        };
        $api->setWorklogCreateAttempts($worklogCreateAttempts);

        return $api;
    }

    /**
     * The fake Jira's answer to a POST that creates a worklog or lists worklogs by id; null for
     * any other POST.
     *
     * @param array<mixed> $body
     */
    private function post(string $tokenOwner, string $method, string $url, array $body): ?ResponseInterface
    {
        if ('worklog/list' === $url) {
            return $this->worklogsById($tokenOwner, $body);
        }

        if (1 === preg_match('~^issue/([A-Z]+-\d+)/worklog$~', $url, $match)) {
            return $this->createWorklog($tokenOwner, $method, $url, $match[1], $body);
        }

        return null;
    }

    /**
     * The fake Jira: the few REST v2 resources a sync run touches, answering $tokenOwner.
     *
     * @param array<mixed> $options
     */
    private function answer(string $tokenOwner, string $method, string $url, array $options): ResponseInterface
    {
        $body = isset($options['body']) && is_string($options['body']) ? json_decode($options['body'], true, 8, JSON_THROW_ON_ERROR) : [];
        self::assertIsArray($body);
        $this->requestLog[] = [$method . ' ' . $url, isset($options['timeout'], $options['connect_timeout'])];

        if ($tokenOwner === $this->refusedTokenOwner) {
            throw new ClientException('Unauthorized', new Request($method, $url), new Response(401));
        }

        if ('GET' === $method && 'myself' === $url) {
            return $this->myself($tokenOwner, $method, $url);
        }

        if ('POST' === $method && 'search/' === $url) {
            return self::json(['issues' => array_map(static fn (string $key): array => ['key' => $key], $this->issueKeys()), 'total' => count($this->issueKeys())]);
        }

        if ('GET' === $method && 1 === preg_match('~^issue/([A-Z]+-\d+|\d+)$~', $url, $match)) {
            return $this->issue($method, $url, $match[1]);
        }

        if ('GET' === $method && 1 === preg_match('~^issue/([A-Z]+-\d+|\d+)/worklog\?~', $url, $match)) {
            return $this->worklogList($tokenOwner, $method, $url, $match[1]);
        }

        if (1 === preg_match('~^issue/([A-Z]+-\d+|\d+)/worklog/(\d+)$~', $url, $match)) {
            return $this->worklogItem($tokenOwner, $method, $url, $this->currentIssueKey($match[1]), (int) $match[2], $body);
        }

        $posted = 'POST' === $method ? $this->post($tokenOwner, $method, $url, $body) : null;
        if ($posted instanceof ResponseInterface) {
            return $posted;
        }

        self::fail(sprintf('The fake Jira has no answer for %s %s', $method, $url));
    }

    private function myself(string $tokenOwner, string $method, string $url): ResponseInterface
    {
        if (0 === $this->brokenMyself) {
            throw new ConnectException('cURL error 7: Failed to connect', new Request($method, $url));
        }

        if (200 === $this->brokenMyself) {
            return new Response(200, ['Content-Type' => 'application/json'], '<html>Service Unavailable</html>');
        }

        if (null !== $this->brokenMyself) {
            throw new ServerException('Service Unavailable', new Request($method, $url), new Response($this->brokenMyself));
        }

        return self::json($this->cloud ? ['accountId' => 'acc-' . $tokenOwner] : ['accountId' => 'acc-' . $tokenOwner, 'name' => $tokenOwner]);
    }

    private function issue(string $method, string $url, string $issueIdOrKey): ResponseInterface
    {
        if ($this->onIssueRead instanceof Closure) {
            $hook = $this->onIssueRead;
            $this->onIssueRead = null;
            $hook();
        }

        $status = $this->brokenIssues[$issueIdOrKey] ?? null;
        if (null !== $status) {
            throw $status >= 500 ? new ServerException('Bad Gateway', new Request($method, $url), new Response($status)) : new ClientException('Forbidden', new Request($method, $url), new Response($status));
        }

        $issueKey = $this->currentIssueKey($issueIdOrKey);

        return self::json(['id' => $this->issueIdOf($issueKey), 'key' => $issueKey]);
    }

    /**
     * The worklogs of the requested ids, without those Jira holds no longer or the token owner
     * may not see.
     *
     * @param array<mixed> $body
     */
    private function worklogsById(string $tokenOwner, array $body): ResponseInterface
    {
        $listed = [];
        foreach (is_array($body['ids'] ?? null) ? $body['ids'] : [] as $worklogId) {
            $stored = is_int($worklogId) ? $this->jiraWorklogs[$worklogId] ?? null : null;
            if (null !== $stored && !in_array($stored['issueKey'], $this->hiddenIssues[$tokenOwner] ?? [], true)) {
                $listed[] = $stored['worklog'];
            }
        }

        return self::json($listed);
    }

    private function worklogList(string $tokenOwner, string $method, string $url, string $issueIdOrKey): ResponseInterface
    {
        ++$this->worklogListReads;
        if ($this->onWorklogListRead instanceof Closure) {
            ($this->onWorklogListRead)();
            $this->onWorklogListRead = null;
        }

        $issueKey = $this->currentIssueKey($issueIdOrKey);
        if (in_array($issueKey, $this->hiddenIssues[$tokenOwner] ?? [], true)) {
            throw new ClientException('Issue Does Not Exist', new Request($method, $url), new Response(404));
        }

        $broken = $this->brokenWorklogLists[$issueKey] ?? null;
        if (200 === $broken) {
            return self::json(['startAt' => 0, 'maxResults' => 1000, 'total' => 0]);
        }

        if (null !== $broken) {
            throw new ServerException('Service Unavailable', new Request($method, $url), new Response($broken));
        }

        return $this->worklogListPage($issueKey, $url);
    }

    /**
     * @param array<mixed> $body
     */
    private function createWorklog(string $tokenOwner, string $method, string $url, string $issueKey, array $body): ResponseInterface
    {
        $this->writes[] = $method . ' ' . $url;
        $worklogId = $this->nextWorklogId++;
        if ($this->loseNextCreateAnswer && $this->landLater) {
            $this->loseNextCreateAnswer = false;
            $this->landing = [$tokenOwner, $this->currentIssueKey($issueKey), $worklogId, $body];

            // Still on its way to Jira; the answer never arrives.
            throw new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request($method, $url));
        }

        $this->store($tokenOwner, $this->currentIssueKey($issueKey), $worklogId, $body);
        if ($this->loseNextCreateAnswer) {
            $this->loseNextCreateAnswer = false;

            // Booked in Jira; the answer never arrives.
            throw new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request($method, $url));
        }

        return self::json($this->jiraWorklogs[$worklogId]['worklog'], 201);
    }

    /**
     * @param array<mixed> $body
     */
    private function worklogItem(string $tokenOwner, string $method, string $url, string $issueKey, int $worklogId, array $body): ResponseInterface
    {
        if (($this->jiraWorklogs[$worklogId]['issueKey'] ?? null) !== $issueKey) {
            throw new ClientException('Not found', new Request($method, $url), new Response(404));
        }

        if ('DELETE' === $method) {
            return $this->deleteWorklog($tokenOwner, $method, $url, $worklogId);
        }

        if ('PUT' === $method) {
            $this->updateWorklog($method, $url, $issueKey, $worklogId, $body);
            if ($this->emptyPutAnswer) {
                $this->emptyPutAnswer = false;

                return new Response(200, ['Content-Type' => 'application/json'], '{}');
            }
        }

        return self::json($this->jiraWorklogs[$worklogId]['worklog']);
    }

    private function deleteWorklog(string $tokenOwner, string $method, string $url, int $worklogId): ResponseInterface
    {
        ++$this->deleteAttempts;
        if ($this->loseDeleteAnswer) {
            $this->loseDeleteAnswer = false;
            $this->writes[] = $method . ' ' . $url;

            throw new ConnectException('cURL error 28: Operation timed out after 60001 milliseconds', new Request($method, $url));
        }

        if ($this->refuseDeletes || ($this->onlyAuthorsDelete && $tokenOwner !== $this->jiraWorklogs[$worklogId]['author'])) {
            throw new ClientException('Forbidden', new Request($method, $url), new Response(403, [], '{"errorMessages":["You do not have the permission to delete this worklog."],"errors":{}}'));
        }

        $this->writes[] = $method . ' ' . $url;
        unset($this->jiraWorklogs[$worklogId]);
        if ($this->onWorklogDelete instanceof Closure) {
            $hook = $this->onWorklogDelete;
            $this->onWorklogDelete = null;
            $hook();
        }

        return new Response(204);
    }

    /**
     * @param array<mixed> $body
     */
    private function updateWorklog(string $method, string $url, string $issueKey, int $worklogId, array $body): void
    {
        $this->writes[] = $method . ' ' . $url;
        if (null !== $this->putStatus) {
            $status = $this->putStatus;
            $this->putStatus = null;

            throw $status >= 500 ? new ServerException('Service Unavailable', new Request($method, $url), new Response($status)) : new ClientException('Failed', new Request($method, $url), new Response($status, [], '{"errorMessages":["failed"],"errors":{}}'));
        }

        if ($this->refuseUpdates) {
            throw new ClientException('Forbidden', new Request($method, $url), new Response(403, [], '{"errorMessages":["You do not have the permission to edit this worklog."],"errors":{}}'));
        }

        $created = $this->jiraWorklogs[$worklogId]['worklog']['created'];
        $this->store($this->jiraWorklogs[$worklogId]['author'], $issueKey, $worklogId, $body);
        // As Jira does: an update keeps the creation stamp and stamps "updated" anew.
        $updated = $this->jiraWorklogs[$worklogId];
        $updated['worklog']['created'] = $created;
        $updated['worklog']['updated'] = sprintf('2030-05-14T19:%02d:00.000+0000', ++$this->appliedPuts);
        $this->jiraWorklogs[$worklogId] = $updated;
        if ($this->onWorklogPut instanceof Closure) {
            $hook = $this->onWorklogPut;
            $this->onWorklogPut = null;
            $hook();
        }

        if ($this->losePutAnswer) {
            $this->losePutAnswer = false;

            throw new ConnectException('cURL error 28: Operation timed out after 60001 milliseconds', new Request($method, $url));
        }
    }

    /**
     * @param array<mixed> $body the comment, started and timeSpentSeconds TimeTracker sent
     */
    private function store(string $author, string $issueKey, int $worklogId, array $body): void
    {
        self::assertIsString($body['comment'] ?? null);
        self::assertIsString($body['started'] ?? null);
        self::assertIsInt($body['timeSpentSeconds'] ?? null);
        $this->jiraWorklogs[$worklogId] = ['issueKey' => $issueKey, 'author' => $author, 'worklog' => $this->worklogJson($worklogId, $body['comment'], $body['started'], $body['timeSpentSeconds'], $author, $issueKey)];
    }

    /**
     * The key an issue reference (key, old key or id) names now. Issue TIM-<n> has id 10000 + n.
     */
    private function currentIssueKey(string $issueRef): string
    {
        if (1 === preg_match('~^\d+$~', $issueRef)) {
            $issueRef = 'TIM-' . ((int) $issueRef - 10000);
        }

        return $this->movedIssues[$issueRef] ?? $issueRef;
    }

    private function issueIdOf(string $issueKey): string
    {
        $originalKey = array_search($issueKey, $this->movedIssues, true);
        self::assertSame(1, preg_match('~-(\d+)$~', false === $originalKey ? $issueKey : $originalKey, $match));

        return (string) (10000 + (int) $match[1]);
    }

    /**
     * Jira moves the issue to another project: it gets a new key and keeps its id, and the
     * old key still finds it.
     */
    private function moveIssue(string $from, string $to): void
    {
        $this->movedIssues[$from] = $to;
        foreach ($this->jiraWorklogs as $worklogId => $stored) {
            if ($from === $stored['issueKey']) {
                $this->jiraWorklogs[$worklogId]['issueKey'] = $to;
            }
        }
    }

    private function copyWorklog(int $from, int $to): void
    {
        $copy = $this->jiraWorklogs[$from];
        $copy['worklog']['id'] = (string) $to;
        $this->jiraWorklogs[$to] = $copy;
    }

    /**
     * @return array<string, mixed>
     */
    private function worklogJson(int $worklogId, string $comment, string $started, int $timeSpentSeconds, string $author = 'developer', string $issueKey = 'TIM-1'): array
    {
        return [
            'id' => (string) $worklogId,
            'issueId' => $this->issueIdOf($issueKey),
            'comment' => $comment,
            'started' => $started,
            'timeSpentSeconds' => $timeSpentSeconds,
            'created' => '2030-05-14T18:00:00.000+0000',
            'updated' => '2030-05-14T18:00:00.000+0000',
            'author' => $this->cloud ? ['accountId' => 'acc-' . $author] : ['accountId' => 'acc-' . $author, 'name' => $author],
        ];
    }

    /**
     * One page of an issue's worklogs. The fake lists every visible worklog on the first page; a
     * later page lists nothing more. Its total counts the restricted worklogs on every page, and
     * the extra ones on the first page only (gone by the next, as when deleted between pages).
     */
    private function worklogListPage(string $issueKey, string $url): ResponseInterface
    {
        $onIssue = array_filter($this->jiraWorklogs, static fn (array $stored): bool => $stored['issueKey'] === $issueKey);
        $visible = array_diff_key($onIssue, array_flip($this->restrictedWorklogIds));
        $worklogs = array_values(array_map(static fn (array $stored): array => $stored['worklog'], $visible));
        $total = count($onIssue);
        if (1 === preg_match('~startAt=([1-9]\d*)~', $url)) {
            return self::json(['startAt' => 0, 'maxResults' => 1000, 'total' => $total, 'worklogs' => []]);
        }

        return self::json(['startAt' => 0, 'maxResults' => 1000, 'total' => $total + $this->extraWorklogTotal, 'worklogs' => $worklogs]);
    }

    /**
     * @param array<mixed> $data
     */
    private static function json(array $data, int $status = 200): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    private function issueKeys(): array
    {
        $keys = [];
        foreach ($this->jiraWorklogs as $stored) {
            $keys[$stored['issueKey']] = true;
        }

        return array_keys($keys);
    }

    /**
     * A run for the developer's worklogs, under the developer's token or, with $asProjectOwner,
     * under the admin's (PO sync-all).
     */
    private function sync(bool $asProjectOwner = false, bool $dryRun = false): SyncRun
    {
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);
        [$developer, $ticketSystem] = $this->freshRunArguments();
        $tokenOwner = $developer;
        if ($asProjectOwner) {
            $tokenOwner = $this->entityManager->find(User::class, $this->admin->getId());
            self::assertInstanceOf(User::class, $tokenOwner);
        }

        // A run needs its token owner's connection, as in production (#1110: a lost create is
        // decided under the token of whoever sent it).
        if (!$this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $tokenOwner, 'ticketSystem' => $ticketSystem]) instanceof UserTicketsystem) {
            $this->entityManager->persist(new UserTicketsystem()->setUser($tokenOwner)->setTicketSystem($ticketSystem)->setAccessToken('token')->setTokenSecret(''));
            $this->entityManager->flush();
        }

        return $service->syncUser($developer, $tokenOwner, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY), $dryRun);
    }

    /**
     * Each run starts from what the database holds, as a new request would.
     *
     * @return array{User, TicketSystem}
     */
    private function freshRunArguments(): array
    {
        $this->entityManager->clear();
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $developer);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        return [$developer, $ticketSystem];
    }

    /**
     * A create of the entry on the issue that was sent without an answer, as the client leaves it
     * (#1110): an open row of worklog_create_attempts, by default sent under the entry user's token.
     */
    private function sentCreate(Entry $entry, string $issueKey, ?string $issueId = null, ?int $sentByUserId = null): Entry
    {
        $this->entityManager->flush();
        $this->entityManager->getConnection()->insert('worklog_create_attempts', [
            'entry_ref' => (int) $entry->getId(),
            'ticket_system_id' => (int) $this->ticketSystem->getId(),
            'issue_key' => $issueKey,
            'issue_id' => $issueId,
            'sent_by_user_id' => $sentByUserId ?? $entry->getUser()?->getId(),
            'author_user_id' => $entry->getUser()?->getId(),
            'state' => 'pending',
            'link_before' => $entry->getWorklogId(),
        ]);

        return $entry;
    }

    /** Jira books the create whose answer was lost, after the request that sent it gave up. */
    private function landTheLostCreate(): void
    {
        self::assertNotNull($this->landing);
        [$tokenOwner, $issueKey, $worklogId, $body] = $this->landing;
        $this->landing = null;
        $this->store($tokenOwner, $issueKey, $worklogId, $body);
    }

    /**
     * The lease of every open create runs out, as it does LEASE_SECONDS after a create or a
     * decision whose request may still land (#1110): the next decision may claim it.
     */
    /**
     * Gives the outbox a clock that stands still, so a lease it writes is compared with the time
     * it was written at, however long the test runs.
     */
    private function freezeTheOutboxClock(): MockClock
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $allowed = self::getContainer()->getParameter('app.worklog_create_attempts.allowed_outer_transactions');
        self::assertIsNumeric($allowed);
        $clock = new MockClock();
        self::getContainer()->set(WorklogCreateAttempts::class, new WorklogCreateAttempts($entityManager, $clock, (int) $allowed));

        return $clock;
    }

    /**
     * On Jira Cloud the developer's push loses its answer, the lease runs out, and the
     * developer's connection holds the given account id.
     */
    private function loseACloudCreateOfTheDeveloper(string $storedAccountId): int
    {
        $this->cloud = true;
        $this->ticketSystem->setDeploymentType(DeploymentType::CLOUD);
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->connect($this->developer);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $connection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $this->developer->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $connection);
        $connection->setRemoteAccountId($storedAccountId);
        $this->entityManager->flush();

        return $entryId;
    }

    private function leaseRunsOut(): void
    {
        $this->entityManager->getConnection()->executeStatement("UPDATE worklog_create_attempts SET lease_token = NULL, lease_until = '2000-01-01 00:00:00' WHERE lease_until IS NOT NULL");
    }

    /**
     * The state and reason of the entry's open create.
     *
     * @return array<string, mixed>|false
     */
    private function openCreateState(int $entryId): array|false
    {
        return $this->entityManager->getConnection()->fetchAssociative('SELECT state, reason FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId]);
    }

    /**
     * A decision takes over the worklog a create of a new entry booked (9001) without an answer;
     * another request runs $sql on the entry while the decision's PUT is in Jira.
     *
     * @return array{int, WorklogCreateReconciler} the entry and the reconciler that decided once
     */
    private function takeOverWhilePutRuns(string $sql): array
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->loseNextCreateAnswer = true;
        $this->sync();
        $this->leaseRunsOut();
        $connection = $this->entityManager->getConnection();
        $this->onWorklogPut = static function () use ($connection, $entryId, $sql): void {
            $connection->executeStatement($sql, [$entryId]);
        };
        $reconciler = self::getContainer()->get(WorklogCreateReconciler::class);
        self::assertInstanceOf(WorklogCreateReconciler::class, $reconciler);
        $reconciler->settle($entryId, $this->reloadEntry($entryId), requestPath: false);

        return [$entryId, $reconciler];
    }

    /**
     * An entry synced to worklog 9001, whose worklog was deleted in Jira, and whose forced
     * re-creation reached Jira (as 9002) but lost its answer: the create stays open.
     */
    private function entryWhoseForcedRecreationLostItsAnswer(): int
    {
        // A description of its own: the stored base then equals the entry.
        $entry = $this->createSyncEntry($this->developer, self::DAY)->setDescription('planning');
        $this->entityManager->flush();
        $entryId = (int) $entry->getId();
        $this->sync();
        self::assertSame(9001, $this->reloadEntry($entryId)->getWorklogId());
        unset($this->jiraWorklogs[9001]);
        $this->loseNextCreateAnswer = true;

        try {
            $this->forcePush($entryId);
            self::fail('Expected the lost answer to fail the push');
        } catch (JiraApiException) {
            // The answer was lost: the create stays open.
        }

        self::assertTrue($this->hasOpenCreate($entryId));

        return $entryId;
    }

    /** Whether a create of the entry is open in worklog_create_attempts (#1110). */
    private function hasOpenCreate(int $entryId): bool
    {
        return false !== $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM worklog_create_attempts WHERE entry_ref = ? LIMIT 1', [$entryId]);
    }

    private function reloadEntry(int $entryId): Entry
    {
        $this->entityManager->clear();
        $entry = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    private function deleteThroughTheAction(int $entryId): HttpResponse
    {
        $action = self::getContainer()->get(DeleteEntryAction::class);
        self::assertInstanceOf(DeleteEntryAction::class, $action);
        $developer = $this->entityManager->find(User::class, $this->developer->getId());
        self::assertInstanceOf(User::class, $developer);

        return $action(new HttpRequest(request: ['id' => (string) $entryId]), $developer);
    }

    private function connect(User $user): void
    {
        $this->entityManager->persist(new UserTicketsystem()->setUser($user)->setTicketSystem($this->ticketSystem)->setAccessToken('token')->setTokenSecret(''));
    }

    private function pauseConnectionOf(User $user): void
    {
        $connection = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $user->getId(), 'ticketSystem' => $this->ticketSystem->getId()]);
        self::assertInstanceOf(UserTicketsystem::class, $connection);
        $connection->setAvoidConnection(true);
        $this->entityManager->flush();
    }

    private function syncOwnRunOfTheProjectOwner(): SyncRun
    {
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);
        $this->freshRunArguments();
        $projectOwner = $this->entityManager->find(User::class, $this->admin->getId());
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(User::class, $projectOwner);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        return $service->syncUser($projectOwner, $projectOwner, $ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));
    }

    private function setBookTime(bool $bookTime): void
    {
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $this->ticketSystem->getId());
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        $ticketSystem->setBookTime($bookTime);
        $this->entityManager->flush();
    }

    private function saveAsAgentWalltime(int $entryId): void
    {
        $entry = $this->reloadEntry($entryId);
        $previous = clone $entry;
        $entry->setSource(EntrySource::AGENT);
        $this->entityManager->flush();
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch(new EntryEvent($entry, ['previous' => $previous]), EntryEvent::UPDATED);
        $this->entityManager->flush();
    }

    /**
     * Fixture project 3, which books on no ticket system.
     */
    private function projectWithoutJira(): Project
    {
        $project = $this->entityManager->find(Project::class, 3);
        self::assertInstanceOf(Project::class, $project);
        self::assertNull($project->getTicketSystem());

        return $project;
    }

    private function developerEntryCount(): int
    {
        return count($this->entityManager->getRepository(Entry::class)->findBy(['user' => $this->developer->getId(), 'day' => new DateTime(self::DAY)]));
    }

    private static function describe(SyncRun $syncRun): string
    {
        $lines = [json_encode($syncRun->getCounters(), JSON_THROW_ON_ERROR)];
        foreach ($syncRun->getItems() as $item) {
            $lines[] = $item->getKind()->value . ' ' . $item->getIssueKey() . ': ' . $item->getReason();
        }

        return implode("\n", $lines);
    }
}
