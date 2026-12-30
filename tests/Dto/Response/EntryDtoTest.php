<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Dto\Response;

use App\Dto\Response\EntryDto;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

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
