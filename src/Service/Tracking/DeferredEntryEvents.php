<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Tracking;

use App\Entity\TicketSystem;
use Psr\Log\LoggerInterface;
use Throwable;

use function in_array;
use function is_array;

/**
 * Holds back the entry events of writes that run inside an outer transaction until that
 * transaction is committed (#1110). An entry event pushes the entry's worklog to Jira, and a
 * worklog create writes its outbox row first: inside an open transaction that row would not be
 * committed before the create is sent, and a rollback would leave Jira with a worklog of an
 * entry that never existed.
 */
class DeferredEntryEvents
{
    /** @var list<callable(): mixed>|null the held-back dispatches while collecting */
    private ?array $deferred = null;

    /** @var list<TicketSystem> the Jira ticket systems that refused a token in the last collect() */
    private array $needingAuthorization = [];

    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
    }

    /**
     * Runs the work with entry events held back, then dispatches them once it returned. Work
     * that throws discards them: nothing it wrote was committed, so nothing may be pushed. A
     * dispatch that throws is logged and the next one runs: the work is committed by then, and
     * its caller must not learn of it as failed.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function collect(callable $work): mixed
    {
        if (null !== $this->deferred) {
            return $work();
        }

        $this->deferred = [];
        $this->needingAuthorization = [];
        try {
            $result = $work();
            $deferred = $this->held();
        } finally {
            $this->deferred = null;
        }

        foreach ($deferred as $dispatch) {
            try {
                $this->noteNeedingAuthorization($dispatch());
            } catch (Throwable $throwable) {
                $this->logger?->error('Entry event after a committed write failed', ['exception' => $throwable]);
            }
        }

        return $result;
    }

    /**
     * The Jira ticket systems whose refusal of the user's token the dispatches of the last
     * collect() reported (#911), each once: the caller tells the user where to connect.
     *
     * @return list<TicketSystem>
     */
    public function ticketSystemsNeedingAuthorization(): array
    {
        return $this->needingAuthorization;
    }

    private function noteNeedingAuthorization(mixed $ticketSystems): void
    {
        if (!is_array($ticketSystems)) {
            return;
        }

        foreach ($ticketSystems as $ticketSystem) {
            if ($ticketSystem instanceof TicketSystem && !in_array($ticketSystem, $this->needingAuthorization, true)) {
                $this->needingAuthorization[] = $ticketSystem;
            }
        }
    }

    /**
     * @return list<callable(): mixed> the dispatches held back so far
     */
    private function held(): array
    {
        return $this->deferred ?? [];
    }

    /**
     * Holds back one dispatch while collecting. A dispatch may return the ticket systems that
     * refused the user's token (a list of TicketSystem).
     *
     * @param callable(): mixed $dispatch
     *
     * @return bool whether it was held back; false outside collect(), where the caller dispatches
     */
    public function defer(callable $dispatch): bool
    {
        if (null === $this->deferred) {
            return false;
        }

        $this->deferred[] = $dispatch;

        return true;
    }
}
