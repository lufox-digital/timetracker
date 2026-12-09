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
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Exception;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class SaveHolidayAction extends BaseController
{
    private const string SELECT_HOLIDAY_DAY = 'SELECT day FROM holidays WHERE day = ?';

    #[Route(path: '/holiday/save', name: 'saveHoliday_attr', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(#[MapRequestPayload] HolidaySaveDto $holidaySaveDto): Response|JsonResponse|Error
    {
        // The day is a validated Y-m-d string (Assert\Date on the DTO).
        $day = $holidaySaveDto->day;

        // Holidays carry a DateTime primary key, which the ORM UnitOfWork cannot
        // manage (it stringifies the identifier). Persist via DBAL instead
        // (the list endpoint reads via DBAL too — see GetAllHolidaysAction).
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

        try {
            if ($isUpdate) {
                $updated = (int) $connection->update('holidays', ['day' => $day, 'name' => $holidaySaveDto->name], ['day' => $originalDay]);
                // Another admin can delete or move the holiday between the existence
                // check above and this update, which then matches no row. MariaDB
                // reports changed rows, so an unchanged re-save reports 0 as well:
                // only a holiday no longer stored on its original day is gone.
                if (0 === $updated && ($day !== $originalDay || false === $connection->fetchOne(self::SELECT_HOLIDAY_DAY, [$originalDay]))) {
                    return new Error($this->translate('No entry for id.'), \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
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
        ]);
    }

    private function dayTaken(): Error
    {
        return new Error($this->translate('A holiday already exists for this date.'), \Symfony\Component\HttpFoundation\Response::HTTP_CONFLICT);
    }
}
