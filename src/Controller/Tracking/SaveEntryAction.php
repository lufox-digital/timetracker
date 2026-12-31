<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Tracking;

use App\Dto\EntrySaveDto;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Event\EntryEvent;
use App\Event\WorklogNotBooked;
use App\Event\WorklogNotices;
use App\Exception\InvalidBookingRuleException;
use App\Exception\SaveRefusedException;
use App\Model\JsonResponse;
use App\Model\Response;
use App\Repository\ActivityRepository;
use App\Repository\CustomerRepository;
use App\Repository\EntryRepository;
use App\Repository\ProjectRepository;
use App\Response\Error;
use App\Security\ApiToken\ApiAccessToken;
use App\Security\ApiToken\RequireScope;
use App\Service\AgentBooking\AgentUnits;
use App\Service\AgentBooking\BookingRule;
use App\Service\AgentBooking\BookingTransaction;
use App\Service\AgentBooking\TokenLimits;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Service\Tracking\DeferredEntryEvents;
use App\Service\Tracking\EntryContent;
use App\Service\Util\TicketService;
use BadMethodCallException;
use DateTime;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Throwable;

use function array_diff;
use function array_map;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function sprintf;

final class SaveEntryAction extends BaseTrackingController
{
    /** Seconds that a save waits for all its requests to Jira (docs/worklog-create-outbox.md, "Time limits of a save"). */
    public const int JIRA_SECONDS = 20;

    /** The fields the remap of a mirrored project rewrites. */
    private const array REMAPPED_TICKET = ['ticket', 'internalJiraTicketOriginalKey'];

    private ?EventDispatcherInterface $eventDispatcher = null;

    private ?DeferredEntryEvents $deferredEntryEvents = null;

    private JiraRequestDeadline $jiraRequestDeadline;

    private BookingTransaction $bookingTransaction;

    private BookingRule $bookingRule;

    private AgentUnits $agentUnits;

    private TokenLimits $tokenLimits;

    private TicketService $ticketService;

    private TokenStorageInterface $tokenStorage;

    private ValidatorInterface $validator;

    #[Required]
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    #[Required]
    public function setDeferredEntryEvents(DeferredEntryEvents $deferredEntryEvents): void
    {
        $this->deferredEntryEvents = $deferredEntryEvents;
    }

    #[Required]
    public function setJiraRequestDeadline(JiraRequestDeadline $jiraRequestDeadline): void
    {
        $this->jiraRequestDeadline = $jiraRequestDeadline;
    }

    #[Required]
    public function setBookingTransaction(BookingTransaction $bookingTransaction): void
    {
        $this->bookingTransaction = $bookingTransaction;
    }

    #[Required]
    public function setBookingRule(BookingRule $bookingRule): void
    {
        $this->bookingRule = $bookingRule;
    }

    #[Required]
    public function setAgentUnits(AgentUnits $agentUnits): void
    {
        $this->agentUnits = $agentUnits;
    }

    #[Required]
    public function setTokenLimits(TokenLimits $tokenLimits): void
    {
        $this->tokenLimits = $tokenLimits;
    }

    #[Required]
    public function setValidator(ValidatorInterface $validator): void
    {
        $this->validator = $validator;
    }

    #[Required]
    public function setTicketService(TicketService $ticketService): void
    {
        $this->ticketService = $ticketService;
    }

    #[Required]
    public function setTokenStorage(TokenStorageInterface $tokenStorage): void
    {
        $this->tokenStorage = $tokenStorage;
    }

    /**
     * @throws BadRequestException
     * @throws BadMethodCallException
     * @throws InvalidArgumentException
     */
    #[RequireScope('entries:write')]
    #[Route(path: '/tracking/save', name: 'timetracking_save_attr', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        #[MapRequestPayload]
        EntrySaveDto $entrySaveDto,
        #[CurrentUser]
        User $user,
    ): Response|JsonResponse|Error {
        $this->jiraRequestDeadline->start(self::JIRA_SECONDS);

        // #[MapRequestPayload] validates only during HTTP argument resolution;
        // direct invocations (MCP LogTimeTool, EntryUpdateService) bypass it, so
        // the constraints must be enforced here too — otherwise an invalid value
        // (e.g. an over-long description, #586) only explodes at flush and gets
        // flattened into the generic "Could not save the entry" 500.
        $violations = $this->validator->validate($entrySaveDto);
        if (count($violations) > 0) {
            return new Error((string) $violations->get(0)->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $stored = $this->findExistingEntry($entrySaveDto->id);
        try {
            if ($stored?->getUnitEntry() instanceof Entry && !$this->bookingTransaction->isRunning() && $this->bookingRule->isOn()) {
                return $this->saveInUnit($entrySaveDto, $user, $entrySaveDto->version ?? $stored->getVersion());
            }

            $saved = $this->save($entrySaveDto, $user, $entrySaveDto->version, false);
        } catch (InvalidBookingRuleException $exception) {
            return new Error($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return is_array($saved) ? $this->buildEntryResponse($saved['entry'], $entrySaveDto, $saved['notices']) : $saved;
    }

    /**
     * Saves an entry of a unit while the booking rule is on (ADR-031): alone among the bookings of
     * the person, and in one transaction with what the save changes in the other entries of the unit.
     *
     * @param int $expectedVersion the version the client edited, or the one it was read with
     *
     * @throws InvalidBookingRuleException
     */
    private function saveInUnit(EntrySaveDto $entrySaveDto, User $user, int $expectedVersion): Response|JsonResponse|Error
    {
        try {
            $entry = $this->bookingTransaction->run((int) $user->getId(), function (User $user) use ($entrySaveDto, $expectedVersion): Entry {
                $saved = $this->save($entrySaveDto, $user, $expectedVersion, true);

                return is_array($saved) ? $saved['entry'] : throw new SaveRefusedException($saved);
            });
        } catch (SaveRefusedException $saveRefusedException) {
            return $saveRefusedException->response;
        } catch (Throwable $throwable) {
            return $this->saveFailure($throwable);
        }

        return $this->buildEntryResponse($entry, $entrySaveDto, new WorklogNotices(
            $this->deferredEntryEvents?->ticketSystemsNeedingAuthorization() ?? [],
            $this->deferredEntryEvents?->worklogsNotBooked() ?? [],
        ));
    }

    /**
     * @param int|null $expectedVersion the version the entry must have; null for no check
     * @param bool     $inUnit          whether the other entries of the unit follow the change
     *
     * @throws InvalidBookingRuleException when the rule decides about the save and a setting is wrong
     *
     * @return array{entry: Entry, notices: WorklogNotices}|Response|JsonResponse|Error the saved entry and what to tell
     *                                                                                  about its worklog, or the refusal
     */
    private function save(EntrySaveDto $entrySaveDto, User $user, ?int $expectedVersion, bool $inUnit): array|Response|JsonResponse|Error
    {
        $customer = $this->resolveCustomer($entrySaveDto->getCustomerId());
        if (!$customer instanceof Customer) {
            return $customer;
        }

        $project = $this->resolveProject($entrySaveDto->getProjectId());
        if (!$project instanceof Project) {
            return $project;
        }

        $activity = $this->resolveActivity($entrySaveDto->getActivityId());
        if (!$activity instanceof Activity) {
            return $activity;
        }

        // v4 parity: tickets are stored upper-cased and trimmed
        $ticket = strtoupper(trim($entrySaveDto->ticket));

        // Should we check if the ticket belongs to the project
        $ticketError = $this->validateTicket($project, $ticket);
        if ($ticketError instanceof Error) {
            return $ticketError;
        }

        $entry = $this->findExistingEntry($entrySaveDto->id);

        $accessError = $this->accessError($entry, $user, $entrySaveDto);
        if ($accessError instanceof Error) {
            return $accessError;
        }

        $isNewEntry = !$entry instanceof Entry;
        if (!$entry instanceof Entry) {
            $entry = new Entry();
        }

        // pre-mutation snapshot for the event subscriber (worklog cleanup on
        // ticket changes) and the day-class recalculation of a moved entry
        $previousEntry = $isNewEntry ? null : clone $entry;

        $mismatchError = $this->validateProjectCustomerPair($previousEntry, $customer, $project);
        if ($mismatchError instanceof Error) {
            return $mismatchError;
        }

        $populateError = $this->populateEntry($entry, $entrySaveDto, $user, $customer, $project, $activity, $ticket);
        if ($populateError instanceof Error) {
            return $populateError;
        }

        $inactiveProjectError = $this->validateProjectActive($previousEntry, $project);
        if ($inactiveProjectError instanceof Error) {
            return $inactiveProjectError;
        }

        $missingTicketError = $this->validateTicketNeed($previousEntry, $user, $activity, $ticket);
        if ($missingTicketError instanceof Error) {
            return $missingTicketError;
        }

        $durationError = $entrySaveDto->keepsDuration ? null : $this->calculateDuration($entry);
        if ($durationError instanceof Error) {
            return $durationError;
        }

        $notices = $this->storeOrFail($entry, $previousEntry, $user, $expectedVersion, $inUnit);

        return $notices instanceof Error ? $notices : ['entry' => $entry, 'notices' => $notices];
    }

    /**
     * @throws InvalidBookingRuleException
     *
     * @return WorklogNotices|Error as store(), with an Error for everything that failed
     */
    private function storeOrFail(Entry $entry, ?Entry $previousEntry, User $user, ?int $expectedVersion, bool $inUnit): WorklogNotices|Error
    {
        try {
            return $this->store($entry, $previousEntry, $user, $expectedVersion, $inUnit);
        } catch (InvalidBookingRuleException $invalidBookingRuleException) {
            throw $invalidBookingRuleException;
        } catch (Throwable $throwable) {
            // A booking under the rule runs its whole transaction again (ADR-031).
            if ($this->bookingTransaction->repeatsAfter($throwable)) {
                throw $throwable;
            }

            return $this->saveFailure($throwable);
        }
    }

    private function saveFailure(Throwable $throwable): Error
    {
        // Log the detail server-side; never leak a raw exception message (which
        // can carry SQL, paths or internals) into the user-facing API response.
        $this->logger->error('Failed to save a work-log entry.', [
            'error_type' => $throwable::class,
            'error' => $throwable->getMessage(),
        ]);

        return new Error($this->translate('Could not save the entry. Please try again.'), Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    /**
     * The project must be global or belong to the customer (#1103). Only a new
     * entry or a changed pair is checked, so an existing entry that KEEPS a
     * stored pair (legacy data, or a project moved to another customer later)
     * can still be edited, like the inactive-project rule.
     */
    private function validateProjectCustomerPair(?Entry $previousEntry, Customer $customer, Project $project): ?Error
    {
        $pairChanged = !$previousEntry instanceof Entry
            || $previousEntry->getCustomerId() !== $customer->getId()
            || $previousEntry->getProjectId() !== $project->getId();

        return $pairChanged ? $this->projectCustomerMismatch($customer, $project) : null;
    }

    /**
     * Only block an inactive project when it is newly assigned or changed — an
     * existing entry that KEEPS its (since-deactivated) project must still save,
     * so editing its other fields (start/end/description) never fails. The UI
     * also hides inactive projects from the picker, so a fresh pick is active.
     */
    private function validateProjectActive(?Entry $previousEntry, Project $project): ?Error
    {
        $projectChanged = !$previousEntry instanceof Entry || $previousEntry->getProjectId() !== $project->getId();
        if ($projectChanged && !$project->getActive()) {
            return new Error($this->translate('Project is no longer active.'), Response::HTTP_BAD_REQUEST);
        }

        return null;
    }

    /**
     * A developer books an activity that needs a ticket with one (#1206); the other
     * user types may leave it out. An existing entry that has none and keeps its
     * activity still saves, like the inactive-project rule.
     */
    private function validateTicketNeed(?Entry $previousEntry, User $user, Activity $activity, string $ticket): ?Error
    {
        if (!$user->getType()->isDev() || !$activity->getNeedsTicket() || !$this->isNoTicket($ticket)) {
            return null;
        }

        if ($previousEntry instanceof Entry
            && $previousEntry->getActivityId() === $activity->getId()
            && $this->isNoTicket($previousEntry->getTicket())
        ) {
            return null;
        }

        return new Error(
            $this->translate('For the activity "%activity%" you must specify a ticket.', ['%activity%' => $activity->getName()]),
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    private function isNoTicket(string $ticket): bool
    {
        return '' === $ticket || '0' === $ticket;
    }

    private function resolveCustomer(?int $customerId): Customer|JsonResponse|Error
    {
        if (null === $customerId) {
            return new JsonResponse(['error' => 'Customer ID is required'], Response::HTTP_BAD_REQUEST);
        }

        $customerRepo = $this->managerRegistry->getRepository(Customer::class);
        assert($customerRepo instanceof CustomerRepository);

        $customer = $customerRepo->findOneById($customerId);

        if (!$customer instanceof Customer) {
            return new Error($this->translate('Given customer does not exist.'), Response::HTTP_BAD_REQUEST);
        }

        return $customer;
    }

    private function resolveProject(?int $projectId): Project|JsonResponse|Error
    {
        if (null === $projectId) {
            return new JsonResponse(['error' => 'Project ID is required'], Response::HTTP_BAD_REQUEST);
        }

        $projectRepo = $this->managerRegistry->getRepository(Project::class);
        assert($projectRepo instanceof ProjectRepository);

        $project = $projectRepo->findOneById($projectId);

        if (!$project instanceof Project) {
            return new Error($this->translate('Given project does not exist.'), Response::HTTP_BAD_REQUEST);
        }

        return $project;
    }

    private function resolveActivity(?int $activityId): Activity|JsonResponse|Error
    {
        if (null === $activityId) {
            return new JsonResponse(['error' => 'Activity ID is required'], Response::HTTP_BAD_REQUEST);
        }

        $activityRepo = $this->managerRegistry->getRepository(Activity::class);
        assert($activityRepo instanceof ActivityRepository);

        $activity = $activityRepo->findOneById($activityId);

        if (!$activity instanceof Activity) {
            return new Error($this->translate('Given activity does not exist.'), Response::HTTP_BAD_REQUEST);
        }

        return $activity;
    }

    private function validateTicket(Project $project, string $ticket): ?Error
    {
        if ($this->isNoTicket($ticket)) {
            return null;
        }

        return $this->validateTicketPrefix($project, $ticket);
    }

    private function findExistingEntry(?int $entryId): ?Entry
    {
        if (null === $entryId) {
            return null;
        }

        $entryRepo = $this->managerRegistry->getRepository(Entry::class);
        assert($entryRepo instanceof EntryRepository);

        return $entryRepo->findOneById($entryId);
    }

    /**
     * Refuses a save of an entry someone else owns, or of one that changed
     * since the client loaded it (#1118).
     */
    private function accessError(?Entry $entry, User $user, EntrySaveDto $entrySaveDto): ?Error
    {
        // A save naming an entry deleted elsewhere must not come back as a new
        // entry built from the stale draft. A row not saved yet sends no id, or 0.
        if (!$entry instanceof Entry) {
            return ($entrySaveDto->id ?? 0) > 0 ? $this->deletedError() : null;
        }

        // Check if someone else already owns the entry
        if ($entry->getUserId() !== $user->getId()) {
            return new Error($this->translate('Entry is already owned by a different user.'), Response::HTTP_BAD_REQUEST);
        }

        return null;
    }

    /**
     * Optimistic locking (#1118): the client edited a version that is no longer
     * stored. When the payload equals the stored content (the client resends an
     * edit whose answer it lost after the commit), the stored row is the answer,
     * once the steps after that commit ran again; any other payload must not
     * overwrite the newer content.
     */
    private function isStoredContent(Entry $entry): bool
    {
        $entityManager = $this->managerRegistry->getManager();
        assert($entityManager instanceof EntityManagerInterface);
        $changed = EntryContent::changedFields($entityManager, $entry);
        if ([] === $changed) {
            return true;
        }

        return [] === array_diff($changed, self::REMAPPED_TICKET) && $this->keepRemappedTicket($entityManager, $entry);
    }

    /**
     * The remap of a mirrored project stored the internal ticket and keeps the key
     * the user typed as the original. A resend of that save still names the typed
     * key: it is the stored content, and the entry keeps the remap.
     */
    private function keepRemappedTicket(EntityManagerInterface $entityManager, Entry $entry): bool
    {
        $loaded = $entityManager->getUnitOfWork()->getOriginalEntityData($entry);
        $originalKey = $loaded['internalJiraTicketOriginalKey'] ?? null;
        $ticket = $loaded['ticket'] ?? null;
        if (!is_string($originalKey) || '' === $originalKey || !is_string($ticket)
            || $entry->getTicket() !== $originalKey
            || !in_array($entry->getInternalJiraTicketOriginalKey(), [null, $originalKey], true)
        ) {
            return false;
        }

        $entry->setTicket($ticket);
        $entry->setInternalJiraTicketOriginalKey($originalKey);

        return true;
    }

    private function deletedError(): Error
    {
        return new Error($this->translate('This entry no longer exists. Reload the list to see the saved entries.'), Response::HTTP_NOT_FOUND);
    }

    /** The refusal of a save of a row that is gone, or no longer at the version it names. */
    private function versionError(?int $storedVersion, ?int $expectedVersion): ?Error
    {
        if (null === $storedVersion) {
            return $this->deletedError();
        }

        return $storedVersion !== $expectedVersion ? $this->conflictError() : null;
    }

    private function conflictError(): Error
    {
        return new Error($this->translate('This entry was changed since you loaded it. Reset the row to load the saved version.'), Response::HTTP_CONFLICT);
    }

    /**
     * The version stored now; null when the row is gone. Read under a row lock,
     * it holds until the transaction ends: a concurrent save of the same entry
     * waits there and then reads the version this one wrote.
     */
    private function storedVersion(Connection $connection, int $entryId, bool $lock): ?int
    {
        $query = $connection->createQueryBuilder()
            ->select('version')
            ->from('entries')
            ->where('id = :id')
            ->setParameter('id', $entryId);
        if ($lock) {
            $query->forUpdate();
        }

        $version = $query->fetchOne();

        return is_numeric($version) ? (int) $version : null;
    }

    /**
     * Applies the request data to the entry; returns an error for invalid date/time formats.
     */
    private function populateEntry(
        Entry $entry,
        EntrySaveDto $entrySaveDto,
        User $user,
        Customer $customer,
        Project $project,
        Activity $activity,
        string $ticket,
    ): ?Error {
        $entry->setUser($user);
        $entry->setCustomer($customer);
        $entry->setProject($project);
        $entry->setActivity($activity);

        // SECURITY (ADR-025 §4): agent attribution is trusted ONLY in the API-token
        // channel. In it the agent logs BOTH streams (source=agent walltime AND the
        // delegated source=human estimate), so `estimated`/`touchpoints`/`source` are
        // honoured for either source there, and the token owner is the responsible user.
        // A session request is ALWAYS a plain human self-log — body source/estimated
        // ignored, so a person cannot mark work agent and drop it from attendance/ArbZG.
        // The responsible user is the token owner, never a client-supplied id (IDOR).
        // Editing an EXISTING agent entry in a session keeps its attribution: the
        // person may correct times or text, but the save must not silently turn
        // machine time into human labour that counts towards attendance (ADR-025
        // §4 exception, §3; attendance reads human time only, §5).
        $isAgentChannel = $this->isAgentChannel();
        $isExistingEntry = null !== $entry->getId();
        $isSessionEditOfAgentEntry = !$isAgentChannel
            && $isExistingEntry
            && EntrySource::AGENT === $entry->getSource();
        if ($isAgentChannel) {
            // An update that omits the attribution (a partial or older token client)
            // keeps the stored values instead of defaulting to a plain human entry.
            $source = EntrySource::tryFrom((string) $entrySaveDto->source)
                ?? ($isExistingEntry ? $entry->getSource() : EntrySource::HUMAN);
            $estimated = $entrySaveDto->estimated ?? ($isExistingEntry && $entry->isEstimated());
            $touchpoints = $entrySaveDto->touchpoints ?? ($isExistingEntry ? $entry->getTouchpoints() : null);
            $entry->setSource($source)
                ->setLoggedBy($user)
                ->setResponsibleUser($user)
                ->setEstimated($estimated)
                ->setTouchpoints($touchpoints);
        } elseif (!$isSessionEditOfAgentEntry) {
            $entry->setSource(EntrySource::HUMAN)
                ->setLoggedBy($user)
                ->setEstimated(false)
                ->setTouchpoints(null);
        }

        // Use DTO methods for date/time parsing (supports multiple formats)
        $dateError = $this->applyDay($entry, $entrySaveDto)
            ?? $this->applyStart($entry, $entrySaveDto)
            ?? $this->applyEnd($entry, $entrySaveDto);
        if ($dateError instanceof Error) {
            return $dateError;
        }

        // Always reflect the submitted state so clearing a description or ticket
        // inline actually persists. The grid POSTs the whole record
        // (savePayload), sending '' for a cleared field — the previous
        // non-empty guard made the cleared value silently revert on the next
        // refetch.
        $entry->setDescription($entrySaveDto->description);
        $entry->setTicket($ticket);

        // v4 parity: the UI round-trips the original external ticket key of
        // mirrored entries in "extTicket" (see internal Jira ticket system)
        $entry->setInternalJiraTicketOriginalKey(
            '' !== $entrySaveDto->extTicket ? $entrySaveDto->extTicket : null,
        );

        return null;
    }

    private function isAgentChannel(): bool
    {
        return $this->tokenStorage->getToken() instanceof ApiAccessToken;
    }

    private function applyDay(Entry $entry, EntrySaveDto $entrySaveDto): ?Error
    {
        $dayDate = $entrySaveDto->getDateAsDateTime();
        if (!$dayDate instanceof DateTimeInterface && '' !== $entrySaveDto->date && '0' !== $entrySaveDto->date) {
            return new Error($this->translate('Given day does not have a valid format.'), Response::HTTP_BAD_REQUEST);
        }

        if ($dayDate instanceof DateTimeInterface) {
            $entry->setDay(DateTime::createFromInterface($dayDate));
        }

        return null;
    }

    private function applyStart(Entry $entry, EntrySaveDto $entrySaveDto): ?Error
    {
        $startTime = $entrySaveDto->getStartAsDateTime();
        if (!$startTime instanceof DateTimeInterface && '' !== $entrySaveDto->start && '0' !== $entrySaveDto->start) {
            return new Error($this->translate('Given start does not have a valid format.'), Response::HTTP_BAD_REQUEST);
        }

        if ($startTime instanceof DateTimeInterface) {
            $entry->setStart(DateTime::createFromInterface($startTime));
        }

        return null;
    }

    private function applyEnd(Entry $entry, EntrySaveDto $entrySaveDto): ?Error
    {
        $endTime = $entrySaveDto->getEndAsDateTime();
        if (!$endTime instanceof DateTimeInterface && '' !== $entrySaveDto->end && '0' !== $entrySaveDto->end) {
            return new Error($this->translate('Given end does not have a valid format.'), Response::HTTP_BAD_REQUEST);
        }

        if ($endTime instanceof DateTimeInterface) {
            $entry->setEnd(DateTime::createFromInterface($endTime));
        }

        return null;
    }

    /**
     * Calculates and sets the entry duration; returns an error when start is not before end.
     */
    private function calculateDuration(Entry $entry): ?Error
    {
        $start = $entry->getStart();
        $end = $entry->getEnd();

        if (!$start instanceof DateTime || !$end instanceof DateTime) {
            return null;
        }

        if ($start >= $end) {
            return new Error($this->translate('Start time cannot be after end time.'), Response::HTTP_BAD_REQUEST);
        }

        $interval = $start->diff($end);
        $hours = $interval->h;
        $minutes = $interval->i;

        // Convert to decimal hours with minutes as fractional part, then to minutes as integer
        $duration = (float) $hours + ((float) $minutes / 60.0);
        $entry->setDuration((int) round($duration * 60));

        return null;
    }

    /**
     * @return WorklogNotices|Error what to tell about the worklogs the sync sent, or the conflict when
     *                              the entry changed since the client read it
     */
    private function persistEntry(Entry $entry, bool $isNewEntry, ?Entry $previousEntry, ?int $expectedVersion): WorklogNotices|Error
    {
        $entityManager = $this->managerRegistry->getManager();
        assert($entityManager instanceof EntityManagerInterface);
        $connection = $entityManager->getConnection();
        // The version check and the write are one step (#1118): two saves of
        // the same version both pass the early check, and only the lock makes
        // the second one see the first. The lock is released before the Jira
        // sync below, which can wait on the network.
        $entryId = $entry->getId();
        try {
            $refused = $connection->transactional(function () use ($entityManager, $connection, $entry, $entryId, $expectedVersion): ?Error {
                if (null !== $entryId && null !== $expectedVersion) {
                    $refused = $this->versionError($this->storedVersion($connection, $entryId, true), $expectedVersion);
                    if ($refused instanceof Error) {
                        return $refused;
                    }
                }

                $entityManager->persist($entry);
                $entityManager->flush();

                return null;
            });
        } catch (OptimisticLockException) {
            // A save naming no version (API v2, MCP) loaded the entry before
            // another writer committed, or deleted it: the version listener
            // refused the write.
            $refused = null !== $entryId && null === $this->storedVersion($connection, $entryId, false) ? $this->deletedError() : $this->conflictError();
        }

        if ($refused instanceof Error) {
            return $refused;
        }

        return $this->dispatchEntryEvent($entry, $isNewEntry, $previousEntry);
    }

    /**
     * Dispatches the entry event for the Jira sync (worklog, internal remap).
     *
     * @return WorklogNotices what to tell about the worklogs the sync sent; nothing yet when it waits for a commit
     */
    private function dispatchEntryEvent(Entry $entry, bool $isNewEntry, ?Entry $previousEntry): WorklogNotices
    {
        if (!$this->eventDispatcher instanceof EventDispatcherInterface) {
            return new WorklogNotices();
        }

        $entryEvent = new EntryEvent($entry, ['previous' => $previousEntry]);
        $eventName = $isNewEntry ? EntryEvent::CREATED : EntryEvent::UPDATED;
        $eventDispatcher = $this->eventDispatcher;

        // Inside a caller's transaction (the MCP log_time pair) the event waits for its
        // commit (#1110); the caller tells what the DeferredEntryEvents then hold.
        if ($this->deferredEntryEvents?->defer(static function () use ($eventDispatcher, $entryEvent, $eventName): EntryEvent {
            $eventDispatcher->dispatch($entryEvent, $eventName);

            return $entryEvent;
        }) ?? false) {
            return new WorklogNotices();
        }

        $eventDispatcher->dispatch($entryEvent, $eventName);

        return $entryEvent->getWorklogNotices();
    }

    /**
     * @throws InvalidBookingRuleException
     *
     * @return WorklogNotices|Error as persistEntry()
     */
    private function store(Entry $entry, ?Entry $previousEntry, User $user, ?int $expectedVersion, bool $inUnit): WorklogNotices|Error
    {
        $notices = $previousEntry instanceof Entry && null !== $expectedVersion && $expectedVersion !== $entry->getVersion()
            ? $this->sendStoredAgain($entry, $previousEntry, $inUnit)
            : $this->write($entry, $previousEntry, $expectedVersion, $inUnit);
        if ($notices instanceof Error) {
            return $notices;
        }

        // v4 parity: recalculate the day-break/pause/overlap rendering
        // classes of the affected day(s)
        $this->recalculateDayClasses($entry, $previousEntry, $user);

        return $notices;
    }

    /**
     * Handles a save whose version is old: only a resend of the stored content passes.
     *
     * @return WorklogNotices|Error as persistEntry()
     */
    private function sendStoredAgain(Entry $entry, Entry $previousEntry, bool $inUnit): WorklogNotices|Error
    {
        if (!$this->isStoredContent($entry)) {
            return $this->conflictError();
        }

        // The content is compared with the row as this request loaded it:
        // another writer may have stored newer content since, which the
        // Jira sync below must not overwrite with this request's. The read
        // takes the row lock, as the check of a save does, so it waits for
        // a write still running instead of reading the version before it.
        $entityManager = $this->managerRegistry->getManager();
        assert($entityManager instanceof EntityManagerInterface);
        try {
            $stored = $this->storedVersion($entityManager->getConnection(), (int) $entry->getId(), true);
        } catch (LockWaitTimeoutException) {
            return $this->conflictError();
        }

        $refused = $this->versionError($stored, $entry->getVersion());
        if ($refused instanceof Error) {
            return $refused;
        }

        if ($inUnit) {
            $this->agentUnits->sendAgain($entry);
        }

        // A resend of the stored content: its first attempt committed, and
        // may have stopped before the steps after the commit (the Jira
        // sync, the remap, the day classes). They run again; the sync
        // updates a booked worklog instead of booking a second one.
        return $this->dispatchEntryEvent($entry, false, $previousEntry);
    }

    /**
     * @throws InvalidBookingRuleException
     *
     * @return WorklogNotices|Error as persistEntry()
     */
    private function write(Entry $entry, ?Entry $previousEntry, ?int $expectedVersion, bool $inUnit): WorklogNotices|Error
    {
        // A booking under the rule writes its entries itself, so the limits are not for it.
        $refusal = $this->isAgentChannel() && ($inUnit || !$this->bookingTransaction->isRunning()) ? $this->tokenLimits->refusal($previousEntry, $entry) : null;
        if (null !== $refusal) {
            return new Error($this->translate($refusal), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $entityManager = $this->managerRegistry->getManager();
        assert($entityManager instanceof EntityManagerInterface);
        $changed = $inUnit ? EntryContent::changedFields($entityManager, $entry) : [];
        $notices = $this->persistEntry($entry, !$previousEntry instanceof Entry, $previousEntry, $expectedVersion);
        if (!$previousEntry instanceof Entry || $notices instanceof Error) {
            return $notices;
        }

        if ($inUnit) {
            $this->agentUnits->follow($entry, $previousEntry, $changed);
        } else {
            $this->agentUnits->release($entry, $previousEntry);
        }

        return $notices;
    }

    private function recalculateDayClasses(Entry $entry, ?Entry $previousEntry, User $user): void
    {
        $entryDay = $entry->getDay();
        if (!$entryDay instanceof DateTime) {
            return;
        }

        $this->calculateClasses($user->getId() ?? 0, $entryDay->format('Y-m-d'));

        $previousDay = $previousEntry?->getDay();
        if ($previousDay instanceof DateTime
            && $previousDay->format('Y-m-d') !== $entryDay->format('Y-m-d')
        ) {
            $this->calculateClasses($user->getId() ?? 0, $previousDay->format('Y-m-d'));
        }
    }

    private function buildEntryResponse(Entry $entry, EntrySaveDto $entrySaveDto, WorklogNotices $worklogNotices): JsonResponse|Error
    {
        $day = $entry->getDay();
        $start = $entry->getStart();
        $end = $entry->getEnd();
        $entryUser = $entry->getUser();
        $customer = $entry->getCustomer();
        $project = $entry->getProject();
        $activity = $entry->getActivity();

        if (!$day instanceof DateTime || !$start instanceof DateTime || !$end instanceof DateTime
            || !$entryUser instanceof User || !$customer instanceof Customer
            || !$project instanceof Project || !$activity instanceof Activity) {
            return new Error($this->translate('Entry data is incomplete.'), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $durationMinutes = $entry->getDuration();
        $durationString = sprintf('%02d:%02d', (int) ($durationMinutes / 60), $durationMinutes % 60);

        $data = [
            'result' => [
                'id' => $entry->getId(),
                'date' => $day->format('d/m/Y'),
                'start' => $start->format('H:i'),
                'end' => $end->format('H:i'),
                'user' => $entryUser->getId(),
                'customer' => $customer->getId(),
                'project' => $project->getId(),
                'activity' => $activity->getId(),
                'duration' => $durationString,
                'durationMinutes' => $durationMinutes,
                'class' => $entry->getClass()->value,
                'version' => $entry->getVersion(),
                // Always present, also when empty or "0" (#1141): the grid rebuilds the
                // saved row from this answer, and a missing description becomes '' there.
                'description' => $entry->getDescription(),
            ],
        ];

        // Include the ticket if present
        if ('' !== $entrySaveDto->ticket && '0' !== $entrySaveDto->ticket) {
            $data['result']['ticket'] = $entry->getTicket();
        }

        // The UI round-trips the original external ticket key of
        // mirrored entries from this field (v4: part of toArray())
        if ($entry->hasInternalJiraTicketOriginalKey()) {
            $data['result']['extTicket'] = $entry->getInternalJiraTicketOriginalKey();
        }

        // The entry is saved, but its worklog did not reach Jira because Jira
        // refused the user's token (#911): tell the UI where to (re)connect.
        // A sibling of `result`, which the UI writes into its cache as-is.
        if ([] !== $worklogNotices->ticketSystemsNeedingAuthorization) {
            $data['jiraAuthorization'] = $this->jiraAuthorizationLinks($worklogNotices->ticketSystemsNeedingAuthorization);
        }

        // Saved as well, but the ticket system has no such ticket, or failed (#1251).
        if ([] !== $worklogNotices->worklogsNotBooked) {
            $data['worklogNotBooked'] = array_map(static fn (WorklogNotBooked $worklogNotBooked): array => $worklogNotBooked->toArray(), $worklogNotices->worklogsNotBooked);
        }

        return new JsonResponse($data);
    }

    /**
     * Where to (re)connect each Jira that refused the user's token (#911).
     *
     * @param list<TicketSystem> $ticketSystems
     *
     * @return list<array{ticketSystemId: int|null, ticketSystemName: string, url: string}>
     */
    public function jiraAuthorizationLinks(array $ticketSystems): array
    {
        return array_map(
            fn (TicketSystem $ticketSystem): array => [
                'ticketSystemId' => $ticketSystem->getId(),
                'ticketSystemName' => $ticketSystem->getName(),
                'url' => $this->generateUrl('jiraConnect', ['ticketSystem' => $ticketSystem->getId()]),
            ],
            $ticketSystems,
        );
    }

    /**
     * TTT-199: check if the ticket prefix matches the project's Jira ID.
     *
     * v4 parity: the project's jira_id is a comma-separated list of allowed
     * prefixes (entries are trimmed before comparison), and the project's
     * internal Jira project key is accepted as an alternative match.
     */
    private function validateTicketPrefix(Project $project, string $ticket): ?Error
    {
        $jiraId = $project->getJiraId();
        if (null === $jiraId || '' === $jiraId) {
            return null;
        }

        if (!$this->ticketService->checkFormat($ticket)) {
            return new Error($this->translate('Given ticket does not have a valid format.'), Response::HTTP_BAD_REQUEST);
        }

        // A ticket explicitly listed in the project's synced subtickets is accepted
        // regardless of its prefix: subtickets can live in a different Jira project
        // (e.g. epic-linked issues), so an exact key match wins over the prefix rule.
        if ($this->isKnownSubticket($project, $ticket)) {
            return null;
        }

        $ticketPrefix = (string) $this->ticketService->getPrefix($ticket);
        $prefixMatches = $project->claimsJiraPrefix($ticketPrefix)
            || $project->matchesInternalJiraProject($ticketPrefix);

        return $prefixMatches
            ? null
            : new Error($this->translate('Given ticket does not have a valid prefix.'), Response::HTTP_BAD_REQUEST);
    }

    /**
     * Whether the ticket key is one of the project's synced subtickets (exact,
     * case-insensitive match). Empty subtickets → never matches.
     */
    private function isKnownSubticket(Project $project, string $ticket): bool
    {
        $subtickets = $project->getSubtickets();
        if (null === $subtickets || '' === $subtickets) {
            return false;
        }

        $needle = strtoupper(trim($ticket));

        return array_any(explode(',', $subtickets), static fn (string $subticket): bool => strtoupper(trim($subticket)) === $needle);
    }
}
