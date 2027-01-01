<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Controller\Tracking\SaveEntryAction;
use App\Dto\EntrySaveDto;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\User;
use App\Event\WorklogNotBooked;
use App\Exception\InvalidBookingRuleException;
use App\Mcp\DecodesActionResponse;
use App\Mcp\ScopeGuard;
use App\Repository\ActivityRepository;
use App\Repository\ProjectRepository;
use App\Service\AgentBooking\BookingRule;
use App\Service\AgentBooking\BookingTransaction;
use App\Service\AgentBooking\HumanShare;
use App\Service\AgentBooking\HumanShareCalculator;
use App\Service\ClockInterface;
use App\Service\DaySummaryService;
use App\Service\EntrySummaryService;
use App\Service\TimeBalanceService;
use App\Service\Tracking\DeferredEntryEvents;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function array_map;
use function ctype_digit;
use function in_array;
use function intdiv;
use function is_array;
use function is_int;
use function ltrim;
use function preg_match;
use function sprintf;
use function strtoupper;
use function trim;

/**
 * MCP tool: log a time entry (ADR-021 Phase 5) — the flagship agent skill.
 *
 * Resolves project/activity by name or id (a coding agent knows names, not the
 * SPA's numeric ids) and synthesises start/end from a duration, then delegates
 * to SaveEntryAction so persistence, Jira worklog sync and day-class recalc are
 * the exact same code path as the web UI.
 */
final readonly class LogTimeTool
{
    use DecodesActionResponse;

    private const string DEFAULT_START = '09:00';
    private const int MINUTES_PER_DAY = 24 * 60;

    public function __construct(
        private ScopeGuard $scopeGuard,
        private EntityManagerInterface $entityManager,
        private SaveEntryAction $saveEntryAction,
        private ProjectRepository $projectRepository,
        private ActivityRepository $activityRepository,
        private ClockInterface $clock,
        private EntrySummaryService $entrySummaryService,
        private TimeBalanceService $timeBalanceService,
        private DaySummaryService $daySummaryService,
        private BookingRule $bookingRule,
        private BookingTransaction $bookingTransaction,
        private HumanShareCalculator $humanShareCalculator,
        private ?DeferredEntryEvents $deferredEntryEvents = null,
    ) {
    }

    /**
     * Log a time entry for the authenticated user. Give the project and activity
     * by name or numeric id (use `list_projects` / `list_activities` to discover
     * them). Provide either `durationMinutes` (start defaults to 09:00) or an
     * explicit `start`+`end`. Date defaults to today.
     *
     * ADR-025 agent attribution: to record an agent session pass
     * `agentWalltimeMinutes` (the agent's wall-clock time) together with
     * `humanMinutes` (the delegated human-effort estimate) and optional
     * `touchpoints`. This dual-writes a source=agent wall-clock entry AND a
     * source=human, estimated entry in one call. The responsible user is the
     * authenticated token owner (never a client-supplied id).
     *
     * ADR-031: while the booking rule of the server is on, `start` or `end` is required
     * with `agentWalltimeMinutes` and the server calculates the human minutes itself.
     *
     * With `end` and without `start`, the agent time starts `agentWalltimeMinutes` before
     * the end. The end comes from the caller and not from the clock of the server, because
     * the server can run in another time zone than the person.
     *
     * @param array{prompts?: int, reviews?: int, interventions?: int}|null $touchpoints
     *
     * @throws ToolCallException on unknown project/activity, missing
     *                           duration/time, or a validation failure
     *
     * @return array<array-key, mixed> the created entry
     */
    #[McpTool(name: 'log_time', description: 'Log a time entry (worklog) for the authenticated user.', annotations: new ToolAnnotations(title: 'Log time', readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true))]
    public function logTime(
        #[Schema(description: 'Project name or numeric id (required). See list_projects.')]
        string $project,
        #[Schema(description: 'Activity name or numeric id (required). See list_activities.')]
        string $activity,
        #[Schema(description: 'Ticket key, e.g. "PROJ-123". Empty if none.')]
        string $ticket = '',
        #[Schema(description: 'Duration in minutes. Provide this or start+end.', minimum: 1)]
        ?int $durationMinutes = null,
        #[Schema(description: 'Start time HH:MM (24h). Defaults to 09:00 when only a duration is given. With agentWalltimeMinutes: when the agent began, and end is not read; leave it out and pass end to have it calculated.')]
        ?string $start = null,
        #[Schema(description: 'End time HH:MM (24h). Required if start is given without a duration. With agentWalltimeMinutes and without start: the local time of the person now, from your own clock; the start is calculated from it.')]
        ?string $end = null,
        #[Schema(description: 'Entry date YYYY-MM-DD. Defaults to today by the clock of the server, which can run in another time zone: pass the local date of the person for a booking around midnight.')]
        ?string $date = null,
        #[Schema(description: 'What was done.')]
        string $description = '',
        #[Schema(description: 'Agent wall-clock minutes: writes an agent entry with a delegated human entry (ADR-025). While the booking rule of the server is on, several agent entries can share one human entry (ADR-031).', minimum: 1)]
        ?int $agentWalltimeMinutes = null,
        #[Schema(description: 'Delegated human-effort minutes. Required with agentWalltimeMinutes while the booking rule of the server is off; while it is on, the server calculates them and ignores this value.', minimum: 1)]
        ?int $humanMinutes = null,
        #[Schema(description: 'Agent interaction counts, e.g. {"prompts":7,"reviews":2,"interventions":1}.')]
        ?array $touchpoints = null,
    ): array {
        $user = $this->scopeGuard->requireScope('entries:write');

        $projectEntity = $this->resolveProject($project);
        $activityEntity = $this->resolveActivity($activity);
        $customer = $projectEntity->getCustomer();

        if (null !== $agentWalltimeMinutes) {
            $write = $this->isBookingRuleOn() ? $this->bookByRule(...) : $this->dualWrite(...);

            return $write(
                $user,
                $projectEntity,
                $activityEntity,
                $customer,
                $date ?? $this->clock->now()->format('Y-m-d'),
                strtoupper(trim($ticket)),
                $description,
                $agentWalltimeMinutes,
                $humanMinutes,
                $touchpoints,
                $this->startOfAgentWork($start, $end, $agentWalltimeMinutes),
            );
        }

        [$startTime, $endTime] = $this->resolveTimes($start, $end, $durationMinutes);

        $dto = new EntrySaveDto(
            date: $date ?? $this->clock->now()->format('Y-m-d'),
            start: $startTime,
            end: $endTime,
            ticket: strtoupper(trim($ticket)),
            description: $description,
            project_id: $projectEntity->getId(),
            customer_id: $customer?->getId(),
            activity_id: $activityEntity->getId(),
        );

        $body = $this->persistEntry($dto, $user);

        $result = [] === $body ? ['success' => true] : $body;

        // Return the same context the user sees in the UI after a booking: the
        // ticket's per-scope totals ("Info" popup), the booked day so far (so
        // out-of-band bookings are visible without a second call), and the
        // running time balance with any warnings the agent should surface.
        $entryId = $this->createdEntryId($body);
        if (null !== $entryId) {
            $result['ticket_info'] = $this->entrySummaryService->forEntry($entryId, (int) $user->getId())?->jsonSerialize();
        }
        $result['day'] = $this->daySummaryService->forUser($user, $dto->date)->jsonSerialize();
        $result['balance'] = $this->timeBalanceService->forUser($user)->jsonSerialize();

        return $result;
    }

    /**
     * ADR-025: under its PAT the agent records BOTH its wall-clock time
     * (source=agent) and the delegated human-effort estimate (source=human,
     * estimated). SaveEntryAction derives the responsible user from the token
     * owner and honours source/estimated/touchpoints in the API-token channel,
     * so NO responsible id is passed here (that would be an IDOR). Both writes
     * happen in this one tool call so the pair is atomic to the agent.
     *
     * @param array{prompts?: int, reviews?: int, interventions?: int}|null $touchpoints
     *
     * @throws ToolCallException when humanMinutes is missing or a write fails
     *
     * @return array<array-key, mixed>
     */
    private function dualWrite(
        User $user,
        Project $projectEntity,
        Activity $activityEntity,
        ?Customer $customer,
        string $date,
        string $ticket,
        string $description,
        int $agentWalltimeMinutes,
        ?int $humanMinutes,
        ?array $touchpoints,
        ?string $start,
    ): array {
        $this->assertPositiveWalltime($agentWalltimeMinutes);

        if (null === $humanMinutes || $humanMinutes <= 0) {
            throw new ToolCallException('Provide humanMinutes (a positive delegated human-effort estimate) together with agentWalltimeMinutes.');
        }

        // Both writes go through SaveEntryAction, which flushes internally. Wrap the
        // pair in one transaction so a second-write failure rolls the first back —
        // never leaving an orphan agent entry committed without its human estimate.
        // The entry events (the Jira push) wait for the commit (#1110): a push inside the
        // transaction would send a worklog create before its outbox row is committed.
        $transaction = fn (): mixed => $this->entityManager->wrapInTransaction(function () use (
            $user,
            $projectEntity,
            $activityEntity,
            $customer,
            $date,
            $ticket,
            $description,
            $agentWalltimeMinutes,
            $humanMinutes,
            $touchpoints,
            $start,
        ): array {
            $agentBody = $this->persistEntry($this->agentWork($projectEntity, $activityEntity, $customer, $date, $ticket, $description, $agentWalltimeMinutes, $start), $user);

            [$humanStart, $humanEnd] = $this->resolveTimes($start, null, $humanMinutes);
            $humanBody = $this->persistEntry(new EntrySaveDto(
                date: $date,
                start: $humanStart,
                end: $humanEnd,
                ticket: $ticket,
                description: $description,
                project_id: $projectEntity->getId(),
                customer_id: $customer?->getId(),
                activity_id: $activityEntity->getId(),
                source: 'human',
                estimated: true,
                touchpoints: $touchpoints,
            ), $user);

            // ADR-025 pair link, inside the same transaction: without both ids the
            // pair cannot be linked, so fail and roll both writes back.
            $agentEntry = $this->loadCreatedEntry($agentBody);
            $humanEntry = $this->loadCreatedEntry($humanBody);
            $agentEntry->pairWith($humanEntry);
            $this->entityManager->flush();

            return ['agent' => $agentBody, 'human' => $humanBody];
        });
        $writes = $this->deferredEntryEvents instanceof DeferredEntryEvents ? $this->deferredEntryEvents->collect($transaction) : $transaction();

        /** @var array{agent: array<array-key, mixed>, human: array<array-key, mixed>} $writes */
        return $this->pairAnswer($writes['agent'], $writes['human'], $user, $date);
    }

    /**
     * ADR-031: the agent entry is written as in dualWrite(); the human entry is the one its
     * bookings on this ticket and window share, with the minutes the rule gives.
     *
     * @param array{prompts?: int, reviews?: int, interventions?: int}|null $touchpoints
     *
     * @throws ToolCallException when start is missing or a write fails
     *
     * @return array<array-key, mixed>
     */
    private function bookByRule(
        User $user,
        Project $projectEntity,
        Activity $activityEntity,
        ?Customer $customer,
        string $date,
        string $ticket,
        string $description,
        int $agentWalltimeMinutes,
        ?int $humanMinutes,
        ?array $touchpoints,
        ?string $start,
    ): array {
        $this->assertPositiveWalltime($agentWalltimeMinutes);

        if (null === $start || '' === trim($start)) {
            throw new ToolCallException('Provide start (HH:MM, when the agent began) or end (HH:MM, the local time of the person now) together with agentWalltimeMinutes: this server joins the bookings of a ticket by their start.');
        }

        $agentWork = $this->agentWork($projectEntity, $activityEntity, $customer, $date, $ticket, $description, $agentWalltimeMinutes, $start);
        try {
            [$agentBody, $humanBody, $share, $user] = $this->bookingTransaction->run((int) $user->getId(), function (User $user) use ($agentWork, $touchpoints): array {
                $agentBody = $this->persistEntry($agentWork, $user);
                $agentEntry = $this->loadCreatedEntry($agentBody);
                $share = $this->humanShareCalculator->forAgentEntry($agentEntry, $touchpoints);
                $humanBody = $this->persistEntry($share->entry, $user);
                $humanEntry = $this->loadCreatedEntry($humanBody);
                $agentEntry->joinUnitOf($humanEntry);
                $humanEntry->setRuleVersion($humanEntry->getVersion());

                return [$agentBody, $humanBody, $share, $user];
            });
        } catch (Throwable $throwable) {
            if ($throwable instanceof RetryableException || BookingTransaction::isLostRace($throwable)) {
                throw new ToolCallException('Nothing was booked: other changes of the same entries were faster. Send the booking again.', 0, $throwable);
            }

            throw $throwable;
        }

        $answer = $this->pairAnswer($agentBody, $humanBody, $user, $date);
        $answer['booking_rule'] = $this->ruleAnswer($share, $this->createdEntryId($humanBody), $humanMinutes);

        return $answer;
    }

    /**
     * What the rule made of the booking, for the agent to pass on.
     *
     * @return array<string, bool|int|string|null>
     */
    private function ruleAnswer(HumanShare $share, ?int $humanEntryId, ?int $ignoredHumanMinutes): array
    {
        $rule = $this->bookingRule->describe();
        $entry = match (true) {
            null !== $share->joinedWith => sprintf('joined with entry %d', $share->joinedWith),
            $share->dayIsClosed => sprintf('new entry %d, because the entries of a day before yesterday stay as they are', (int) $humanEntryId),
            default => sprintf('new entry %d', (int) $humanEntryId),
        };

        return [
            'rule' => $rule,
            'human_minutes' => $share->humanMinutes,
            'agent_minutes' => $share->agentMinutes,
            'joined_with' => $share->joinedWith,
            ...(null !== $ignoredHumanMinutes ? ['ignored_human_minutes' => $ignoredHumanMinutes] : []),
            'text_shortened' => $share->textShortened,
            'message' => sprintf('%s, human share %d minutes, rule: %s', $entry, $share->humanMinutes, $rule)
                . ($share->textShortened ? sprintf('. The texts did not fit: write one text of at most %d characters for entry %d with update_entry', Entry::DESCRIPTION_MAX_LENGTH, (int) $humanEntryId) : ''),
        ];
    }

    /**
     * @throws ToolCallException when a setting of the rule is wrong
     */
    private function isBookingRuleOn(): bool
    {
        try {
            return $this->bookingRule->isOn();
        } catch (InvalidBookingRuleException $exception) {
            throw new ToolCallException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Rejects a non-positive duration up front with a clear message, rather than
     * letting it fall through to a confusing downstream error.
     *
     * @throws ToolCallException
     */
    private function assertPositiveWalltime(int $agentWalltimeMinutes): void
    {
        if ($agentWalltimeMinutes <= 0) {
            throw new ToolCallException('agentWalltimeMinutes must be a positive number of minutes.');
        }
    }

    /**
     * The start as given, or calculated from the end when only the end is given.
     *
     * @throws ToolCallException when the end is malformed or the start would lie on the day before
     */
    private function startOfAgentWork(?string $start, ?string $end, int $agentWalltimeMinutes): ?string
    {
        if ('' !== trim($start ?? '') || '' === trim($end ?? '')) {
            return $start;
        }

        $this->assertPositiveWalltime($agentWalltimeMinutes);
        $startMinutes = $this->minutesOfDay($end, 'end') - $agentWalltimeMinutes;
        if ($startMinutes < 0) {
            throw new ToolCallException('The work began before 00:00. Book the two days one by one, each with its own date and the minutes of that day.');
        }

        return sprintf('%02d:%02d', intdiv($startMinutes, 60), $startMinutes % 60);
    }

    /**
     * @throws ToolCallException when the times are malformed or overrun the day
     */
    private function agentWork(Project $project, Activity $activity, ?Customer $customer, string $date, string $ticket, string $description, int $minutes, ?string $start): EntrySaveDto
    {
        [$agentStart, $agentEnd] = $this->resolveTimes($start, null, $minutes);

        return new EntrySaveDto(
            date: $date,
            start: $agentStart,
            end: $agentEnd,
            ticket: $ticket,
            description: $description,
            project_id: $project->getId(),
            customer_id: $customer?->getId(),
            activity_id: $activity->getId(),
            source: 'agent',
            estimated: false,
        );
    }

    /**
     * @param array<array-key, mixed> $agentBody the decoded SaveEntryAction response of the agent entry
     * @param array<array-key, mixed> $humanBody the decoded SaveEntryAction response of the human entry
     *
     * @return array<array-key, mixed>
     */
    private function pairAnswer(array $agentBody, array $humanBody, User $user, string $date): array
    {
        $result = [
            'agent' => [] === $agentBody ? ['success' => true] : $agentBody,
            'human' => [] === $humanBody ? ['success' => true] : $humanBody,
        ];

        // The delegated human entry is the labour stream the agent reads back.
        $humanEntryId = $this->createdEntryId($humanBody);
        if (null !== $humanEntryId) {
            $result['ticket_info'] = $this->entrySummaryService->forEntry($humanEntryId, (int) $user->getId())?->jsonSerialize();
        }

        // A Jira that refused the token while the held-back events pushed the pair (#911).
        $needingAuthorization = $this->deferredEntryEvents?->ticketSystemsNeedingAuthorization() ?? [];
        if ([] !== $needingAuthorization) {
            $result['jiraAuthorization'] = $this->saveEntryAction->jiraAuthorizationLinks($needingAuthorization);
        }

        // The worklogs a ticket system did not take (#1251), as in a save response.
        $notBooked = $this->deferredEntryEvents?->worklogsNotBooked() ?? [];
        if ([] !== $notBooked) {
            $result['worklogNotBooked'] = array_map(static fn (WorklogNotBooked $worklogNotBooked): array => $worklogNotBooked->toArray(), $notBooked);
        }

        $result['day'] = $this->daySummaryService->forUser($user, $date)->jsonSerialize();
        $result['balance'] = $this->timeBalanceService->forUser($user)->jsonSerialize();

        return $result;
    }

    /**
     * Delegate one entry to SaveEntryAction, decoding its response (and raising
     * a tool error on a 4xx/5xx).
     *
     * @throws ToolCallException       on a validation/persistence failure
     * @throws OptimisticLockException when the stored entry has another version than the save names
     *
     * @return array<array-key, mixed>
     */
    private function persistEntry(EntrySaveDto $dto, User $user): array
    {
        $response = ($this->saveEntryAction)($dto, $user);
        $body = $this->decodeBody($response);

        if (null !== $dto->version && in_array($response->getStatusCode(), [Response::HTTP_CONFLICT, Response::HTTP_NOT_FOUND], true)) {
            throw new OptimisticLockException($this->errorMessage($body, 'The entry changed meanwhile.'), null);
        }

        if ($response->getStatusCode() >= Response::HTTP_BAD_REQUEST) {
            throw new ToolCallException($this->errorMessage($body, 'Failed to save the time entry.'));
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $body the decoded SaveEntryAction response
     *
     * @throws ToolCallException when the response carries no id of a stored entry
     */
    private function loadCreatedEntry(array $body): Entry
    {
        $entryId = $this->createdEntryId($body);
        $entry = null !== $entryId ? $this->entityManager->find(Entry::class, $entryId) : null;
        if (!$entry instanceof Entry) {
            throw new ToolCallException('Failed to link the agent and human entries.');
        }

        return $entry;
    }

    /**
     * @param array<array-key, mixed> $body the decoded SaveEntryAction response
     */
    private function createdEntryId(array $body): ?int
    {
        $result = $body['result'] ?? null;
        if (!is_array($result)) {
            return null;
        }

        return is_int($result['id'] ?? null) ? $result['id'] : null;
    }

    /**
     * @throws ToolCallException when the project cannot be resolved
     */
    private function resolveProject(string $projectInput): Project
    {
        $projectInput = trim($projectInput);
        $project = ctype_digit(ltrim($projectInput, '-'))
            ? $this->projectRepository->find((int) $projectInput)
            : $this->projectRepository->findOneBy(['name' => $projectInput]);

        if (!$project instanceof Project) {
            throw new ToolCallException(sprintf('Unknown project "%s" — use list_projects to see valid names/ids.', $projectInput));
        }

        return $project;
    }

    /**
     * @throws ToolCallException when the activity cannot be resolved
     */
    private function resolveActivity(string $activityInput): Activity
    {
        $activityInput = trim($activityInput);
        $activity = ctype_digit(ltrim($activityInput, '-'))
            ? $this->activityRepository->find((int) $activityInput)
            : $this->activityRepository->findOneBy(['name' => $activityInput]);

        if (!$activity instanceof Activity) {
            throw new ToolCallException(sprintf('Unknown activity "%s" — use list_activities to see valid names/ids.', $activityInput));
        }

        return $activity;
    }

    /**
     * Normalise the caller's time inputs into concrete start/end clock strings:
     * either an explicit start+end, or a duration (start defaults to 09:00).
     * Uses plain minute arithmetic so a malformed time is a clear tool error
     * rather than a DateMalformedStringException, and a duration that would run
     * past midnight is rejected up front instead of silently wrapping the clock.
     *
     * @throws ToolCallException when neither a duration nor start+end is given,
     *                           the start is malformed, or the duration overruns
     *                           the day
     *
     * @return array{0: string, 1: string} [start "H:i", end "H:i"]
     */
    private function resolveTimes(?string $start, ?string $end, ?int $durationMinutes): array
    {
        if (null !== $start && null !== $end) {
            return [trim($start), trim($end)];
        }

        if (null !== $durationMinutes && $durationMinutes > 0) {
            $startTime = null !== $start ? trim($start) : self::DEFAULT_START;
            $endMinutes = $this->minutesOfDay($startTime) + $durationMinutes;

            if ($endMinutes >= self::MINUTES_PER_DAY) {
                throw new ToolCallException('The duration runs past midnight from the given start; pass explicit start and end, or split it across days.');
            }

            return [$startTime, sprintf('%02d:%02d', intdiv($endMinutes, 60), $endMinutes % 60)];
        }

        throw new ToolCallException('Provide either durationMinutes, or both start and end.');
    }

    /**
     * @throws ToolCallException when $time is not a valid HH:MM[:SS] clock value
     */
    private function minutesOfDay(string $time, string $name = 'start'): int
    {
        if (1 !== preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($time), $matches)) {
            throw new ToolCallException(sprintf('Invalid %s time "%s"; use HH:MM.', $name, $time));
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        if ($hours > 23 || $minutes > 59) {
            throw new ToolCallException(sprintf('Invalid %s time "%s"; use HH:MM.', $name, $time));
        }

        return ($hours * 60) + $minutes;
    }
}
