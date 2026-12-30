<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Traits;

/**
 * Sets the booking rule for agent work (ADR-031) as an operator does, before the test books.
 */
trait SetsTheBookingRule
{
    use RemovesEnvironmentVariablesTrait;

    /**
     * @param array<string, string> $settings settings other than the defaults
     */
    private function setBookingRule(array $settings = ['AGENT_BOOKING_RULE' => 'on']): void
    {
        $this->removeEnvironmentVariables(['AGENT_BOOKING_RULE', 'AGENT_BOOKING_PERCENT', 'AGENT_BOOKING_MINIMUM', 'AGENT_BOOKING_WINDOW']);
        foreach ($settings as $name => $value) {
            $_ENV[$name] = $value;
        }
    }
}
