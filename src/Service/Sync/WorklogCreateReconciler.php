<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Dto\Jira\JiraUserIdentity;
use App\Dto\Jira\JiraWorkLog;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Entity\WorklogSyncState;
use App\Enum\DeploymentType;
use App\Enum\EntrySource;
use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogCreateAttemptState;
use App\Enum\WorklogSyncStatus;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraWorklogCreateOpenException;
use App\Repository\EntryRepository;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function assert;
use function count;
use function hash;
use function in_array;
use function json_encode;
use function spl_object_id;
use function sprintf;
use function strcasecmp;

use const JSON_THROW_ON_ERROR;

/**
 * Decides every worklog create whose outcome is not known (#1110), from the row
 * WorklogCreateAttempts wrote before the create was sent. Jira is asked through the attempt's
 * own ticket system, with the token of the user who sent the create while it is usable, else
 * the entry's author's:
 *
 * - no worklog of the sender carries the entry's marker "#<entry id>: " on the issue: the
 *   create booked nothing (or its worklog is gone), the row goes;
 * - one does, and the entry still books it (same issue, booking on, duration, not agent
 *   walltime, its link unchanged since the create): it takes the worklog over, with its
 *   current values written to it;
 * - one does, and the entry does not book it any more (changed, deleted): the worklog is
 *   deleted;
 * - anything a person has to decide (several, edited in Jira, linked to another entry, no way
 *   to tell who wrote it, a refused write, no usable token) stays open as unresolved, and is
 *   checked again by every later reconcile; a transient failure leaves it pending.
 *
 * Every step holds the row's lease (WorklogCreateAttempts::claim()), so two requests never
 * decide one create, and none decides one whose create may still land.
 */
class WorklogCreateReconciler
{
    /**
     * How long a save waits after the last check before it checks an unresolved create whose
     * reason depends on Jira only again: a person may have fixed it in Jira meanwhile, and a
     * burst of saves does not ask Jira each time.
     */
    public const int SAVE_RECHECK_SECONDS = 60;

    /** The reasons for which only what Jira holds keeps a create unresolved. */
    private const array REASONS_OF_JIRA = [
        WorklogCreateAttemptReason::SEVERAL,
        WorklogCreateAttemptReason::EDITED,
        WorklogCreateAttemptReason::LINKED_ELSEWHERE,
        WorklogCreateAttemptReason::UNATTRIBUTABLE,
        WorklogCreateAttemptReason::NOT_VISIBLE,
        WorklogCreateAttemptReason::PUT_REFUSED,
        WorklogCreateAttemptReason::DELETE_REFUSED,
    ];

    /** @var array<int, int> attempt id => number of the try that last claimed it in this process */
    private array $triedAt = [];

    /** How many creates this process claimed: a sync run takes it at its start (tries()). */
    private int $tries = 0;

    /**
     * @var array<string, true> the worklogs this run took over or deleted for a create, keyed by
     *                          "<ticket system id>:<worklog id>": a worklog id is unique per Jira only
     */
    private array $decidedWorklogs = [];

    /** Whether the decision under way sent a PUT or DELETE whose answer it has not read. */
    private bool $writeInFlight = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WorklogCreateAttempts $worklogCreateAttempts,
        private readonly JiraOAuthApiFactory $jiraOAuthApiFactory,
        private readonly RemoteWorklogNormalizer $remoteWorklogNormalizer,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Decides the open creates of one entry. A save or delete request reads at most one page
     * of an issue's worklogs and leaves an unresolved create whose inputs did not change to
     * the sync, unless its reason depends on Jira only and SAVE_RECHECK_SECONDS have passed
     * since it was last checked; a sync run decides everything.
     *
     * @param int|null $actingUserId the user whose request decides: Jira refusing another
     *                               user's token leaves the create open for want of a token
     *                               instead of asking this user to reconnect
     *
     * @throws JiraApiUnauthorizedException when Jira refuses the token used
     * @throws JiraApiException             when Jira limits the rate (429)
     *
     * @return list<array{OpenWorklogCreate, WorklogCreateAttemptReason}> the creates left open
     */
    public function settle(int $entryRef, ?Entry $entry, bool $goingAway = false, bool $requestPath = true, ?int $actingUserId = null): array
    {
        $open = [];
        foreach ($this->worklogCreateAttempts->openFor($entryRef) as $attempt) {
            $reason = $this->settleOne($attempt, $entry, $goingAway, $requestPath, $actingUserId);
            if ($reason instanceof WorklogCreateAttemptReason) {
                $open[] = [$attempt, $reason];
            }
        }

        return $open;
    }

    /**
     * "Local wins" on a sync conflict (#1130, decided by the maintainer): decides the entry's
     * open creates afresh, reading each issue's worklogs whole, and holds the lease of every
     * create the decision leaves open, set aside so the forced push may book the entry beside
     * it. A create whose lease runs (a create, PUT or DELETE in flight, or another decider)
     * refuses the push, and none is held then. endLocalWins() ends the hold.
     *
     * @throws JiraApiException             409 while a create's lease runs; 429 when Jira limits the rate
     * @throws JiraApiUnauthorizedException when Jira refuses the token used
     *
     * @return list<array{OpenWorklogCreate, WorklogCreateAttemptReason, string}> each held create, why it is open, and its lease token
     */
    public function holdForLocalWins(Entry $entry, ?int $actingUserId): array
    {
        $entryId = (int) $entry->getId();
        $held = [];
        // The whole list, not a save's one page: a create whose worklog lies beyond it would be
        // left to the sync and closed here, and the entry booked twice.
        foreach ($this->settle($entryId, $entry, false, false, $actingUserId) as [$attempt, $reason]) {
            $token = WorklogCreateAttemptReason::BUSY === $reason ? null : $this->worklogCreateAttempts->claim($attempt->id);
            $claimed = null === $token ? null : $this->worklogCreateAttempts->claimed($attempt->id, $token);
            if (null === $token || !$claimed instanceof OpenWorklogCreate) {
                $this->endLocalWins($held, false);

                throw self::notBooked($entryId, $attempt, WorklogCreateAttemptReason::BUSY);
            }

            $this->worklogCreateAttempts->setAside($claimed->id, $token);
            $held[] = [$claimed, $reason, $token];
        }

        return $held;
    }

    /**
     * Ends the hold of holdForLocalWins(). When the forced push wrote, the held creates are
     * closed; otherwise they are released as they were, so a later resolution still finds them
     * and names why they were open.
     *
     * @param list<array{OpenWorklogCreate, WorklogCreateAttemptReason, string}> $held
     *
     * @return list<WorklogCreateAttemptReason> why each closed create was open
     */
    public function endLocalWins(array $held, bool $written): array
    {
        $closed = [];
        foreach ($held as [$attempt, $reason, $token]) {
            $this->worklogCreateAttempts->putBack($attempt->id);
            if ($written && $this->worklogCreateAttempts->resolve($attempt->id, $token)) {
                $closed[] = $reason;

                continue;
            }

            $this->worklogCreateAttempts->release($attempt->id, $token, $attempt->state, $attempt->reason, $attempt->decidedFor);
        }

        return $closed;
    }

    /** The refusal to book an entry while a create of it is open (409). */
    public static function notBooked(int $entryId, OpenWorklogCreate $attempt, WorklogCreateAttemptReason $reason): JiraWorklogCreateOpenException
    {
        return new JiraWorklogCreateOpenException(sprintf('Entry %d is not booked: an earlier worklog create on %s may have reached Jira without an answer and is not resolved: %s.', $entryId, $attempt->issueKey, $reason->message()), $attempt->id, $reason);
    }

    /**
     * Decides the open creates of a user's entries on a ticket system, as a save would: the
     * push after an authorization runs it first, so an entry whose create lost its answer
     * takes its worklog over instead of being refused.
     *
     * @throws JiraApiUnauthorizedException when Jira refuses the token used
     * @throws JiraApiException             when Jira limits the rate (429)
     *
     * @return list<array{OpenWorklogCreate, WorklogCreateAttemptReason}> the creates left open
     */
    public function settleOfAuthor(User $author, TicketSystem $ticketSystem, int $limit): array
    {
        $open = [];
        foreach ($this->worklogCreateAttempts->openOfAuthor((int) $ticketSystem->getId(), (int) $author->getId(), $limit) as $attempt) {
            $entry = $this->entityManager->find(Entry::class, $attempt->entryRef);
            $reason = $this->settleOne($attempt, $entry, !$entry instanceof Entry, true);
            if ($reason instanceof WorklogCreateAttemptReason) {
                $open[] = [$attempt, $reason];
            }
        }

        return $open;
    }

    /**
     * Whether a create's decision in this run took the worklog of this ticket system over or
     * deleted it: the run then no longer offers it to the import.
     */
    public function decidedWorklog(int $ticketSystemId, int $worklogId): bool
    {
        return isset($this->decidedWorklogs[$ticketSystemId . ':' . $worklogId]);
    }

    /**
     * A sync run starts: the worklogs earlier decisions took over or deleted are in what it
     * reads, or gone from it.
     */
    public function forgetDecidedWorklogs(): void
    {
        $this->decidedWorklogs = [];
    }

    /**
     * Whether a decision tried the create after the given number of tries: a run's push that
     * did has decided it, reported it left open, or found another request working on it
     * already.
     */
    public function triedAfter(int $attemptId, int $triedSince): bool
    {
        return ($this->triedAt[$attemptId] ?? 0) > $triedSince;
    }

    /** Counts the create as tried: a sync run reported it with its push's refusal (#1154). */
    public function markTried(int $attemptId): void
    {
        $this->triedAt[$attemptId] = ++$this->tries;
    }

    /** The number of tries so far, for a sync run to leave out the creates its pushes tried. */
    public function tries(): int
    {
        return $this->tries;
    }

    /**
     * Decides the open creates of a ticket system (with $authorUserId those of that user's
     * entries), those tried longest ago first: the sync's pass over creates whose entry is gone
     * or was not pushed since.
     *
     * A failure deciding one create leaves that create open and the pass goes on; Jira limiting
     * the rate ends the pass with the creates it decided so far.
     *
     * @return list<array{OpenWorklogCreate, WorklogCreateAttemptReason}> the creates left open
     */
    public function settleOldest(TicketSystem $ticketSystem, int $triedSince, int $limit, ?int $authorUserId = null): array
    {
        $open = [];
        foreach ($this->worklogCreateAttempts->oldestTried((int) $ticketSystem->getId(), $limit, $authorUserId) as $attempt) {
            if ($this->triedAfter($attempt->id, $triedSince)) {
                // Decided by the run's own push already.
                continue;
            }

            try {
                $entry = $this->entityManager->find(Entry::class, $attempt->entryRef);
                $reason = $this->settleOne($attempt, $entry, !$entry instanceof Entry, false);
            } catch (JiraApiUnauthorizedException) {
                // The token of the sender or author, not necessarily the run's: that user has
                // to reconnect, the run goes on.
                $reason = WorklogCreateAttemptReason::LOOKUP_FAILED;
            } catch (Throwable $throwable) {
                if ($throwable instanceof JiraApiException && 429 === $throwable->getCode()) {
                    // Every later call would be limited too: the pass ends with what it decided.
                    break;
                }

                // One create's failure (a lock wait, an unreadable answer) is that create's: the
                // pass goes on with the next.
                $this->logger?->error('Deciding a worklog create whose answer may have been lost failed', ['entry' => $attempt->entryRef, 'attempt' => $attempt->id, 'exception' => $throwable]);
                $reason = WorklogCreateAttemptReason::LOOKUP_FAILED;
            }

            // Another request works on the create right now (#1144): its outcome is that
            // request's, not an error of this pass.
            if ($reason instanceof WorklogCreateAttemptReason && (WorklogCreateAttemptReason::BUSY !== $reason || !$this->worklogCreateAttempts->isWorkedOnNow($attempt->id))) {
                $open[] = [$attempt, $reason];
            }
        }

        return $open;
    }

    /**
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     *
     * @return WorklogCreateAttemptReason|null null when the create is decided and its row gone
     */
    private function settleOne(OpenWorklogCreate $attempt, ?Entry $entry, bool $goingAway, bool $requestPath, ?int $actingUserId = null): ?WorklogCreateAttemptReason
    {
        $ticketSystem = $this->entityManager->find(TicketSystem::class, $attempt->ticketSystemId);
        if (!$ticketSystem instanceof TicketSystem) {
            return null;
        }

        [$user, $bySender] = $this->tokenUser($attempt, $ticketSystem);
        $decidedFor = $this->decidedFor($entry, $goingAway, $user);
        if ($requestPath && WorklogCreateAttemptState::UNRESOLVED === $attempt->state && $attempt->decidedFor === $decidedFor && !$this->dueForRecheck($attempt)) {
            return $attempt->reason ?? WorklogCreateAttemptReason::BUSY;
        }

        $token = $this->worklogCreateAttempts->claim($attempt->id);
        $claimed = null === $token ? null : $this->worklogCreateAttempts->claimed($attempt->id, $token);
        if (null === $token || !$claimed instanceof OpenWorklogCreate) {
            // Tried all the same: a sync run that found it busy for its push does not report it
            // a second time as left open (#1144).
            $this->triedAt[$attempt->id] = ++$this->tries;

            return WorklogCreateAttemptReason::BUSY;
        }

        // Read before the claim, the copy may lack what the creator recorded since (its answer).
        $attempt = $claimed;

        $this->triedAt[$attempt->id] = ++$this->tries;
        $this->writeInFlight = false;

        try {
            $this->decideFallingBack($attempt, $token, $entry, $goingAway, $requestPath, $ticketSystem, [$user, $bySender], $actingUserId);
        } catch (WorklogCreateLeftOpen $leftOpen) {
            $this->leaveOpen($attempt, $token, $leftOpen->state, $leftOpen->reason, $decidedFor);
            $this->logger?->warning('Worklog create whose answer may have been lost stays open', ['entry' => $attempt->entryRef, 'attempt' => $attempt->id, 'reason' => $leftOpen->reason->value]);

            return $leftOpen->reason;
        } catch (Throwable $throwable) {
            try {
                $this->leaveOpen($attempt, $token, $attempt->state, $attempt->reason, $attempt->decidedFor);
            } catch (Throwable $releaseFailed) {
                // The claim's lease runs out by itself; the failure that matters is the first.
                $this->logger?->error('Releasing a worklog create after a failed decision failed', ['attempt' => $attempt->id, 'exception' => $releaseFailed]);
            }

            throw $throwable;
        }

        $this->worklogCreateAttempts->resolve($attempt->id, $token);

        return null;
    }

    /**
     * Whether a save checks an unresolved create again although its inputs did not change: its
     * reason depends on Jira only, which a person may have fixed, and the last check lies
     * SAVE_RECHECK_SECONDS back.
     */
    private function dueForRecheck(OpenWorklogCreate $attempt): bool
    {
        return in_array($attempt->reason, self::REASONS_OF_JIRA, true) && $this->worklogCreateAttempts->triedBefore($attempt, self::SAVE_RECHECK_SECONDS);
    }

    /**
     * Records what a decision left open. While a write it sent is unanswered, that write may still
     * land: the row then stays leased, held by nobody, until the write has long timed out.
     */
    private function leaveOpen(OpenWorklogCreate $attempt, string $token, WorklogCreateAttemptState $state, ?WorklogCreateAttemptReason $reason, ?string $decidedFor): void
    {
        if ($this->writeInFlight) {
            $this->worklogCreateAttempts->holdAfterUnknownWrite($attempt->id, $token, $state, $reason, $decidedFor);

            return;
        }

        $this->worklogCreateAttempts->release($attempt->id, $token, $state, $reason, $decidedFor);
    }

    /**
     * Decides under the sender's token, else the author's. Jira refusing the sender's token
     * concerns the sender, not the user whose save or run decides the create: the author's
     * token then decides it, or without one the create stays open.
     *
     * @param array{?User, bool} $tokenUser the user whose token decides, and whether it is the sender
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException when Jira refuses the author's token
     * @throws JiraApiException
     */
    private function decideFallingBack(OpenWorklogCreate $attempt, string $token, ?Entry $entry, bool $goingAway, bool $requestPath, TicketSystem $ticketSystem, array $tokenUser, ?int $actingUserId): void
    {
        [$user, $bySender] = $tokenUser;
        try {
            $this->decide($attempt, $token, $entry, $goingAway, $requestPath, $ticketSystem, $user, $bySender);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            // The author's own token refused: the author is the one to reconnect.
            if (!$bySender || $attempt->authorUserId === $attempt->sentByUserId) {
                $this->refused($jiraApiUnauthorizedException, $user, $attempt, $actingUserId);
            }

            $author = $this->authorWithUsableConnection($attempt, $ticketSystem);
            if (!$author instanceof User) {
                throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::NO_TOKEN);
            }

            try {
                $this->decide($attempt, $token, $entry, $goingAway, $requestPath, $ticketSystem, $author, false);
            } catch (JiraApiUnauthorizedException $refusedAuthor) {
                $this->refused($refusedAuthor, $author, $attempt, $actingUserId);
            }
        }
    }

    /**
     * Jira refused the token of $tokenUser. That user is the one to reconnect: the refusal
     * reaches a request of theirs, or one that names nobody acting. A request of anyone else
     * leaves the create open for want of a token.
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     */
    private function refused(JiraApiUnauthorizedException $jiraApiUnauthorizedException, ?User $tokenUser, OpenWorklogCreate $attempt, ?int $actingUserId): never
    {
        if (null !== $actingUserId && $tokenUser?->getId() !== $actingUserId) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::NO_TOKEN);
        }

        throw $jiraApiUnauthorizedException;
    }

    /** The entry's author while their connection is usable. */
    private function authorWithUsableConnection(OpenWorklogCreate $attempt, TicketSystem $ticketSystem): ?User
    {
        if (null === $attempt->authorUserId) {
            return null;
        }

        $author = $this->entityManager->find(User::class, $attempt->authorUserId);

        return $author instanceof User && $this->hasUsableConnection($author, $ticketSystem) ? $author : null;
    }

    /**
     * Decides one create while its lease holds. Returns when nothing of it is left open (the
     * row is deleted by the caller, or already gone with the link it stored).
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     */
    private function decide(OpenWorklogCreate $attempt, string $token, ?Entry $entry, bool $goingAway, bool $requestPath, TicketSystem $ticketSystem, ?User $user, bool $bySender): void
    {
        if (!$user instanceof User) {
            throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, WorklogCreateAttemptReason::NO_TOKEN);
        }

        // Bounded: the decision runs under the row's lease.
        $api = $this->jiraOAuthApiFactory->create($user, $ticketSystem)->boundRequests();
        $worklogs = $this->readWorklogs($api, $attempt, $bySender, $requestPath, $ticketSystem);
        [$free, $linkedToEntry] = null === $worklogs ? [[], false] : $this->unlinkedMarked($attempt, $worklogs, $ticketSystem);
        if ([] === $free) {
            return;
        }

        // The worklog the create's answer named is the create's, whoever's token reads it now and
        // whether or not its sender still exists: only a worklog found by its marker needs its
        // author checked.
        $senders = null !== $attempt->answeredWorklogId ? $free : $this->sendersWorklogs($attempt, $free, $ticketSystem, $api, $bySender);
        if ([] === $senders) {
            return;
        }

        if (count($senders) > 1) {
            throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, WorklogCreateAttemptReason::SEVERAL);
        }

        $worklog = $senders[0];
        if ($this->wasEditedInJira($worklog, $attempt)) {
            throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, WorklogCreateAttemptReason::EDITED);
        }

        // The lookup may have taken a while: the write that follows needs the lease again.
        if (!$this->worklogCreateAttempts->renew($attempt->id, $token)) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::BUSY);
        }

        // An entry linked to one of the marked worklogs books that one: a free one is a duplicate.
        if (!$linkedToEntry && $entry instanceof Entry && !$goingAway && $this->entryBooks($attempt, $entry, $ticketSystem, $api)) {
            $this->takeOver($attempt, $token, $entry, $worklog, $api, $ticketSystem);

            return;
        }

        // The entry's lookups may have taken a while: the DELETE needs the lease again.
        if (!$this->worklogCreateAttempts->renew($attempt->id, $token)) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::BUSY);
        }

        $this->deleteWorklog($attempt, $worklog, $api);
        // A save that moved the entry back to the issue meanwhile: the next decision books it there.
        if ($entry instanceof Entry && !$this->worklogCreateAttempts->resolveUnlessEntryReturned($attempt, $token, $entry->getVersion())) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::BUSY);
        }
    }

    /**
     * The worklogs on the issue the create named; null when the issue is gone, which removes
     * its worklogs. Jira answers 404 as well for an issue the token's user may not see, so a 404
     * means gone only under the sender's token, confirmed by the author's: else the create
     * stays open for a person.
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     *
     * @return list<JiraWorkLog>|null
     */
    private function readWorklogs(JiraOAuthApiService $api, OpenWorklogCreate $attempt, bool $bySender, bool $requestPath, TicketSystem $ticketSystem): ?array
    {
        try {
            $read = $api->readIssueWorklogsCounted($attempt->issueRef(), $requestPath ? 1 : null);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            throw $jiraApiUnauthorizedException;
        } catch (JiraApiInvalidResourceException) {
            if ($bySender && $this->goneForTheAuthor($attempt, $ticketSystem)) {
                return null;
            }

            throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, WorklogCreateAttemptReason::NOT_VISIBLE);
        } catch (JiraApiException|JsonException $exception) {
            $this->rethrowRateLimit($exception);

            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::LOOKUP_FAILED);
        }

        if (null === $read) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::LEFT_TO_SYNC);
        }

        // A list short of Jira's total may lack the create's worklog: its absence proves nothing.
        [$worklogs, $complete] = $read;
        if (!$complete) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::LOOKUP_FAILED);
        }

        return $worklogs;
    }

    /**
     * Whether the issue is gone, the sender's token having got a 404. A sender who is the
     * entry's author settles it (decided for #1110): one who cannot see the issue cannot book a
     * second worklog there either. Another sender needs the author's token to get a 404 too;
     * without a usable connection of the author's, or an answer that tells, it is not confirmed.
     *
     * @throws JiraApiException when Jira limits the rate
     */
    private function goneForTheAuthor(OpenWorklogCreate $attempt, TicketSystem $ticketSystem): bool
    {
        if ($attempt->authorUserId === $attempt->sentByUserId) {
            return true;
        }

        $author = $this->authorWithUsableConnection($attempt, $ticketSystem);
        if (!$author instanceof User) {
            return false;
        }

        try {
            $this->jiraOAuthApiFactory->create($author, $ticketSystem)->boundRequests()->readIssueWorklogs($attempt->issueRef(), 1);
        } catch (JiraApiInvalidResourceException) {
            return true;
        } catch (JiraApiException|JsonException $exception) {
            $this->rethrowRateLimit($exception);
        }

        return false;
    }

    /**
     * The worklogs carrying the entry's marker that no entry is linked to, and whether the
     * entry itself is linked to one of the marked ones (round 4: every marked worklog is
     * checked, so a free one beside the entry's own is decided too). A worklog the create's
     * answer named is the only one looked at.
     *
     * @param list<JiraWorkLog> $worklogs
     *
     * @throws WorklogCreateLeftOpen when another entry is linked to one of them
     *
     * @return array{list<JiraWorkLog>, bool}
     */
    private function unlinkedMarked(OpenWorklogCreate $attempt, array $worklogs, TicketSystem $ticketSystem): array
    {
        $marked = array_values(array_filter(
            $worklogs,
            // The worklog the create's answer named is the create's, whatever its comment says
            // now; without an answer, the marker in the comment is all that tells it.
            static fn (JiraWorkLog $workLog): bool => $workLog->hasValidId()
                && (null === $attempt->answeredWorklogId
                    ? WorklogCreateAttempts::entryRefInComment($workLog->comment) === $attempt->entryRef
                    : $attempt->answeredWorklogId === $workLog->id),
        ));
        if ([] === $marked) {
            return [[], false];
        }

        $repository = $this->entityManager->getRepository(Entry::class);
        assert($repository instanceof EntryRepository);
        $linked = $repository->findByWorklogIdsBookedOn(array_map(static fn (JiraWorkLog $workLog): int => (int) $workLog->id, $marked), $ticketSystem);

        $free = [];
        $linkedToEntry = false;
        foreach ($marked as $workLog) {
            $linkedEntry = $linked[(int) $workLog->id] ?? null;
            if (!$linkedEntry instanceof Entry) {
                $free[] = $workLog;
            } elseif ($linkedEntry->getId() === $attempt->entryRef) {
                $linkedToEntry = true;
            } else {
                throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, WorklogCreateAttemptReason::LINKED_ELSEWHERE);
            }
        }

        return [$free, $linkedToEntry];
    }

    /**
     * Those of the worklogs the user who sent the create wrote: a create is booked under its
     * sender's token. A worklog whose author cannot be told keeps the create open.
     *
     * @param list<JiraWorkLog> $worklogs
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     *
     * @return list<JiraWorkLog>
     */
    private function sendersWorklogs(OpenWorklogCreate $attempt, array $worklogs, TicketSystem $ticketSystem, JiraOAuthApiService $api, bool $bySender): array
    {
        $sender = null !== $attempt->sentByUserId ? $this->entityManager->find(User::class, $attempt->sentByUserId) : null;
        if (!$sender instanceof User) {
            throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, WorklogCreateAttemptReason::UNATTRIBUTABLE);
        }

        $isSenders = $this->senderMatcher($sender, $ticketSystem, $api, $bySender);
        $senders = [];
        foreach ($worklogs as $workLog) {
            $written = $isSenders($workLog);
            if (null === $written) {
                throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, WorklogCreateAttemptReason::UNATTRIBUTABLE);
            }

            if ($written) {
                $senders[] = $workLog;
            }
        }

        return $senders;
    }

    /**
     * Tells whether the sender wrote a worklog: true, false, or null when it cannot be told.
     * On Jira Cloud a worklog names its author by account id only, and only the sender's own
     * token tells which account the sender books under now: under another token, when Jira
     * does not answer (a refusal included), or when the answer names another account than the
     * stored one (a reconnect), nothing can be told. Else the stored id counts, or without one
     * the account Jira named. On Jira Server the sender's token asks Jira; another token
     * compares the author's name with the sender's user name and stored Jira name.
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     *
     * @return callable(JiraWorkLog): ?bool
     */
    private function senderMatcher(User $sender, TicketSystem $ticketSystem, JiraOAuthApiService $api, bool $bySender): callable
    {
        $row = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $sender, 'ticketSystem' => $ticketSystem]);
        $senderRow = $row instanceof UserTicketsystem ? $row : null;
        if (DeploymentType::CLOUD === $ticketSystem->getDeploymentType()) {
            return $this->cloudSenderMatcher($senderRow?->getRemoteAccountId(), $api, $bySender);
        }

        if ($bySender) {
            $myself = $this->myself($api, false);
            if (!$myself instanceof JiraUserIdentity) {
                return static fn (JiraWorkLog $workLog): ?bool => null;
            }

            return $myself->authored(...);
        }

        return fn (JiraWorkLog $workLog): ?bool => $this->isWorklogOf($sender, $senderRow, $ticketSystem, $workLog);
    }

    /**
     * The Cloud half of senderMatcher(): only the sender's own token tells the account.
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     *
     * @return callable(JiraWorkLog): ?bool
     */
    private function cloudSenderMatcher(?string $storedId, JiraOAuthApiService $api, bool $bySender): callable
    {
        $stored = null !== $storedId && '' !== $storedId;
        $myself = $bySender ? $this->myself($api, true) : null;
        if (!$myself instanceof JiraUserIdentity || $stored && $myself->accountId !== $storedId) {
            return static fn (JiraWorkLog $workLog): ?bool => null;
        }

        if ($stored) {
            return static fn (JiraWorkLog $workLog): ?bool => null === $workLog->authorAccountId ? null : $workLog->authorAccountId === $storedId;
        }

        return $myself->authored(...);
    }

    /**
     * The token owner's Jira identity. On Cloud a failure leaves it unknown and a found
     * account id is stored for later checks; on Server it keeps the create pending.
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     */
    private function myself(JiraOAuthApiService $api, bool $cloud): ?JiraUserIdentity
    {
        try {
            $myself = $api->getMyself();
        } catch (Throwable $throwable) {
            if ($cloud) {
                return null;
            }

            if ($throwable instanceof JiraApiUnauthorizedException || !$throwable instanceof JiraApiException && !$throwable instanceof JsonException) {
                throw $throwable;
            }

            $this->rethrowRateLimit($throwable);

            throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::PENDING, WorklogCreateAttemptReason::LOOKUP_FAILED);
        }

        if ($cloud) {
            if (null === $myself->accountId || '' === $myself->accountId) {
                return null;
            }

            $api->rememberOwnAccountId($myself->accountId);
        }

        return $myself;
    }

    /**
     * Whether the user wrote the worklog; null when it cannot be told. The Jira id stored for the
     * user (JiraAuthorMapper stores the account id, on Jira Server the user name) is the only
     * proof: a Jira user who merely shares the TimeTracker username is someone else. Without a
     * stored id the TimeTracker username is the user's Jira name, as JiraAuthorMapper itself
     * matches it, unless another user's connection claims that name. Another author name proves
     * nothing, with a stored id or without (round 6: a Jira name may differ from the username,
     * and nothing stores it on Server; a Server user may be renamed after their name was stored):
     * the worklog is someone else's only when another user's connection names its author.
     */
    private function isWorklogOf(User $user, ?UserTicketsystem $userTicketSystem, TicketSystem $ticketSystem, JiraWorkLog $workLog): ?bool
    {
        $accountId = '' === $workLog->authorAccountId ? null : $workLog->authorAccountId;
        $name = '' === $workLog->authorName ? null : $workLog->authorName;
        if (null === $accountId && null === $name) {
            return null;
        }

        $storedId = $userTicketSystem?->getRemoteAccountId();
        if (null !== $storedId && '' !== $storedId) {
            if ($accountId === $storedId || (null !== $name && 0 === strcasecmp($storedId, $name))) {
                return true;
            }
        } elseif ($this->isTheUsersName($user, $name)) {
            return !$this->claimedByAnother($user, $ticketSystem, $name);
        }

        return $this->claimedByAnother($user, $ticketSystem, $name) || $this->claimedByAnother($user, $ticketSystem, $accountId) ? false : null;
    }

    /** Whether the Jira user name is the user's TimeTracker username, as JiraAuthorMapper matches it. */
    private function isTheUsersName(User $user, ?string $name): bool
    {
        $username = (string) $user->getUsername();

        return null !== $name && '' !== $username && 0 === strcasecmp($username, $name);
    }

    /**
     * Whether another user's connection to the ticket system has this Jira id stored. The user's
     * own rows do not count: nothing in the schema keeps a user to one row per ticket system.
     */
    private function claimedByAnother(User $user, TicketSystem $ticketSystem, ?string $remoteId): bool
    {
        if (null === $remoteId) {
            return false;
        }

        $claimed = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['ticketSystem' => $ticketSystem, 'remoteAccountId' => $remoteId]);

        return $claimed instanceof UserTicketsystem && $claimed->getUser()?->getId() !== $user->getId();
    }

    /**
     * Whether the entry still books the worklog the create left: it is pushed to the attempt's
     * ticket system (its project's own or internal Jira, booking on), with a duration, not as
     * agent walltime, on the same issue, and its link is the one it had when the create was
     * sent (one stored since names the entry's worklog, the create's is then a duplicate).
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function entryBooks(OpenWorklogCreate $attempt, Entry $entry, TicketSystem $ticketSystem, JiraOAuthApiService $api): bool
    {
        if (EntrySource::AGENT === $entry->getSource() || in_array($entry->getTicket(), ['', '0'], true) || $entry->getDuration() <= 0) {
            return false;
        }

        $project = $entry->getProject();
        if (!$project instanceof Project || !$ticketSystem->getBookTime()) {
            return false;
        }

        // The push books a mirrored project's entries on the internal Jira only, the others
        // on the project's own ticket system.
        $target = $this->internalTicketSystem($project) ?? $project->getTicketSystem();
        if (!$target instanceof TicketSystem || $target->getId() !== $ticketSystem->getId()) {
            return false;
        }

        $storedLink = $this->worklogCreateAttempts->storedLink($attempt->entryRef);
        if (false === $storedLink || $storedLink !== $attempt->linkBefore) {
            return false;
        }

        if (0 === strcasecmp($entry->getTicket(), $attempt->issueKey)) {
            return true;
        }

        // A moved issue keeps its id: the entry may name it by its new key.
        return null !== $attempt->issueId && $this->issueIdOf($entry->getTicket(), $attempt, $api) === $attempt->issueId;
    }

    /**
     * The id of the issue the entry names, null when Jira does not have it.
     *
     * @throws WorklogCreateLeftOpen        when Jira fails to tell it
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException             when Jira limits the rate
     */
    private function issueIdOf(string $issueKey, OpenWorklogCreate $attempt, JiraOAuthApiService $api): ?string
    {
        try {
            return $api->getIssueId($issueKey);
        } catch (JiraApiUnauthorizedException $jiraApiUnauthorizedException) {
            throw $jiraApiUnauthorizedException;
        } catch (JiraApiException|JsonException $exception) {
            $this->rethrowRateLimit($exception);

            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::LOOKUP_FAILED);
        }
    }

    /**
     * The internal Jira a project mirrors into, as InternalTicketRemapper::internalTicketSystem()
     * finds it; the remapper itself depends on the write service, which depends on this.
     */
    private function internalTicketSystem(Project $project): ?TicketSystem
    {
        if (!$project->hasInternalJiraProjectKey()) {
            return null;
        }

        $ticketSystem = $this->entityManager->find(TicketSystem::class, (int) $project->getInternalJiraTicketSystem());

        return $ticketSystem instanceof TicketSystem && InternalTicketRemapper::booksWorklogs($ticketSystem) ? $ticketSystem : null;
    }

    /**
     * Writes the entry's current values to the worklog, then links it, both under the lease.
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     */
    private function takeOver(OpenWorklogCreate $attempt, string $token, Entry $entry, JiraWorkLog $worklog, JiraOAuthApiService $api, TicketSystem $ticketSystem): void
    {
        $worklogId = (int) $worklog->id;
        // Recorded first: if the update lands unanswered, the next decision knows it for ours.
        if (!$this->worklogCreateAttempts->recordOwnWrite($attempt->id, $token, $api->worklogFingerprint($entry))) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::BUSY);
        }

        $this->writeInFlight = true;
        try {
            $written = $api->updateIssueWorklog($entry, $entry->getTicket(), $worklogId);
        } catch (JiraApiException|JsonException $exception) {
            $this->failedWrite($exception, WorklogCreateAttemptReason::PUT_REFUSED, WorklogCreateAttemptReason::PUT_FAILED);
        }

        // An answer that does not name the worklog does not confirm the update, which may still
        // land: the row cools down as after a lost PUT.
        if (!$written->hasValidId() || (int) $written->id !== $worklogId) {
            $this->failedWrite(new JiraApiException('Jira answered the worklog update without the worklog.', 502), WorklogCreateAttemptReason::PUT_REFUSED, WorklogCreateAttemptReason::PUT_FAILED);
        }

        $this->writeInFlight = false;

        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entry]);
        if (!$this->worklogCreateAttempts->linkAndResolve($attempt, $token, $worklogId, $entry->getTicket(), $entry->getVersion(), $this->rebase($entry, $written, $ticketSystem))) {
            throw new WorklogCreateLeftOpen($attempt->state, WorklogCreateAttemptReason::BUSY);
        }

        $this->decidedWorklogs[$ticketSystem->getId() . ':' . $worklogId] = true;
        $entry->setWorklogId($worklogId);
        $entry->setSyncedToTicketsystem(true);
        $unitOfWork = $this->entityManager->getUnitOfWork();
        if ($unitOfWork->isInIdentityMap($entry)) {
            $unitOfWork->setOriginalEntityProperty(spl_object_id($entry), 'worklogId', $worklogId);
            $unitOfWork->setOriginalEntityProperty(spl_object_id($entry), 'syncedToTicketsystem', true);
        }

        if ($state instanceof WorklogSyncState) {
            // Written in the database with the link: the managed copy follows it.
            $this->followDatabase($state);
        }

        $this->logger?->info('Worklog of a create whose answer was lost taken over', ['entry' => $attempt->entryRef, 'worklog' => $worklogId]);
    }

    private function followDatabase(WorklogSyncState $state): void
    {
        $stillThere = false !== $this->entityManager->getConnection()->fetchOne('SELECT id FROM worklog_sync_state WHERE id = ?', [(int) $state->getId()], [ParameterType::INTEGER]);
        if ($stillThere) {
            $this->entityManager->refresh($state);

            return;
        }

        $this->entityManager->detach($state);
    }

    /**
     * Gives the entry's sync state the base of the worklog it now links, as a push does after
     * its write: a state left with the base of a worklog the entry was linked to before would
     * make the next push see an edit in Jira. Without a usable answer the state goes. An entry
     * without a state gets its base from the next push, as any entry does. Run in the
     * transaction that stores the link: a run without a later flush would lose a change made
     * in memory only.
     *
     * @return Closure(Connection): void
     */
    private function rebase(Entry $entry, JiraWorkLog $written, TicketSystem $ticketSystem): Closure
    {
        $entryId = (int) $entry->getId();
        if (null === $written->started || '' === $written->started || null === $written->updated || '' === $written->updated) {
            return static function (Connection $connection) use ($entryId): void {
                $connection->executeStatement('DELETE FROM worklog_sync_state WHERE entry_id = ?', [$entryId], [ParameterType::INTEGER]);
            };
        }

        $values = [
            (int) $ticketSystem->getId(),
            WorklogSyncStatus::IN_SYNC->value,
            $this->remoteWorklogNormalizer->normalize($written, $entry->getTicket())->toArray(),
            $written->updated,
            DateTimeImmutable::createFromInterface($this->clock->now()),
            $entryId,
        ];

        return static function (Connection $connection) use ($values): void {
            $connection->executeStatement(
                'UPDATE worklog_sync_state SET ticket_system_id = ?, status = ?, base_payload = ?, base_updated_at = ?, conflict_remote_payload = NULL, last_synced_at = ? WHERE entry_id = ?',
                $values,
                [ParameterType::INTEGER, ParameterType::STRING, Types::JSON, ParameterType::STRING, Types::DATETIME_IMMUTABLE, ParameterType::INTEGER],
            );
        };
    }

    /**
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException
     */
    private function deleteWorklog(OpenWorklogCreate $attempt, JiraWorkLog $worklog, JiraOAuthApiService $api): void
    {
        $this->writeInFlight = true;
        try {
            $api->deleteIssueWorklog($attempt->issueRef(), (int) $worklog->id);
        } catch (JiraApiInvalidResourceException) {
            // Gone already.
        } catch (JiraApiException|JsonException $exception) {
            $this->failedWrite($exception, WorklogCreateAttemptReason::DELETE_REFUSED, WorklogCreateAttemptReason::DELETE_FAILED);
        }

        $this->writeInFlight = false;

        $this->decidedWorklogs[$attempt->ticketSystemId . ':' . (int) $worklog->id] = true;
        $this->logger?->info('Worklog of a create whose answer was lost deleted', ['entry' => $attempt->entryRef, 'worklog' => $worklog->id]);
    }

    /**
     * A PUT or DELETE failed. A refusal changed nothing in Jira; without an answer that tells,
     * the write may still land, and the create stays pending while its lease holds.
     *
     * @throws WorklogCreateLeftOpen
     * @throws JiraApiUnauthorizedException
     * @throws JiraApiException             when Jira limits the rate
     */
    private function failedWrite(JiraApiException|JsonException $exception, WorklogCreateAttemptReason $refused, WorklogCreateAttemptReason $failed): never
    {
        if (WorklogCreateAttempts::isRefusal($exception)) {
            $this->writeInFlight = false;
            if ($exception instanceof JiraApiUnauthorizedException) {
                throw $exception;
            }

            $this->rethrowRateLimit($exception);

            throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::UNRESOLVED, $refused);
        }

        throw new WorklogCreateLeftOpen(WorklogCreateAttemptState::PENDING, $failed);
    }

    /**
     * Whether someone changed the worklog after it was booked. Jira stamps both created and
     * updated in milliseconds and gives a new worklog the same value for both (measured on
     * Jira Server 9.12); a second of difference is allowed in case another Jira stamps them a
     * moment apart. Without both stamps an edit cannot be ruled out. A change that left the
     * values an earlier decision of this create wrote is that decision's own update.
     */
    private function wasEditedInJira(JiraWorkLog $workLog, OpenWorklogCreate $attempt): bool
    {
        $created = $this->parseJiraTimestamp($workLog->created);
        $updated = $this->parseJiraTimestamp($workLog->updated);
        if ($created instanceof DateTimeImmutable && $updated instanceof DateTimeImmutable && (float) $updated->format('U.u') - (float) $created->format('U.u') <= 1.0) {
            return false;
        }

        return null === $attempt->ownWrite || WorklogCreateAttempts::fingerprint($workLog->comment, $workLog->started, $workLog->timeSpentSeconds) !== $attempt->ownWrite;
    }

    private function parseJiraTimestamp(?string $timestamp): ?DateTimeImmutable
    {
        $parsed = null === $timestamp ? false : DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vO', $timestamp);

        return false === $parsed ? null : $parsed;
    }

    /**
     * The sender while their connection is usable, else the entry's author while theirs is.
     *
     * @return array{?User, bool} the user, and whether it is the sender
     */
    private function tokenUser(OpenWorklogCreate $attempt, TicketSystem $ticketSystem): array
    {
        foreach ([[$attempt->sentByUserId, true], [$attempt->authorUserId, false]] as [$userId, $isSender]) {
            $user = null !== $userId ? $this->entityManager->find(User::class, $userId) : null;
            if ($user instanceof User && $this->hasUsableConnection($user, $ticketSystem)) {
                return [$user, $isSender];
            }
        }

        return [null, false];
    }

    /**
     * A connection with a token, not paused. Whether the ticket system books time does not
     * matter: reading and deleting a create's worklog is no booking.
     */
    private function hasUsableConnection(User $user, TicketSystem $ticketSystem): bool
    {
        $row = $this->entityManager->getRepository(UserTicketsystem::class)->findOneBy(['user' => $user, 'ticketSystem' => $ticketSystem]);

        return $row instanceof UserTicketsystem && '' !== $row->getAccessToken() && !$row->getAvoidConnection();
    }

    /**
     * What a decision about the create depends on besides Jira: a save retries an unresolved
     * create when one of these changed, or as dueForRecheck() allows.
     */
    private function decidedFor(?Entry $entry, bool $goingAway, ?User $user): string
    {
        $project = $entry?->getProject();

        // A fingerprint, not a secret: a fast non-cryptographic hash is enough.
        return hash('xxh128', json_encode([
            $goingAway || !$entry instanceof Entry,
            $entry?->getTicket(),
            ($entry?->getDuration() ?? 0) > 0,
            $entry?->getSource()->value,
            $project?->getTicketSystem()?->getId(),
            $project?->getTicketSystem()?->getBookTime(),
            $project?->getInternalJiraTicketSystem(),
            $user?->getId(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @throws JiraApiException when Jira limits the rate, which concerns every later call too
     */
    private function rethrowRateLimit(Throwable $throwable): void
    {
        if ($throwable instanceof JiraApiException && 429 === $throwable->getCode()) {
            throw $throwable;
        }
    }
}
