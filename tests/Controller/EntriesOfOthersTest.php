<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesTestEntries;
use Tests\Traits\MintsApiTokens;

use function sprintf;

/**
 * The addresses that refuse the entries of other people decide by the same
 * account types (UserType::maySeeOtherUsers()), with a session and with a token.
 *
 * @internal
 */
final class EntriesOfOthersTest extends AbstractWebTestCase
{
    use CreatesTestEntries;
    use MintsApiTokens;

    #[DataProvider('readerProvider')]
    public function testTheAccountTypeDecidesWhoReadsEntriesOfOthers(string $type, string $path, string $scope, int $expectedStatus): void
    {
        self::assertNotNull($this->connection);
        $this->connection->executeStatement('UPDATE users SET type = ? WHERE id = 2', [$type]);
        self::assertSame($expectedStatus, $this->requestWithToken($path, $this->mintToken([$scope], 'developer')));

        $this->logInSession('developer');
        $this->client->request(Request::METHOD_GET, $path);

        $this->assertStatusCode($expectedStatus);
    }

    /**
     * Entry 1 belongs to user 1, the reader is user 2.
     *
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function readerProvider(): iterable
    {
        $addresses = [
            ['/interpretation/allEntries', 'reporting:read', 403],
            ['/tracking/entry/1', 'entries:read', 403],
            ['/api/v2/entries/1', 'entries:read', 404],
        ];
        foreach ($addresses as [$path, $scope, $refusal]) {
            foreach (['USER' => $refusal, 'DEV' => $refusal, '' => $refusal, 'PL' => 200, 'ADMIN' => 200] as $type => $status) {
                yield sprintf('%s, %s', '' === $type ? 'not configured' : $type, $path) => [$type, $path, $scope, $status];
            }
        }
    }

    #[TestWith(['USER'])]
    #[TestWith(['DEV'])]
    #[TestWith([''])]
    public function testTheOwnEntryIsReadableWithoutTheRightToSeeOthers(string $type): void
    {
        self::assertNotNull($this->connection);
        $this->connection->executeStatement('UPDATE users SET type = ? WHERE id = 2', [$type]);
        $entryId = (int) $this->createEntryFor('developer')->getId();
        $path = sprintf('/tracking/entry/%d', $entryId);

        self::assertSame(200, $this->requestWithToken($path, $this->mintToken(['entries:read'], 'developer')));
        self::assertArraySubset(['data' => ['id' => $entryId]], $this->getJsonResponse($this->client->getResponse()));

        $this->logInSession('developer');
        $this->client->request(Request::METHOD_GET, $path);

        $this->assertStatusCode(200);
        self::assertArraySubset(['data' => ['id' => $entryId]], $this->getJsonResponse($this->client->getResponse()));
    }
}
