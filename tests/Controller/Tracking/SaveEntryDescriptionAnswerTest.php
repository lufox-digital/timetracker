<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Entry;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

use function json_decode;

/**
 * The save answer carries the stored description whatever its value (#1141).
 * The grid rebuilds the saved row from this answer; a description missing from it
 * becomes '' in the row, and the grid's next save of that row clears it.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryDescriptionAnswerTest extends AbstractWebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function descriptions(): iterable
    {
        yield 'the string "0", which PHP reads as false' => ['0'];
        yield 'an empty description' => [''];
        yield 'a plain description' => ['Daily stand-up'];
    }

    #[DataProvider('descriptions')]
    public function testTheSaveAnswerCarriesTheStoredDescription(string $description): void
    {
        $this->logInSession('unittest');
        $this->client->request(Request::METHOD_POST, '/tracking/save', [
            'date' => '2024-03-12',
            'start' => '09:00:00',
            'end' => '10:00:00',
            'project_id' => 1,
            'customer_id' => 1,
            'activity_id' => 1,
            'description' => $description,
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertStatusCode(200);
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);
        $data = json_decode($content, true);
        self::assertIsArray($data);
        self::assertIsArray($data['result']);
        self::assertArrayHasKey('description', $data['result']);
        self::assertSame($description, $data['result']['description']);

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();
        $entry = $entityManager->getRepository(Entry::class)->find($data['result']['id']);
        self::assertInstanceOf(Entry::class, $entry);
        self::assertSame($description, $entry->getDescription());
    }
}
