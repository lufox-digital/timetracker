<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Preset;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\ProjectCustomerPairingTestTrait;

use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Bulk entry creation refuses a preset whose project belongs to another
 * customer (#1103). A preset stored before the check, or saved again with
 * its unchanged pair, can still hold such a pair; the bulk action copies the
 * pair onto every entry, so it checks the pair before creating any.
 *
 * Fixtures: preset 1 stores customer 1 / project 1 / activity 1; it is moved
 * to customer 2 here. Project 1 belongs to customer 1.
 *
 * @internal
 *
 * @coversNothing
 */
final class BulkEntryProjectCustomerTest extends AbstractWebTestCase
{
    use ProjectCustomerPairingTestTrait;

    private const string MISMATCH_MESSAGE = 'Das Projekt "Das Kuchenbacken" gehört nicht zum Kunden "Der nebenan vom Bäcker".';

    public function testPresetWithProjectOfAnotherCustomerCreatesNoEntry(): void
    {
        $this->prepareMismatchedPreset();
        $before = $this->entryCount();

        $this->bulkEntry();

        $this->assertStatusCode(422);
        self::assertSame(self::MISMATCH_MESSAGE, (string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->entryCount());
    }

    public function testPresetWithGlobalProjectStillCreatesEntries(): void
    {
        $this->prepareMismatchedPreset(globalProject: true);
        $before = $this->entryCount();

        $this->bulkEntry();

        $this->assertStatusCode(200);
        self::assertSame($before + 2, $this->entryCount());
    }

    public function testApiV2RefusesPresetWithProjectOfAnotherCustomer(): void
    {
        $this->prepareMismatchedPreset();
        $before = $this->entryCount();

        $this->client->request(
            Request::METHOD_POST,
            '/api/v2/bulk-entries',
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['preset_id' => 1, 'start_date' => '2024-03-11', 'end_date' => '2024-03-12', 'use_contract' => false, 'skip_weekend' => false, 'skip_holidays' => false, 'start_time' => '09:00', 'end_time' => '10:00'], JSON_THROW_ON_ERROR),
        );

        $this->assertStatusCode(422);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertSame(self::MISMATCH_MESSAGE, $data['message'] ?? null);
        self::assertSame($before, $this->entryCount());
    }

    /**
     * Legacy data: preset 1 carries customer 2 with project 1 of customer 1.
     */
    private function prepareMismatchedPreset(bool $globalProject = false): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures($globalProject);

        $em = $this->entityManager();
        $preset = $em->getRepository(Preset::class)->find(1);
        $customer = $em->getRepository(Customer::class)->find(2);
        self::assertInstanceOf(Preset::class, $preset);
        self::assertInstanceOf(Customer::class, $customer);
        $preset->setCustomer($customer);
        $em->flush();
    }

    private function bulkEntry(): void
    {
        $this->client->request(Request::METHOD_POST, '/tracking/bulkentry', [
            'preset' => 1,
            'startdate' => '2024-03-11',
            'enddate' => '2024-03-12',
            'starttime' => '09:00:00',
            'endtime' => '10:00:00',
            'usecontract' => 0,
            'skipweekend' => 0,
            'skipholidays' => 0,
        ]);
    }

    private function entryCount(): int
    {
        return $this->entityManager()->getRepository(Entry::class)->count([]);
    }
}
