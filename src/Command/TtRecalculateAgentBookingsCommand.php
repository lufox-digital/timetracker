<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Enum\AgentBookingSkip;
use App\Exception\InvalidBookingRuleException;
use App\Service\AgentBooking\BookingRule;
use App\Service\AgentBooking\DayRecalculation;
use App\Service\AgentBooking\EntryValues;
use App\Service\AgentBooking\OldValuesFile;
use App\Service\AgentBooking\RecalculatedDay;
use App\Service\AgentBooking\RecalculatedUnit;
use App\Service\AgentBooking\SkippedEntry;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_any;
use function array_count_values;
use function array_map;
use function count;
use function implode;
use function in_array;
use function json_encode;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Applies the booking rule for agent work to the entries of one person and day that are stored
 * already (ADR-031). Preview by default; --apply writes.
 */
#[AsCommand(name: 'tt:recalculate-agent-bookings', description: 'Apply the booking rule for agent work to one day of a person (ADR-031)')]
class TtRecalculateAgentBookingsCommand extends Command
{
    private const array HEADERS = ['', 'Id', 'Start', 'End', 'Minutes', 'Worklog', 'Agent entries', 'Text'];

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly BookingRule $bookingRule,
        private readonly DayRecalculation $dayRecalculation,
    ) {
        parent::__construct();
    }

    public function __invoke(
        InputInterface $input,
        OutputInterface $output,
        #[Option(description: 'TimeTracker username (required)', name: 'user')]
        ?string $username = null,
        #[Option(description: 'The day (YYYY-MM-DD, required)', name: 'date')]
        ?string $date = null,
        #[Option(description: 'Write the new values (default: preview only)', name: 'apply')]
        bool $apply = false,
        #[Option(description: 'New file for the present values of the entries, as JSON (required with --apply)', name: 'old-values')]
        ?string $oldValues = null,
        #[Option(description: 'text or json', name: 'format')]
        string $format = 'text',
    ): int {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $user = null === $username ? null : $this->managerRegistry->getRepository(User::class)->findOneBy(['username' => $username]);
        $file = $apply && null !== $oldValues && '' !== $oldValues ? new OldValuesFile($oldValues) : null;
        try {
            $isOn = $this->bookingRule->isOn();
            $rule = $this->bookingRule->describe();
            $refusal = match (true) {
                !in_array($format, ['text', 'json'], true) => sprintf('Unknown --format "%s": use text or json.', $format),
                null === $username => '--user=<username> is required.',
                !$user instanceof User => sprintf('No user "%s".', $username),
                null === $date => '--date=<YYYY-MM-DD> is required.',
                !self::isDay($date) => sprintf('Invalid --date "%s" (expected YYYY-MM-DD).', $date),
                $apply && !$isOn => 'The booking rule is off, so nothing is written: set AGENT_BOOKING_RULE to "on" first.',
                $apply && !$file instanceof OldValuesFile => '--old-values=<file> is required with --apply.',
                default => $file?->refusal(),
            };
            if (null !== $refusal || !$user instanceof User || null === $date) {
                return $this->refuse($symfonyStyle, $refusal);
            }

            $userId = (int) $user->getId();
            $day = $this->dayRecalculation->plan($userId, $date);
            $isStored = $file instanceof OldValuesFile && $day->needsWork();
            if ($isStored) {
                $file->write(['user' => $username, 'date' => $date, 'entries' => $this->dayRecalculation->storedRows($userId, $date)]);
            }

            if ($apply) {
                $day = $this->dayRecalculation->apply($userId, $day);
            }
        } catch (InvalidBookingRuleException $invalidBookingRuleException) {
            return $this->refuse($symfonyStyle, $invalidBookingRuleException->getMessage());
        } catch (RuntimeException $runtimeException) {
            $symfonyStyle->getErrorStyle()->error($runtimeException->getMessage());

            return Command::FAILURE;
        }

        $head = ['user' => $username, 'date' => $date, 'rule' => $rule, 'rule_is_on' => $isOn, 'applied' => $apply, 'old_values' => $isStored ? $oldValues : null];
        if ('json' === $format) {
            $output->writeln(json_encode($head + $this->document($day), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
        } else {
            $this->render($symfonyStyle, $head, $day);
        }

        return array_any($day->allSkipped(), static fn (SkippedEntry $skipped): bool => $skipped->reason->isError()) ? Command::FAILURE : Command::SUCCESS;
    }

    private function refuse(SymfonyStyle $symfonyStyle, string $message): int
    {
        $symfonyStyle->getErrorStyle()->error($message);

        return Command::INVALID;
    }

    private static function isDay(string $date): bool
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return false !== $day && $day->format('Y-m-d') === $date;
    }

    /**
     * @return array{units: list<array<string, mixed>>, skipped: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function document(RecalculatedDay $day): array
    {
        [$entriesBefore, $minutesBefore] = $day->before();
        [$entriesAfter, $minutesAfter] = $day->after();

        return [
            'units' => array_map(static fn (RecalculatedUnit $unit): array => [
                'customer' => $unit->customer,
                'project' => $unit->project,
                'ticket' => $unit->ticket,
                'window' => $unit->window,
                'changed' => $unit->changed,
                'worklog_unsent' => $unit->worklogUnsent,
                'old' => array_map(static fn (EntryValues $entry): array => $entry->toArray(), $unit->old),
                'new' => $unit->new->toArray() + ['text_shortened' => $unit->textShortened],
            ], $day->units),
            'skipped' => array_map(static fn (SkippedEntry $skipped): array => [
                'reason' => $skipped->reason->value,
                'message' => $skipped->message,
                'entry' => $skipped->entry->toArray(),
            ], $day->allSkipped()),
            'summary' => [
                'agent_entries' => $day->agentEntries,
                'human_entries' => ['before' => $entriesBefore, 'after' => $entriesAfter],
                'human_minutes' => ['before' => $minutesBefore, 'after' => $minutesAfter],
                'units' => count($day->units),
                'skipped' => (object) self::countByReason($day),
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function countByReason(RecalculatedDay $day): array
    {
        return array_count_values(array_map(static fn (SkippedEntry $skipped): string => $skipped->reason->value, $day->allSkipped()));
    }

    /**
     * @param array{user: string|null, date: string, rule: string, rule_is_on: bool, applied: bool, old_values: string|null} $head
     */
    private function render(SymfonyStyle $symfonyStyle, array $head, RecalculatedDay $day): void
    {
        $symfonyStyle->title(OutputFormatter::escape(sprintf('Agent bookings of %s on %s', $head['user'], $head['date'])));
        $symfonyStyle->text(sprintf('Rule: %s%s', $head['rule'], $head['rule_is_on'] ? '' : ' (it is off)'));
        foreach ($day->units as $unit) {
            $symfonyStyle->section(OutputFormatter::escape(sprintf('%s, %s, %s, window from %s', '' === $unit->ticket ? 'No ticket' : $unit->ticket, $unit->customer, $unit->project, $unit->window)));
            $this->renderEntries($symfonyStyle, [
                ...array_map(static fn (EntryValues $entry): array => self::row('old', $entry), $unit->old),
                self::row('new', $unit->new),
            ]);
            $symfonyStyle->text([
                ...($unit->changed ? [] : ['Unchanged: the entry holds the right values already.']),
                ...($unit->textShortened ? ['The text is shortened: write a better one for the new entry.'] : []),
                ...($unit->worklogUnsent ? ['The ticket system did not hold the values of an earlier run; --apply sends them again.'] : []),
            ]);
        }

        if ([] !== $day->allSkipped()) {
            $symfonyStyle->section('Skipped');
            $this->renderEntries($symfonyStyle, array_map(static fn (SkippedEntry $skipped): array => self::row($skipped->reason->label(), $skipped->entry), $day->allSkipped()));
            foreach ($day->failures as $failure) {
                $symfonyStyle->text(OutputFormatter::escape(sprintf('Entry %d: %s', $failure->entry->id, $failure->message)));
            }
        }

        $this->renderSummary($symfonyStyle, $head['applied'], $head['old_values'], $day);
    }

    /**
     * @param list<list<int|string>> $rows
     */
    private function renderEntries(SymfonyStyle $symfonyStyle, array $rows): void
    {
        $symfonyStyle->createTable()->setHeaders(self::HEADERS)->setRows($rows)->setColumnMaxWidth(count(self::HEADERS) - 1, 80)->render();
        $symfonyStyle->newLine();
    }

    private function renderSummary(SymfonyStyle $symfonyStyle, bool $isApplied, ?string $oldValues, RecalculatedDay $day): void
    {
        [$entriesBefore, $minutesBefore] = $day->before();
        [$entriesAfter, $minutesAfter] = $day->after();
        $reasons = [];
        foreach (self::countByReason($day) as $reason => $number) {
            $reasons[] = sprintf('%s: %d', AgentBookingSkip::from($reason)->label(), $number);
        }

        $symfonyStyle->section('Summary');
        $symfonyStyle->listing([
            sprintf('Agent entries: %d', $day->agentEntries),
            sprintf('Human entries: %d before, %d after', $entriesBefore, $entriesAfter),
            sprintf('Human minutes: %d before, %d after', $minutesBefore, $minutesAfter),
            sprintf('Units: %d', count($day->units)),
            sprintf('Skipped: %d%s', count($day->allSkipped()), [] === $reasons ? '' : sprintf(' (%s)', implode(', ', $reasons))),
        ]);
        $symfonyStyle->note(match (true) {
            !$isApplied => 'Preview only: nothing is written. Run again with --apply and --old-values=<file> to write.',
            null === $oldValues => 'Nothing had to change, so no file with old values is written.',
            default => sprintf('The old values are in %s.', $oldValues),
        });
    }

    /**
     * @return list<int|string>
     */
    private static function row(string $kind, EntryValues $entry): array
    {
        return [$kind, $entry->id, $entry->start, $entry->end, $entry->minutes, $entry->worklogId ?? 'none', implode(', ', $entry->agentEntries), OutputFormatter::escape($entry->text)];
    }
}
