<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Tracking;

/**
 * Holds back the entry events of writes that run inside an outer transaction until that
 * transaction is committed (#1110). An entry event pushes the entry's worklog to Jira, and a
 * worklog create writes its outbox row first: inside an open transaction that row would not be
 * committed before the create is sent, and a rollback would leave Jira with a worklog of an
 * entry that never existed.
 */
class DeferredEntryEvents
{
    /** @var list<callable(): void>|null the held-back dispatches while collecting */
    private ?array $deferred = null;

    /**
     * Runs the work with entry events held back, then dispatches them once it returned. Work
     * that throws discards them: nothing it wrote was committed, so nothing may be pushed.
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
        try {
            $result = $work();
            $deferred = $this->held();
        } finally {
            $this->deferred = null;
        }

        foreach ($deferred as $dispatch) {
            $dispatch();
        }

        return $result;
    }

    /**
     * @return list<callable(): void> the dispatches held back so far
     */
    private function held(): array
    {
        return $this->deferred ?? [];
    }

    /**
     * Holds back one dispatch while collecting.
     *
     * @param callable(): void $dispatch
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
