<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Api\V2;

use App\Entity\Customer;
use App\Entity\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesTestEntries;
use Tests\Traits\MintsApiTokens;

use function json_decode;
use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * PATCH /api/v2/entries/{id} and POST /api/v2/bulk-entries (ADR-022 Phase 4).
 * Session user 'unittest' (id 1); 'developer' (id 2) owns foreign entries;
 * preset 1 'Urlaub' exists.
 *
 * @internal
 */
final class EntryWriteActionsTest extends AbstractWebTestCase
{
    use CreatesTestEntries;
    use MintsApiTokens;

    public function testPatchChangesOnlyGivenFields(): void
    {
        $entry = $this->createEntryFor('unittest', ticket: 'SA-30', description: 'before');

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), ['description' => 'after']);
        $this->assertStatusCode(200);

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertIsArray($data['result']);
        self::assertSame('after', $data['result']['description']);
        self::assertSame('SA-30', $data['result']['ticket']); // kept
    }

    /**
     * GET answers with duration_minutes, so a client that changes the value it
     * has read sends this name back.
     */
    #[DataProvider('durationNameProvider')]
    public function testPatchTakesTheDurationUnderBothNames(string $name): void
    {
        $entry = $this->createEntryFor('unittest', ticket: 'SA-31', description: 'duration');

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), [$name => 30]);
        $this->assertStatusCode(200);

        $this->client->request(Request::METHOD_GET, sprintf('/api/v2/entries/%d', (int) $entry->getId()));
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertSame(30, $data['duration_minutes'] ?? null);
        self::assertSame('09:30', $data['end'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function durationNameProvider(): iterable
    {
        yield 'as GET names it' => ['duration_minutes'];
        yield 'older name' => ['durationMinutes'];
    }

    public function testPatchRefusesTwoDifferentDurations(): void
    {
        $path = sprintf('/api/v2/entries/%d', (int) $this->createEntryFor('unittest')->getId());

        $this->patchJson($path, ['duration_minutes' => 30, 'durationMinutes' => 45]);
        $this->assertStatusCode(422);

        $this->patchJson($path, ['duration_minutes' => 30, 'durationMinutes' => 30]);
        $this->assertStatusCode(200);
    }

    /** docs/api.md names the fields that PATCH reads; the other fields of GET change nothing. */
    public function testPatchIgnoresTheOtherFieldsOfGet(): void
    {
        $path = sprintf('/api/v2/entries/%d', (int) $this->createEntryFor('unittest')->getId());

        $this->patchJson($path, ['customer_id' => 3, 'user_id' => 2, 'version' => 99, 'description' => 'after']);
        $this->assertStatusCode(200);

        $this->client->request(Request::METHOD_GET, $path);
        $data = $this->getJsonResponse($this->client->getResponse());
        self::assertSame('after', $data['description'] ?? null);
        self::assertSame(1, $data['customer_id'] ?? null);
        self::assertSame(1, $data['user_id'] ?? null);
    }

    /**
     * The entry goes from 09:00 to 10:00.
     *
     * @param array<string, int|string> $times
     */
    #[DataProvider('timesAndDurationProvider')]
    public function testPatchRefusesADurationThatDoesNotFitTheTimes(array $times, int $status, string $end, int $duration): void
    {
        $path = sprintf('/api/v2/entries/%d', (int) $this->createEntryFor('unittest')->getId());

        $this->patchJson($path, $times);

        $this->assertStatusCode($status);
        if (422 === $status) {
            self::assertStringContainsString('Lassen Sie duration_minutes weg', (string) $this->client->getResponse()->getContent());
        }

        $this->client->request(Request::METHOD_GET, $path);
        $data = $this->getJsonResponse($this->client->getResponse());
        self::assertSame($end, $data['end'] ?? null);
        self::assertSame($duration, $data['duration_minutes'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, int|string>, int, string, int}>
     */
    public static function timesAndDurationProvider(): iterable
    {
        yield 'a changed duration beside the old times' => [['start' => '09:00', 'end' => '10:00', 'duration_minutes' => 30], 422, '10:00', 60];
        yield 'changed times beside the old duration' => [['start' => '09:00', 'end' => '11:00', 'duration_minutes' => 60], 422, '10:00', 60];
        yield 'all three fit' => [['start' => '09:00', 'end' => '11:00', 'duration_minutes' => 120], 200, '11:00', 120];
        yield 'only full minutes count, as in the save' => [['start' => '09:00:59', 'end' => '11:00:00', 'duration_minutes' => 119], 200, '11:00', 119];
        yield 'a minute that is not full' => [['start' => '09:00:59', 'end' => '11:00:00', 'duration_minutes' => 120], 422, '10:00', 60];
        yield 'only the start' => [['start' => '09:00', 'duration_minutes' => 30], 200, '09:30', 30];
        yield 'the older name has no effect beside the times' => [['start' => '09:00', 'end' => '11:00', 'durationMinutes' => 30], 200, '11:00', 120];
    }

    /**
     * #1084: a changed project brings its own customer. The merged DTO used to
     * send no customer at all once a project was given, and SaveEntryAction
     * answered 400 "Customer ID is required".
     */
    public function testPatchProjectTakesItsCustomer(): void
    {
        $entry = $this->createEntryFor('unittest', ticket: 'SA-34', description: 'project change');
        $entityManager = $this->testEntityManager();
        $otherCustomer = $entityManager->getRepository(Customer::class)->find(3);
        self::assertInstanceOf(Customer::class, $otherCustomer);
        $entry->setCustomer($otherCustomer);
        $entityManager->flush();

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), ['project_id' => 1]);
        $this->assertStatusCode(200);

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertIsArray($data['result']);
        self::assertSame(1, $data['result']['project']);
        self::assertSame(1, $data['result']['customer']);
    }

    /**
     * #1084, v4 parity: a global project is offered under every customer, so
     * moving an entry onto one keeps the entry's customer instead of taking
     * the project's own.
     */
    public function testPatchToAGlobalProjectKeepsTheCustomer(): void
    {
        $entry = $this->createEntryFor('unittest', ticket: 'SA-35', description: 'global project');
        $entityManager = $this->testEntityManager();
        $globalProject = $entityManager->getRepository(Project::class)->find(3);
        self::assertInstanceOf(Project::class, $globalProject);
        self::assertSame(3, $globalProject->getCustomer()?->getId());
        $globalProject->setGlobal(true)->setActive(true)->setJiraId('');
        $entityManager->flush();

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), ['project_id' => 3]);
        $this->assertStatusCode(200);

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertIsArray($data['result']);
        self::assertSame(3, $data['result']['project']);
        self::assertSame(1, $data['result']['customer']);
    }

    /**
     * #1084: an entry without a customer (an imported worklog on a project
     * without one) moved onto a global project takes the project's customer.
     * Entry::getCustomerId() reports such an entry as 0, which used to be kept
     * and sent, and the request answered 422 "Customer ID must be positive".
     */
    public function testPatchACustomerlessEntryToAGlobalProjectTakesItsCustomer(): void
    {
        $entityManager = $this->testEntityManager();
        $globalProject = $entityManager->getRepository(Project::class)->find(3);
        self::assertInstanceOf(Project::class, $globalProject);
        self::assertSame(3, $globalProject->getCustomer()?->getId());
        $globalProject->setGlobal(true)->setActive(true)->setJiraId('');
        $entityManager->flush();
        $entry = $this->createCustomerlessEntryFor('unittest', 'SA-36', 'customerless, global project');

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), ['project_id' => 3]);
        $this->assertStatusCode(200);

        self::assertSame(3, $this->storedCustomerIdOf((int) $entry->getId()));
    }

    /**
     * #1084: an edit that keeps the project fills an empty customer from the
     * entry's project instead of sending 0, which SaveEntryAction refused.
     */
    public function testPatchACustomerlessEntryTakesTheCustomerOfItsProject(): void
    {
        $entry = $this->createCustomerlessEntryFor('unittest', 'SA-37', 'customerless');

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), ['description' => 'after']);
        $this->assertStatusCode(200);

        self::assertSame(1, $this->storedCustomerIdOf((int) $entry->getId()));
    }

    public function testPatchForeignEntryIsNotFound(): void
    {
        $entry = $this->createEntryFor('developer', ticket: 'SA-31', description: 'foreign');

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), ['description' => 'hijack']);

        $this->assertStatusCode(404);
    }

    public function testPatchInvalidTimeIs422(): void
    {
        $entry = $this->createEntryFor('unittest', ticket: 'SA-32', description: 'times');

        $this->patchJson(sprintf('/api/v2/entries/%d', (int) $entry->getId()), ['start' => 'not-a-time', 'durationMinutes' => 30]);

        $this->assertStatusCode(422);
    }

    public function testBulkEntriesCreatesRange(): void
    {
        $this->client->request(
            Request::METHOD_POST,
            '/api/v2/bulk-entries',
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['preset_id' => 1, 'start_date' => '2026-07-06', 'end_date' => '2026-07-07', 'use_contract' => false, 'skip_weekend' => false, 'skip_holidays' => false, 'start_time' => '09:00', 'end_time' => '10:00'], JSON_THROW_ON_ERROR),
        );

        $this->assertStatusCode(201);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertTrue($data['success']);
    }

    public function testBulkEntriesUnknownPresetIs422(): void
    {
        $this->client->request(
            Request::METHOD_POST,
            '/api/v2/bulk-entries',
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['preset_id' => 99999, 'start_date' => '2026-07-06', 'end_date' => '2026-07-06'], JSON_THROW_ON_ERROR),
        );

        $this->assertStatusCode(422);
    }

    public function testPatchTokenWithoutWriteScopeIsForbidden(): void
    {
        $entry = $this->createEntryFor('unittest', ticket: 'SA-33', description: 'scope');
        $token = $this->mintToken(['entries:read']);

        $this->client->request(
            Request::METHOD_PATCH,
            sprintf('/api/v2/entries/%d', (int) $entry->getId()),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['description' => 'x'], JSON_THROW_ON_ERROR),
        );

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @param array<string, mixed> $json
     */
    private function patchJson(string $path, array $json): void
    {
        $this->client->request(
            Request::METHOD_PATCH,
            $path,
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            json_encode($json, JSON_THROW_ON_ERROR),
        );
    }
}
