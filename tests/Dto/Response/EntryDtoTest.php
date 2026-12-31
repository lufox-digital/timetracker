<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Dto\Response;

use App\Dto\Response\EntryDto;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\EntrySource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function array_keys;

/**
 * @internal
 */
#[CoversClass(EntryDto::class)]
final class EntryDtoTest extends TestCase
{
    public function testTheKeysAreExactlyThoseOfTheDescription(): void
    {
        self::assertSame([
            'id', 'date', 'start', 'end', 'duration_minutes', 'description', 'ticket', 'ext_ticket',
            'user_id', 'customer_id', 'project_id', 'activity_id', 'worklog_id',
            'source', 'estimated', 'paired_entry_id', 'rule_owned', 'version',
        ], array_keys(EntryDto::fromEntity($this->entry())->jsonSerialize()));
    }

    public function testEveryFieldHasTheValueOfItsProperty(): void
    {
        $entry = $this->entry()
            ->setId(4711)
            ->setDescription('Work done')
            ->setTicket('INT-1')
            ->setInternalJiraTicketOriginalKey('EXT-1')
            ->setUser(new User()->setId(6))
            ->setCustomer(new Customer()->setId(5))
            ->setProject(new Project()->setId(10)->setCustomer(new Customer()->setId(7)))
            ->setActivity(new Activity()->setId(2))
            ->setWorklogId(99)
            ->setSource(EntrySource::AGENT)
            ->setEstimated(true)
            ->setRuleVersion(3)
            ->pairWith($this->entry()->setId(4712));
        new ReflectionProperty(Entry::class, 'version')->setValue($entry, 3);

        self::assertSame([
            'id' => 4711,
            'date' => '2026-07-06',
            'start' => '09:00',
            'end' => '10:05',
            'duration_minutes' => 65,
            'description' => 'Work done',
            'ticket' => 'INT-1',
            'ext_ticket' => 'EXT-1',
            'user_id' => 6,
            'customer_id' => 5,
            'project_id' => 10,
            'activity_id' => 2,
            'worklog_id' => 99,
            'source' => 'agent',
            'estimated' => true,
            'paired_entry_id' => 4712,
            'rule_owned' => true,
            'version' => 3,
        ], EntryDto::fromEntity($entry)->jsonSerialize());
    }

    /** Entries of version 4 hold an empty text where later ones hold null. */
    #[TestWith([''])]
    #[TestWith([null])]
    public function testAnEntryWithoutAnOriginalTicketHasNull(?string $stored): void
    {
        $entry = $this->entry()->setInternalJiraTicketOriginalKey($stored);

        self::assertNull(EntryDto::fromEntity($entry)->jsonSerialize()['ext_ticket']);
    }

    public function testTheDateIsIso(): void
    {
        self::assertSame('2026-07-06', EntryDto::fromEntity($this->entry())->jsonSerialize()['date']);
    }

    public function testTheTimesHaveHoursAndMinutes(): void
    {
        $data = EntryDto::fromEntity($this->entry())->jsonSerialize();

        self::assertSame('09:00', $data['start']);
        self::assertSame('10:05', $data['end']);
    }

    public function testTheDurationIsAnIntegerOfMinutes(): void
    {
        self::assertSame(65, EntryDto::fromEntity($this->entry())->jsonSerialize()['duration_minutes']);
    }

    public function testMissingRelationsAreNull(): void
    {
        $data = EntryDto::fromEntity($this->entry())->jsonSerialize();

        foreach (['user_id', 'customer_id', 'project_id', 'activity_id', 'worklog_id', 'paired_entry_id', 'rule_owned'] as $key) {
            self::assertNull($data[$key], $key);
        }
    }

    public function testAnEntryWithoutACustomerHasTheOneOfItsProject(): void
    {
        $customer = new Customer()->setId(7);
        $project = new Project()->setCustomer($customer);

        self::assertSame(7, EntryDto::fromEntity($this->entry()->setProject($project))->jsonSerialize()['customer_id']);
    }

    private function entry(): Entry
    {
        return new Entry()
            ->setDay('2026-07-06')
            ->setStart('09:00:00')
            ->setEnd('10:05:00')
            ->setDuration(65)
            ->setDescription('')
            ->setTicket('');
    }
}
