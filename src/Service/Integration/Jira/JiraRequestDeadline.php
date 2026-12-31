<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Integration\Jira;

use App\Exception\Integration\Jira\JiraRequestDeadlineException;
use App\Service\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

use function is_numeric;
use function min;

/**
 * The time that a web request has for all its requests to Jira together, whichever client sends them:
 * its answer waits for them, and PHP ends it after 30 seconds (max_execution_time; the PHP of the
 * shipped image counts the time it waits, too), nginx after 60. Then the page shows an error although
 * the work can be done.
 *
 * The caller that answers the web request starts it with its number of seconds, clearly below 30. The
 * time that the web request has already used counts too: a second request of the same login waits for
 * the session until the first one is answered, and PHP counts that wait. The deadline limits the
 * requests of the clients with boundRequests(), and every worklog create. Without a start,
 * as in a console command or a sync run, these keep the limits of JiraOAuthApiService.
 */
class JiraRequestDeadline implements ResetInterface
{
    /**
     * Seconds for one request, connect included. Never more than
     * JiraOAuthApiService::REQUEST_TIMEOUT, which the lease of a worklog create counts with.
     */
    public const int REQUEST_SECONDS = 10;

    /** With fewer seconds left no request is sent: Jira could carry it out after it was given up. */
    public const int LEAST_SECONDS = 3;

    /** Seconds after the begin of the web request at which the time ends in any case, 5 before PHP ends it. */
    public const int SECONDS_OF_THE_WEB_REQUEST = 25;

    private ?int $endsAt = null;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly RequestStack $requestStack = new RequestStack(),
    ) {
    }

    /** Starts the time; one that runs goes on, as one web request can save several entries. */
    public function start(int $seconds): void
    {
        if (null !== $this->endsAt) {
            return;
        }

        $this->endsAt = $this->clock->now()->getTimestamp() + $seconds;
        $begin = $this->requestStack->getMainRequest()?->server->get('REQUEST_TIME_FLOAT');
        if (is_numeric($begin)) {
            $this->endsAt = min($this->endsAt, (int) $begin + self::SECONDS_OF_THE_WEB_REQUEST);
        }
    }

    /**
     * @throws JiraRequestDeadlineException when too little time is left to send a request
     *
     * @return int|null the seconds the next request may take, null when no deadline runs
     */
    public function requestSeconds(): ?int
    {
        if (null === $this->endsAt) {
            return null;
        }

        $left = $this->endsAt - $this->clock->now()->getTimestamp();
        if ($this->isUsedUp()) {
            throw new JiraRequestDeadlineException('The time for the requests to Jira is used up; the request was not sent.');
        }

        return min($left, self::REQUEST_SECONDS);
    }

    public function isRunning(): bool
    {
        return null !== $this->endsAt;
    }

    /** Whether too little time is left for one more request; never without a start. */
    public function isUsedUp(): bool
    {
        return null !== $this->endsAt && $this->endsAt - $this->clock->now()->getTimestamp() < self::LEAST_SECONDS;
    }

    public function reset(): void
    {
        $this->endsAt = null;
    }
}
