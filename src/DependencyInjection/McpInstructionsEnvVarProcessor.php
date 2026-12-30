<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\DependencyInjection;

use App\Exception\InvalidBookingRuleException;
use App\Service\AgentBooking\BookingRule;
use Closure;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

use function strtr;

/**
 * Resolves %env(mcp_instructions:AGENT_BOOKING_RULE)% to the instructions of the MCP server for the
 * present state of the booking rule (ADR-031). The texts are in config/packages/mcp.yaml.
 */
final readonly class McpInstructionsEnvVarProcessor implements EnvVarProcessorInterface
{
    /**
     * @param array<string, array{recent_entries: string, agent_sessions: string}> $textsByRule the texts for "off", "on" and "invalid"
     */
    public function __construct(
        #[Autowire(param: 'app.mcp.instructions')]
        private string $instructions,
        #[Autowire(param: 'app.mcp.instructions_by_rule')]
        private array $textsByRule,
        private BookingRule $bookingRule,
    ) {
    }

    #[Override]
    public function getEnv(string $prefix, string $name, Closure $getEnv): string
    {
        try {
            return $this->bookingRule->isOn()
                ? $this->instructionsFor('on', ['{rule}' => $this->bookingRule->describe()])
                : $this->instructionsFor('off', []);
        } catch (InvalidBookingRuleException $invalidBookingRuleException) {
            // Only agent bookings need the setting, so the server still answers and names it.
            return $this->instructionsFor('invalid', ['{error}' => $invalidBookingRuleException->getMessage()]);
        }
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public static function getProvidedTypes(): array
    {
        return ['mcp_instructions' => 'string'];
    }

    /**
     * @param array<string, string> $values what the texts leave open
     */
    private function instructionsFor(string $rule, array $values): string
    {
        return strtr(strtr($this->instructions, [
            '{recent_entries}' => $this->textsByRule[$rule]['recent_entries'],
            '{agent_sessions}' => $this->textsByRule[$rule]['agent_sessions'],
        ]), $values);
    }
}
