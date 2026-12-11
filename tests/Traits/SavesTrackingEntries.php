<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Traits;

use App\Entity\Entry;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Request;

use function json_decode;

/**
 * Saves an entry through /tracking/save as the logged-in user and reads it back
 * as stored — for tests of the save action of the tracking grid.
 */
trait SavesTrackingEntries
{
    /**
     * @param array<string, string|int> $overrides
     *
     * @return array<mixed>
     */
    private function save(array $overrides): array
    {
        $this->client->request(Request::METHOD_POST, '/tracking/save', $overrides + [
            'date' => '2024-03-13',
            'start' => '09:00:00',
            'end' => '10:00:00',
            'project_id' => 1,
            'customer_id' => 1,
            'activity_id' => 1,
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param array<string, string|int> $overrides
     *
     * @return array{id: int, version: int}
     */
    private function saved(array $overrides): array
    {
        $data = $this->save($overrides);
        $this->assertStatusCode(200);
        self::assertIsArray($data['result']);
        $id = $data['result']['id'];
        $version = $data['result']['version'];
        self::assertIsInt($id);
        self::assertIsInt($version);

        return ['id' => $id, 'version' => $version];
    }

    private function storedEntry(int $id): Entry
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $manager = $doctrine->getManager();
        $manager->clear(); // the row as stored, not the unit-of-work copy
        $entry = $manager->getRepository(Entry::class)->find($id);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }
}
