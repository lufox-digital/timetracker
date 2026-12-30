<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\AgentBooking;

use App\Exception\InvalidBookingRuleException;
use App\Service\AgentBooking\BookingRule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(BookingRule::class)]
final class BookingRuleTest extends TestCase
{
    public function testTheRuleIsOffWhateverTheOtherSettingsHold(): void
    {
        self::assertFalse(new BookingRule('off', 'much', '-1', '')->isOn());
    }

    public function testDescribesItself(): void
    {
        $rule = new BookingRule('on', '10', '5', '60');

        self::assertTrue($rule->isOn());
        self::assertSame('10 percent, at least 5 minutes, per ticket and 60 minutes', $rule->describe());
    }

    /**
     * @return iterable<string, array{string, string, int, int}>
     */
    public static function humanMinutesProvider(): iterable
    {
        yield 'the minimum for a short session' => ['10', '5', 1, 5];
        yield 'the last minute below the minimum' => ['10', '5', 59, 5];
        yield 'the first minute above the minimum' => ['10', '5', 60, 6];
        yield 'rounded down' => ['10', '5', 69, 6];
        yield 'a third of an odd number, rounded down' => ['33', '1', 101, 33];
        yield 'the lowest settings' => ['1', '1', 99, 1];
        yield 'the whole agent time' => ['100', '5', 77, 77];
        yield 'the highest minimum' => ['10', '1440', 600, 1440];
    }

    #[DataProvider('humanMinutesProvider')]
    public function testHumanMinutes(string $percent, string $minimum, int $agentMinutes, int $expected): void
    {
        self::assertSame($expected, new BookingRule('on', $percent, $minimum, '60')->humanMinutes($agentMinutes));
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function windowProvider(): iterable
    {
        yield 'midnight' => ['60', 0, 0];
        yield 'last minute of the first hour' => ['60', 59, 0];
        yield 'first minute of the second hour' => ['60', 60, 1];
        yield 'last minute of the day' => ['60', 1439, 23];
        yield 'a window that does not divide the day' => ['100', 1439, 14];
        yield 'one minute' => ['1', 1439, 1439];
        yield 'the whole day' => ['1440', 1439, 0];
    }

    #[DataProvider('windowProvider')]
    public function testWindowOf(string $window, int $minuteOfDay, int $expected): void
    {
        self::assertSame($expected, new BookingRule('on', '10', '5', $window)->windowOf($minuteOfDay));
    }

    /**
     * @return iterable<string, array{array{string, string, string, string}, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'switch' => [['yes', '10', '5', '60'], 'AGENT_BOOKING_RULE'];
        yield 'empty switch' => [['', '10', '5', '60'], 'AGENT_BOOKING_RULE'];
        yield 'percent 0' => [['on', '0', '5', '60'], 'AGENT_BOOKING_PERCENT'];
        yield 'percent 101' => [['on', '101', '5', '60'], 'AGENT_BOOKING_PERCENT'];
        yield 'percent with a sign' => [['on', '10%', '5', '60'], 'AGENT_BOOKING_PERCENT'];
        yield 'percent with a fraction' => [['on', '7.5', '5', '60'], 'AGENT_BOOKING_PERCENT'];
        yield 'minimum 0' => [['on', '10', '0', '60'], 'AGENT_BOOKING_MINIMUM'];
        yield 'minimum above a day' => [['on', '10', '1441', '60'], 'AGENT_BOOKING_MINIMUM'];
        yield 'window 0' => [['on', '10', '5', '0'], 'AGENT_BOOKING_WINDOW'];
        yield 'window above a day' => [['on', '10', '5', '1441'], 'AGENT_BOOKING_WINDOW'];
        yield 'empty window' => [['on', '10', '5', ''], 'AGENT_BOOKING_WINDOW'];
    }

    /**
     * @param array{string, string, string, string} $settings
     */
    #[DataProvider('invalidProvider')]
    public function testAWrongSettingIsRefusedByItsName(array $settings, string $variable): void
    {
        $this->expectException(InvalidBookingRuleException::class);
        $this->expectExceptionMessageIsOrContains($variable . ' must be');

        new BookingRule(...$settings)->isOn();
    }
}
