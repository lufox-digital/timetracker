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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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
        self::assertFalse($this->deadline->isUsedUp());
        self::assertFalse($this->deadline->isRunning());
    }

    public function testARequestGetsWhatIsLeftButNeverMoreThanItsShare(): void
    {
        $this->deadline->start(20);
        self::assertTrue($this->deadline->isRunning());
        self::assertSame(10, $this->deadline->requestSeconds());

        $this->at(13);
        self::assertSame(7, $this->deadline->requestSeconds());

        $this->at(17);
        self::assertSame(3, $this->deadline->requestSeconds());
        self::assertFalse($this->deadline->isUsedUp());
    }

    public function testWithTooLittleTimeLeftNoRequestIsSent(): void
    {
        $this->deadline->start(20);
        $this->at(18);
        self::assertTrue($this->deadline->isUsedUp());

        $this->expectException(JiraRequestDeadlineException::class);
        $this->expectExceptionMessageIsOrContains('the request was not sent');

        $this->deadline->requestSeconds();
    }

    /** A second request of the same login waits for the session, and PHP counts that time. */
    #[DataProvider('beginsOfTheWebRequest')]
    public function testTheTimeThatTheWebRequestAlreadyUsedCounts(int $usedSeconds, ?int $left): void
    {
        $request = new Request(server: ['REQUEST_TIME_FLOAT' => $this->clock->now()->getTimestamp() - $usedSeconds + 0.9]);
        $subRequest = new Request(server: ['REQUEST_TIME_FLOAT' => $this->clock->now()->getTimestamp()]);
        $deadline = new JiraRequestDeadline($this->clock, new RequestStack([$request, $subRequest]));

        $deadline->start(20);

        self::assertSame(null === $left, $deadline->isUsedUp());
        if (null !== $left) {
            self::assertSame($left, $deadline->requestSeconds());
        }
    }

    /** @return iterable<string, array{int, int|null}> */
    public static function beginsOfTheWebRequest(): iterable
    {
        yield 'no wait' => [0, 10];
        yield 'a short wait' => [5, 10];
        yield 'a wait of 19 seconds' => [19, 6];
        yield 'a wait of 24 seconds' => [24, null];
    }

    public function testAWaitOfFiveSecondsStillLeavesTheWholeTime(): void
    {
        $request = new Request(server: ['REQUEST_TIME_FLOAT' => $this->clock->now()->getTimestamp() - 5]);
        $deadline = new JiraRequestDeadline($this->clock, new RequestStack([$request]));

        $deadline->start(20);
        $this->at(17);

        self::assertSame(3, $deadline->requestSeconds());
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
