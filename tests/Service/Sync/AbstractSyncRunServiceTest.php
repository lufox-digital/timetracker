<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Entity\SyncRun;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Service\Sync\AbstractSyncRunService;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Tests\Fixtures\ExposedSyncRunService;

use function str_repeat;

#[CoversClass(AbstractSyncRunService::class)]
final class AbstractSyncRunServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;

    private ExposedSyncRunService $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->service = new ExposedSyncRunService($this->entityManager, new MockClock('2026-07-09 12:00:00'));
    }

    public function testSuccessfulBodyCompletesAndFlushesTheRun(): void
    {
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->expects(self::once())->method('flush');

        $syncRun = $this->service->run(new SyncRun(), static function (): void {
            // a body that does nothing and does not fail
        });

        self::assertSame(SyncRunStatus::COMPLETED, $syncRun->getStatus());
        self::assertNotNull($syncRun->getFinishedAt());
    }

    public function testBodyThatCountedItemErrorsEndsCompletedWithErrors(): void
    {
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->expects(self::once())->method('flush');

        $syncRun = new SyncRun();
        $this->service->run($syncRun, static function () use ($syncRun): void {
            $syncRun->incrementCounter('created');
            $syncRun->incrementCounter('errors');
        });

        // The run finished, but not every item made it: it is no success (#1095).
        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $syncRun->getStatus());
        self::assertNotNull($syncRun->getFinishedAt());
    }

    public function testBodyWithoutItemErrorsCompletesWhateverElseItCounted(): void
    {
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->expects(self::once())->method('flush');

        $syncRun = new SyncRun()->setCounters(['created' => 3, 'conflicts' => 1, 'errors' => 0]);
        $this->service->run($syncRun, static function (): void {
            // a body that counts nothing: only the counters set before the run decide
        });

        self::assertSame(SyncRunStatus::COMPLETED, $syncRun->getStatus());
    }

    public function testFailingBodyIsRecordedAsErrorItemAndTheRunStillFlushes(): void
    {
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->expects(self::once())->method('flush');

        $syncRun = $this->service->run(new SyncRun(), static function (): void {
            throw new LogicException('boom');
        });

        self::assertSame(SyncRunStatus::FAILED, $syncRun->getStatus());
        self::assertCount(1, $syncRun->getItems());
        $item = $syncRun->getItems()->first();
        self::assertNotFalse($item);
        self::assertSame(SyncItemKind::ERROR, $item->getKind());
        self::assertSame('boom', $item->getReason());
    }

    public function testALongFailureIsCutAtACharacterBoundary(): void
    {
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->expects(self::once())->method('flush');

        $syncRun = $this->service->run(new SyncRun(), static function (): void {
            throw new LogicException(str_repeat('ä', 300));
        });

        $item = $syncRun->getItems()->first();
        self::assertNotFalse($item);
        // The reason column holds 255 characters, not 255 bytes.
        self::assertSame(str_repeat('ä', 255), $item->getReason());
    }

    public function testClosedEntityManagerSurfacesTheOriginalCause(): void
    {
        $this->entityManager->method('isOpen')->willReturn(false);
        $this->entityManager->expects(self::never())->method('flush');

        $original = new LogicException('constraint violated');

        try {
            $this->service->run(new SyncRun(), static function () use ($original): void {
                throw $original;
            });
            self::fail('expected the aborted-run exception');
        } catch (RuntimeException $runtimeException) {
            self::assertSame(
                'Sync run aborted: the entity manager closed mid-run (a persisted row was rejected by the database). Original error: constraint violated',
                $runtimeException->getMessage(),
            );
            self::assertSame(0, $runtimeException->getCode());
            self::assertSame($original, $runtimeException->getPrevious());
        }
    }
}
