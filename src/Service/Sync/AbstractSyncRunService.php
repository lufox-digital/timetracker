<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Entity\Entry;
use App\Entity\SyncRun;
use App\Entity\SyncRunItem;
use App\Enum\EntrySource;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\SyncRunAbortedException;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Exception\ResponseException;
use JsonException;
use Psr\Clock\ClockInterface;
use Throwable;

use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function mb_substr;

use const JSON_THROW_ON_ERROR;

/**
 * Shared scaffold for worklog sync runs (ADR-023 §4): run lifecycle and item recording.
 */
abstract class AbstractSyncRunService
{
    /** What an item records of a refused Jira authorization: the fact, never the authorize URL. */
    protected const string UNAUTHORIZED_REASON = 'Jira: 401 - Unauthorized.';

    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
        protected readonly ClockInterface $clock,
    ) {
    }

    /**
     * Whether the run stopped on a missing or rejected Jira authorization (#1095).
     */
    protected function isJiraUnauthorized(Throwable $throwable): bool
    {
        for ($cause = $throwable; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof JiraApiUnauthorizedException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Jira's own words for a refused write: the errorMessages and field errors of its
     * answer. The exception message holds Guzzle's summary instead, which spends most
     * of the 255 characters on the request URL and cuts the body short.
     */
    protected function refusalReason(JiraApiException $jiraApiException): string
    {
        // A refused authorization, also one wrapped by another exception, carries the
        // authorize URL in its message.
        if ($this->isJiraUnauthorized($jiraApiException)) {
            return self::UNAUTHORIZED_REASON;
        }

        $previous = $jiraApiException->getPrevious();
        $messages = $previous instanceof ResponseException
            ? $this->jiraErrorMessages((string) $previous->getResponse()->getBody())
            : [];

        if ([] !== $messages) {
            return mb_substr('Jira: ' . implode(' ', $messages), 0, 255);
        }

        return mb_substr($jiraApiException->getMessage(), 0, 255);
    }

    /**
     * The non-empty texts of the errorMessages list and the errors map of a Jira error
     * answer, in that order. None for an answer that is no JSON object.
     *
     * @return list<string>
     */
    protected function jiraErrorMessages(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $messages = [];
        foreach ([$decoded['errorMessages'] ?? [], $decoded['errors'] ?? []] as $list) {
            foreach (is_array($list) ? $list : [] as $message) {
                if (is_string($message) && '' !== $message) {
                    $messages[] = $message;
                }
            }
        }

        return $messages;
    }

    /**
     * The reason an item stores for a failure: the exception's message, except for a
     * refused Jira authorization, whose message carries the authorize URL (see
     * addFailureItem()).
     */
    protected function itemReason(Throwable $throwable): string
    {
        return $this->isJiraUnauthorized($throwable) ? self::UNAUTHORIZED_REASON : $throwable->getMessage();
    }

    /**
     * The error item of a failed run. A run that stopped on the Jira authorization
     * records only that fact; the UI links to the connect page of the run's ticket
     * system. The exception's authorize URL is not stored, in the reason or the
     * payload: for Jira Cloud it is Atlassian's page with an OAuth state signed for
     * the user, and every admin can read a run's items.
     */
    private function addFailureItem(SyncRun $syncRun, Throwable $throwable): void
    {
        if ($this->isJiraUnauthorized($throwable)) {
            $this->addItem($syncRun, SyncItemKind::ERROR, reason: self::UNAUTHORIZED_REASON, payload: ['jira_authorization_required' => true]);

            return;
        }

        $this->addItem($syncRun, SyncItemKind::ERROR, reason: mb_substr($throwable->getMessage(), 0, 255));
    }

    /**
     * Persists the run, executes $body, finalizes status and timestamps, flushes.
     *
     * A body that returns ends the run COMPLETED, or COMPLETED_WITH_ERRORS when it
     * counted item errors (`counters.errors` > 0): the run finished, but not every
     * item made it (#1095). A body that throws ends it FAILED.
     *
     * @param callable(): void $body
     */
    protected function executeRun(SyncRun $syncRun, callable $body): SyncRun
    {
        $this->entityManager->persist($syncRun);

        $failure = null;

        try {
            $body();
            $syncRun->setStatus(($syncRun->getCounters()['errors'] ?? 0) > 0 ? SyncRunStatus::COMPLETED_WITH_ERRORS : SyncRunStatus::COMPLETED);
        } catch (Throwable $throwable) {
            $failure = $throwable;
            $syncRun->setStatus(SyncRunStatus::FAILED);
            // Only touch the (unit-of-work) collection while the manager is still usable —
            // a persist that violated a DB constraint closes the EM mid-run.
            if ($this->entityManager->isOpen()) {
                $this->addFailureItem($syncRun, $throwable);
            }
        }

        $syncRun->setFinishedAt($this->now());

        if ($failure instanceof Throwable && !$this->entityManager->isOpen()) {
            // A persisted row was rejected by the database and closed the manager; the run
            // record cannot be saved through it. Surface the real cause rather than the
            // opaque EntityManagerClosed a retry flush would throw.
            throw SyncRunAbortedException::entityManagerClosed($failure);
        }

        $this->entityManager->flush();

        return $syncRun;
    }

    protected function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    protected function addItem(
        SyncRun $syncRun,
        SyncItemKind $kind,
        ?string $issueKey = null,
        ?int $remoteWorklogId = null,
        ?Entry $entry = null,
        ?string $author = null,
        string $reason = '',
        ?array $payload = null,
    ): void {
        $syncRun->addItem(
            new SyncRunItem()
                ->setKind($kind)
                ->setIssueKey($issueKey)
                ->setRemoteWorklogId($remoteWorklogId)
                ->setEntry($entry)
                ->setAuthor($author)
                ->setReason($reason)
                ->setPayload($payload)
                ->setCreatedAt($this->now()),
        );
    }

    /**
     * A remote worklog already linked to a local entry that is not part of this run: it is
     * neither an import nor a move candidate. Agent walltime booked before ADR-025 §7 was
     * enforced is reported as an item, so the worklog can be removed in Jira.
     */
    protected function reportLinkedRemoteWorklog(SyncRun $syncRun, Entry $entry, int $worklogId, string $issueKey): void
    {
        if (EntrySource::AGENT !== $entry->getSource()) {
            $syncRun->incrementCounter('already_linked');

            return;
        }

        // Counted in errors too, like every other ERROR item, so counters.errors keeps
        // matching the error items of the run.
        $syncRun->incrementCounter('agent_worklogs');
        $syncRun->incrementCounter('errors');
        $this->addItem(
            $syncRun,
            SyncItemKind::ERROR,
            issueKey: $issueKey,
            remoteWorklogId: $worklogId,
            entry: $entry,
            reason: 'agent walltime is booked as a Jira worklog (ADR-025 §7); remove the worklog in Jira',
        );
    }
}
