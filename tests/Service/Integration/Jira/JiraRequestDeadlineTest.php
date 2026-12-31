<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Integration\Jira;

use App\Exception\Integration\Jira\JiraRequestDeadlineException;
use App\Service\Integration\Jira\JiraRequestDeadline;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Service\TestClock;

use function sprintf;

/**
 * @internal
 */
#[CoversClass(JiraRequestDeadline::class)]
final class JiraRequestDeadlineTest extends TestCase
{
    private TestClock $clock;

    private JiraRequestDeadline $deadline;

    protected function setUp(): void
    {
        $this->clock = new TestClock();
        $this->deadline = new JiraRequestDeadline($this->clock);
        $this->at(0);
    }

    public function testWithoutAStartThereIsNoLimit(): void
    {
        self::assertNull($this->deadline->requestSeconds());
    }

    public function testARequestGetsWhatIsLeftButNeverMoreThanItsShare(): void
    {
        $this->deadline->start(20);
        self::assertSame(10, $this->deadline->requestSeconds());

        $this->at(13);
        self::assertSame(7, $this->deadline->requestSeconds());

        $this->at(17);
        self::assertSame(3, $this->deadline->requestSeconds());
    }

    public function testWithTooLittleTimeLeftNoRequestIsSent(): void
    {
        $this->deadline->start(20);
        $this->at(18);

        $this->expectException(JiraRequestDeadlineException::class);
        $this->expectExceptionMessageIsOrContains('the request was not sent');

        $this->deadline->requestSeconds();
    }

    /** One HTTP request can save two entries, and its answer waits for both. */
    public function testASecondStartInTheSameWebRequestGivesNoNewTime(): void
    {
        $this->deadline->start(20);
        $this->at(13);
        $this->deadline->start(20);

        self::assertSame(7, $this->deadline->requestSeconds());
    }

    public function testTheNextRequestStartsAfresh(): void
    {
        $this->deadline->start(20);
        $this->at(300);
        $this->deadline->reset();
        self::assertNull($this->deadline->requestSeconds());

        $this->deadline->start(20);
        self::assertSame(10, $this->deadline->requestSeconds());
    }

    private function at(int $seconds): void
    {
        $this->clock->setTestNow(new DateTimeImmutable('2026-07-02 12:00:00')->modify(sprintf('+%d seconds', $seconds)));
    }
}
