<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Activity;
use App\Entity\Entry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\ProjectCustomerPairingTestTrait;
use Tests\Traits\SavesTrackingEntries;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * An activity with "needs ticket" takes no entry of a developer without a ticket
 * (#1206). Fixtures: activity 1 "Entwicklung", set to need a ticket here;
 * activity 2 does not need one; 'developer' is of type DEV, 'unittest' an admin.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryNeedsTicketTest extends AbstractWebTestCase
{
    use ProjectCustomerPairingTestTrait;
    use SavesTrackingEntries;

    private const string REFUSAL = 'Für die Tätigkeit "Entwicklung" muss ein Ticket angegeben werden.';

    #[DataProvider('missingTicketProvider')]
    public function testADeveloperCannotBookWithoutATicket(string $ticket): void
    {
        $this->startAs('developer');
        $before = $this->entryCount();

        $answer = $this->save(['ticket' => $ticket]);

        $this->assertStatusCode(422);
        self::assertSame(self::REFUSAL, $answer['message'] ?? null);
        self::assertSame($before, $this->entryCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingTicketProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'zero, which counts as no ticket' => ['0'];
    }

    public function testADeveloperBooksWithATicket(): void
    {
        $this->startAs('developer');

        $saved = $this->saved(['ticket' => 'SA-1']);

        self::assertSame('SA-1', $this->storedEntry($saved['id'])->getTicket());
    }

    public function testAnActivityWithoutTheFlagNeedsNoTicket(): void
    {
        $this->startAs('developer');

        $this->saved(['activity_id' => 2]);
    }

    public function testOtherUserTypesMayLeaveTheTicketOut(): void
    {
        $this->startAs('unittest');

        $this->saved([]);
    }

    public function testAStoredEntryWithoutATicketCanStillBeEdited(): void
    {
        $this->startAs('developer', needsTicket: false);
        $saved = $this->saved([]);
        $this->requireTicket();

        $this->saved(['id' => $saved['id'], 'description' => 'edited']);

        self::assertSame('edited', $this->storedEntry($saved['id'])->getDescription());
    }

    public function testTheTicketCannotBeRemoved(): void
    {
        $this->startAs('developer');
        $saved = $this->saved(['ticket' => 'SA-1']);

        $this->save(['id' => $saved['id'], 'ticket' => '']);

        $this->assertStatusCode(422);
        self::assertSame('SA-1', $this->storedEntry($saved['id'])->getTicket());
    }

    public function testAnEntryWithoutATicketCannotChangeToSuchAnActivity(): void
    {
        $this->startAs('developer');
        $saved = $this->saved(['activity_id' => 2]);

        $answer = $this->save(['id' => $saved['id'], 'activity_id' => 1]);

        $this->assertStatusCode(422);
        self::assertSame(self::REFUSAL, $answer['message'] ?? null);
    }

    public function testApiV2RefusesTheChangeToo(): void
    {
        $this->startAs('developer');
        $saved = $this->saved(['ticket' => 'SA-1']);

        $this->client->request(
            Request::METHOD_PATCH,
            '/api/v2/entries/' . $saved['id'],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            json_encode(['ticket' => ''], JSON_THROW_ON_ERROR),
        );

        $this->assertStatusCode(422);
        self::assertSame(self::REFUSAL, $this->responseData()['message'] ?? null);
        self::assertSame('SA-1', $this->storedEntry($saved['id'])->getTicket());
    }

    private function startAs(string $user, bool $needsTicket = true): void
    {
        $this->logInSession($user);
        if ($needsTicket) {
            $this->requireTicket();
        }
    }

    private function requireTicket(): void
    {
        $activity = $this->entityManager()->getRepository(Activity::class)->find(1);
        self::assertInstanceOf(Activity::class, $activity);
        $activity->setNeedsTicket(true);
        $this->entityManager()->flush();
    }

    private function entryCount(): int
    {
        return $this->entityManager()->getRepository(Entry::class)->count([]);
    }
}
