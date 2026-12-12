<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Admin;

use App\Controller\Admin\SaveHolidayAction;
use App\Dto\HolidaySaveDto;
use App\Service\Admin\AdminVersionGuard;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag as ContainerParameterBag;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_key_exists;
use function is_string;

/**
 * An update checks that the holiday it edits exists, then updates it. Another
 * admin can delete or move that holiday in between (#1074); the update then
 * matches no row and must answer 404 like the existence check, not 200. The
 * row is read under a lock before the update (#1134), so a holiday deleted
 * before that read is not found. An unchanged re-save must stay a success. Another admin can also CREATE a holiday on the
 * target day in between; the write then violates the day key and must answer
 * the same 409 as the duplicate check, not a 500 with the driver's text.
 *
 * @internal
 */
#[CoversClass(SaveHolidayAction::class)]
#[AllowMockObjectsWithoutExpectations]
final class SaveHolidayActionRaceTest extends TestCase
{
    private const string DAY = '2099-01-09';

    /** @var array<string, string> day => name, the holidays table of the fake connection */
    private array $holidays = [];

    private string $body = '';

    /** The day of the row the locked read returned; the update names it by id. */
    private string $lockedDay = '';

    public function testRenameOfAHolidayDeletedAfterTheExistenceCheckIsNotFound(): void
    {
        $this->holidays = [self::DAY => 'Old'];

        $status = $this->save(new HolidaySaveDto(day: self::DAY, name: 'New', originalDay: self::DAY), deleteBeforeUpdate: true);

        self::assertSame(404, $status);
    }

    public function testMoveOfAHolidayDeletedAfterTheExistenceCheckIsNotFound(): void
    {
        $this->holidays = [self::DAY => 'Old'];

        $status = $this->save(new HolidaySaveDto(day: '2099-01-10', name: 'Old', originalDay: self::DAY), deleteBeforeUpdate: true);

        self::assertSame(404, $status);
        self::assertSame([], $this->holidays);
    }

    public function testMoveOfAHolidayReplacedAfterTheExistenceCheckIsNotFound(): void
    {
        $this->holidays = [self::DAY => 'Old'];

        // Another admin deletes the holiday and creates a different one on its day.
        $status = $this->save(new HolidaySaveDto(day: '2099-01-10', name: 'Old', originalDay: self::DAY), deleteBeforeUpdate: true, replaceOriginal: true);

        self::assertSame(404, $status);
        self::assertSame([self::DAY => 'Other'], $this->holidays);
    }

    public function testUnchangedReSaveStaysASuccess(): void
    {
        $this->holidays = [self::DAY => 'Same'];

        $status = $this->save(new HolidaySaveDto(day: self::DAY, name: 'Same', originalDay: self::DAY), deleteBeforeUpdate: false);

        self::assertSame(200, $status);
        self::assertSame([self::DAY => 'Same'], $this->holidays);
    }

    public function testMoveOntoAHolidayCreatedAfterTheDuplicateCheckIsAConflict(): void
    {
        $this->holidays = [self::DAY => 'Old'];

        $status = $this->save(new HolidaySaveDto(day: '2099-01-10', name: 'Old', originalDay: self::DAY), deleteBeforeUpdate: false, createTargetBeforeWrite: true);

        self::assertSame(409, $status);
        self::assertStringContainsString('A holiday already exists for this date.', $this->body);
        self::assertStringNotContainsString('Duplicate entry', $this->body);
    }

    public function testCreateOnAHolidayCreatedAfterTheDuplicateCheckIsAConflict(): void
    {
        $status = $this->save(new HolidaySaveDto(day: '2099-01-10', name: 'New'), deleteBeforeUpdate: false, createTargetBeforeWrite: true);

        self::assertSame(409, $status);
        self::assertStringContainsString('A holiday already exists for this date.', $this->body);
        self::assertStringNotContainsString('Duplicate entry', $this->body);
    }

    private function save(HolidaySaveDto $dto, bool $deleteBeforeUpdate, bool $replaceOriginal = false, bool $createTargetBeforeWrite = false): int
    {
        // Another admin stores a holiday on the target day after the duplicate
        // check; the write then hits the day primary key.
        $violation = new UniqueConstraintViolationException(
            new class('Duplicate entry \'2099-01-10\' for key \'PRIMARY\'', '23000', 1062) extends AbstractException {},
            null,
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            fn (string $sql, array $params): false|string => is_string($params[0] ?? null) && array_key_exists($params[0], $this->holidays) ? $params[0] : false,
        );
        $connection->method('transactional')->willReturnCallback(static fn (Closure $work): mixed => $work($connection));
        $connection->method('fetchAssociative')->willReturnCallback(
            fn (string $sql, array $params): array|false => $this->lockedRead($params, $deleteBeforeUpdate, $replaceOriginal),
        );
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params) use ($createTargetBeforeWrite, $violation): int {
                if ($createTargetBeforeWrite) {
                    throw $violation;
                }

                return $this->update($params);
            },
        );

        $connection->method('insert')->willReturnCallback(
            static function () use ($createTargetBeforeWrite, $violation): int {
                if ($createTargetBeforeWrite) {
                    throw $violation;
                }

                return 1;
            },
        );

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getConnection')->willReturn($connection);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $action = new SaveHolidayAction(new AdminVersionGuard($translator));
        $action->setCoreDependencies($registry, new ContainerParameterBag(), $translator, $this->createMock(KernelInterface::class));

        $response = $action($dto);
        $this->body = (string) $response->getContent();

        return $response->getStatusCode();
    }

    /**
     * The fake connection's locked read of the holiday on its original day. A
     * holiday deleted before the read is not found; one stored on its day again
     * after the read (another admin replacing it) stays.
     *
     * @param array<mixed> $params
     *
     * @return array{id: int, day: string, name: string, version: int}|false
     */
    private function lockedRead(array $params, bool $deleteBeforeUpdate, bool $replaceOriginal): array|false
    {
        $from = $params[0] ?? null;
        self::assertIsString($from);
        if ($deleteBeforeUpdate) {
            unset($this->holidays[$from]); // another admin, between the check and the update
        }

        $this->lockedDay = $from;
        $stored = array_key_exists($from, $this->holidays) ? ['id' => 1, 'day' => $from, 'name' => $this->holidays[$from], 'version' => 1] : false;
        if ($replaceOriginal) {
            $this->holidays[$from] = 'Other'; // stored after this read
        }

        return $stored;
    }

    /**
     * The fake connection's update of the holidays table: day, name, and the id
     * of the row the locked read returned.
     *
     * @param array<mixed> $params
     */
    private function update(array $params): int
    {
        [$day, $name, $id] = $params;
        self::assertIsString($day);
        self::assertIsString($name);
        self::assertSame(1, $id);
        unset($this->holidays[$this->lockedDay]);
        $this->holidays[$day] = $name;

        return 1;
    }
}
