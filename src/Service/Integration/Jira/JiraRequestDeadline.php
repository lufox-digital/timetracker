<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Integration\Jira;

use App\Exception\Integration\Jira\JiraRequestDeadlineException;
use App\Service\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

use function min;
use function sprintf;

/**
 * The time that a web request has for all its requests to Jira together, whichever client sends them:
 * its answer waits for them, and PHP ends it after 30 seconds (max_execution_time; the PHP of the
 * shipped image counts the time it waits, too), nginx after 60. Then the page shows an error although
 * the work can be done.
 *
 * The caller that answers the web request starts it with its number of seconds, clearly below 30. It
 * limits the requests of the clients with boundRequests(), and every worklog create. Without a start,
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

    private ?int $endsAt = null;

    private int $seconds = 0;

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /** Starts the time; one that runs goes on, as one web request can save several entries. */
    public function start(int $seconds): void
    {
        if (null !== $this->endsAt) {
            return;
        }

        $this->seconds = $seconds;
        $this->endsAt = $this->clock->now()->getTimestamp() + $seconds;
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
        if ($left < self::LEAST_SECONDS) {
            throw new JiraRequestDeadlineException(sprintf('The %d seconds for the requests to Jira are used up; the request was not sent.', $this->seconds));
        }

        return min($left, self::REQUEST_SECONDS);
    }

    public function reset(): void
    {
        $this->endsAt = null;
    }
}
