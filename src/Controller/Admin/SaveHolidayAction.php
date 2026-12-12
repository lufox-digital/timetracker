<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Dto\HolidaySaveDto;
use App\Model\JsonResponse;
use App\Model\Response;
use App\Response\Error;
use App\Service\Admin\AdminVersionGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Exception;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function is_numeric;

final class SaveHolidayAction extends BaseController
{
    private const string SELECT_HOLIDAY_DAY = 'SELECT day FROM holidays WHERE day = ?';

    public function __construct(private readonly AdminVersionGuard $adminVersionGuard)
    {
    }

    #[Route(path: '/holiday/save', name: 'saveHoliday_attr', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(#[MapRequestPayload] HolidaySaveDto $holidaySaveDto): Response|JsonResponse|Error
    {
        // The day is a validated Y-m-d string (Assert\Date on the DTO).
        $day = $holidaySaveDto->day;

        // Persist via DBAL, keyed by day like every holiday endpoint (the list
        // endpoint reads via DBAL too — see GetAllHolidaysAction).
        /** @var Connection $connection */
        $connection = $this->doctrineRegistry->getConnection();

        // A holiday is keyed by day. An update names the holiday it edits by its
        // stored day (originalDay), so the duplicate check below skips that holiday
        // itself and only a move onto ANOTHER holiday's day is a conflict (#1074).
        $originalDay = $holidaySaveDto->originalDay;
        $isUpdate = '' !== $originalDay;

        if ($isUpdate && false === $connection->fetchOne(self::SELECT_HOLIDAY_DAY, [$originalDay])) {
            return new Error($this->translate('No entry for id.'), \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
        }

        if ($day !== $originalDay && false !== $connection->fetchOne(self::SELECT_HOLIDAY_DAY, [$day])) {
            return $this->dayTaken();
        }

        $version = 1;
        try {
            if ($isUpdate) {
                $version = $this->update($connection, $holidaySaveDto);
                if ($version instanceof Error) {
                    return $version;
                }
            } else {
                $connection->insert('holidays', ['day' => $day, 'name' => $holidaySaveDto->name]);
            }
        } catch (UniqueConstraintViolationException) {
            // Another admin stored a holiday on this day after the check above.
            return $this->dayTaken();
        } catch (Exception $exception) {
            $response = new Response($this->translate('Error on save') . ': ' . $exception->getMessage());
            $response->setStatusCode(\Symfony\Component\HttpFoundation\Response::HTTP_INTERNAL_SERVER_ERROR);

            return $response;
        }

        return new JsonResponse([
            'id' => (int) str_replace('-', '', $day),
            'day' => $day,
            'name' => $holidaySaveDto->name,
            'version' => $version,
        ]);
    }

    /**
     * Updates the holiday stored on its original day. Another admin can delete or
     * move it after the existence check above, or save it after this admin
     * opened it (#1134): the row is read under a lock, and the update is refused
     * when the holiday is gone or no longer at the version the save names. Its
     * version moves on only when its day or name changes.
     *
     * @return Error|int the refusal, or the version the holiday has now
     */
    private function update(Connection $connection, HolidaySaveDto $holidaySaveDto): Error|int
    {
        return $connection->transactional(function (Connection $connection) use ($holidaySaveDto): Error|int {
            $stored = $connection->fetchAssociative('SELECT name, version FROM holidays WHERE day = ? FOR UPDATE', [$holidaySaveDto->originalDay]);
            if (false === $stored || !is_numeric($stored['version'])) {
                return $this->adminVersionGuard->goneError();
            }

            $version = (int) $stored['version'];
            if (null !== $holidaySaveDto->version && $holidaySaveDto->version !== $version) {
                return $this->adminVersionGuard->conflictError();
            }

            if ($holidaySaveDto->day === $holidaySaveDto->originalDay && $stored['name'] === $holidaySaveDto->name) {
                return $version;
            }

            $connection->executeStatement(
                'UPDATE holidays SET day = ?, name = ?, version = version + 1 WHERE day = ?',
                [$holidaySaveDto->day, $holidaySaveDto->name, $holidaySaveDto->originalDay],
            );

            return $version + 1;
        });
    }

    private function dayTaken(): Error
    {
        return new Error($this->translate('A holiday already exists for this date.'), \Symfony\Component\HttpFoundation\Response::HTTP_CONFLICT);
    }
}
