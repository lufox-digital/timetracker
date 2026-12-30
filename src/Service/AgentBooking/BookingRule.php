<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Exception\InvalidBookingRuleException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function filter_var;
use function intdiv;
use function is_int;
use function max;
use function sprintf;

use const FILTER_VALIDATE_INT;

/**
 * The operator's rule for the human share of agent work (ADR-031). Its settings are checked when
 * an agent books, so a wrong value stops no other request.
 */
final readonly class BookingRule
{
    private const int MINUTES_PER_DAY = 24 * 60;

    public function __construct(
        #[Autowire(env: 'AGENT_BOOKING_RULE')]
        private string $rule,
        #[Autowire(env: 'AGENT_BOOKING_PERCENT')]
        private string $percent,
        #[Autowire(env: 'AGENT_BOOKING_MINIMUM')]
        private string $minimum,
        #[Autowire(env: 'AGENT_BOOKING_WINDOW')]
        private string $window,
    ) {
    }

    /**
     * Whether the server calculates the human share; checks every setting of a rule that is on.
     *
     * @throws InvalidBookingRuleException
     */
    public function isOn(): bool
    {
        if ('off' === $this->rule) {
            return false;
        }

        if ('on' !== $this->rule) {
            throw new InvalidBookingRuleException(sprintf('AGENT_BOOKING_RULE must be "on" or "off", not "%s". The administrator of this server has to correct it.', $this->rule));
        }

        $this->percent();
        $this->minimum();
        $this->window();

        return true;
    }

    /**
     * The human share of the agent minutes of one unit.
     *
     * @throws InvalidBookingRuleException
     */
    public function humanMinutes(int $agentMinutes): int
    {
        return max($this->minimum(), intdiv($agentMinutes * $this->percent(), 100));
    }

    /**
     * The number of the window a minute of the day lies in, counted from midnight.
     *
     * @throws InvalidBookingRuleException
     */
    public function windowOf(int $minuteOfDay): int
    {
        return intdiv($minuteOfDay, $this->window());
    }

    /**
     * The minute of the day at which the window of a minute starts.
     *
     * @throws InvalidBookingRuleException
     */
    public function startOfWindow(int $minuteOfDay): int
    {
        return $this->windowOf($minuteOfDay) * $this->window();
    }

    /**
     * The values of the rule; checks each of them, also while the rule is off.
     *
     * @throws InvalidBookingRuleException
     */
    public function describe(): string
    {
        return sprintf('%d percent, at least %d minutes, per ticket and %d minutes', $this->percent(), $this->minimum(), $this->window());
    }

    /**
     * @throws InvalidBookingRuleException
     */
    private function percent(): int
    {
        return $this->number('AGENT_BOOKING_PERCENT', $this->percent, 100);
    }

    /**
     * @throws InvalidBookingRuleException
     */
    private function minimum(): int
    {
        return $this->number('AGENT_BOOKING_MINIMUM', $this->minimum, self::MINUTES_PER_DAY);
    }

    /**
     * @throws InvalidBookingRuleException
     */
    private function window(): int
    {
        return $this->number('AGENT_BOOKING_WINDOW', $this->window, self::MINUTES_PER_DAY);
    }

    /**
     * @throws InvalidBookingRuleException
     */
    private function number(string $variable, string $value, int $highest): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $highest]]);
        if (!is_int($number)) {
            throw new InvalidBookingRuleException(sprintf('%s must be a whole number from 1 to %d, not "%s". The administrator of this server has to correct it.', $variable, $highest, $value));
        }

        return $number;
    }
}
