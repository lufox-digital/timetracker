<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Dto\EntrySaveDto;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\EntryClass;
use App\Model\JsonResponse;
use DateTime;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function json_decode;

/**
 * Regression test for #1141: a saved description of exactly "0" must be part
 * of the save answer, otherwise the grid's follow-up save clears it.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryActionResultDescriptionTest extends TestCase
{
    public function testSaveAnswerCarriesDescriptionZero(): void
    {
        $entry = new Entry();
        $entry->setUser(new User());
        $entry->setCustomer(new Customer());
        $entry->setProject(new Project());
        $entry->setActivity(new Activity());
        $entry->setClass(EntryClass::DEFAULT);
        $entry->setDay(new DateTime('2024-03-12'));
        $entry->setStart(new DateTime('2024-03-12 09:00:00'));
        $entry->setEnd(new DateTime('2024-03-12 10:00:00'));
        $entry->setDescription('0');

        $action = new SaveEntryAction();
        $method = new ReflectionMethod($action, 'buildEntryResponse');
        $response = $method->invoke($action, $entry, new EntrySaveDto(description: '0'));

        self::assertInstanceOf(JsonResponse::class, $response);
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);
        /** @var array{result: array{description: string}} $data */
        self::assertSame('0', $data['result']['description']);
    }
}
