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
use function is_string;
use function substr;

final class SaveHolidayAction extends BaseController
{
    private const string SELECT_HOLIDAY_DAY = 'SELECT day FROM holidays WHERE day = ?';

    private const string SELECT_HOLIDAY_DAY_BY_ID = 'SELECT day FROM holidays WHERE id = ?';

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

        // An update names the holiday it edits by its id (#1134), or, from a client
        // that sends none, by its stored day (originalDay): one deleted and stored
        // again on the same day has another id. The duplicate check below skips the
        // holiday's own stored day, so only a move onto ANOTHER holiday's day is a
        // conflict (#1074).
        $isUpdate = '' !== $holidaySaveDto->originalDay || 0 !== $holidaySaveDto->id;
        $originalDay = $isUpdate ? $connection->fetchOne(...$this->stored($holidaySaveDto)) : '';
        if (false === $originalDay) {
            return new Error($this->translate('No entry for id.'), \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
        }

        $originalDay = substr(is_string($originalDay) ? $originalDay : '', 0, 10);

        if ($day !== $originalDay && false !== $connection->fetchOne(self::SELECT_HOLIDAY_DAY, [$day])) {
            return $this->dayTaken();
        }

        $version = 1;
        try {
            if ($isUpdate) {
                $saved = $this->update($connection, $holidaySaveDto);
                if ($saved instanceof Error) {
                    return $saved;
                }

                [$id, $version] = $saved;
            } else {
                $connection->insert('holidays', ['day' => $day, 'name' => $holidaySaveDto->name]);
                $id = (int) $connection->lastInsertId();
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
            'id' => $id,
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
     * @return array{int, int}|Error the refusal, or the holiday's id and the version it has now
     */
    private function update(Connection $connection, HolidaySaveDto $holidaySaveDto): array|Error
    {
        return $connection->transactional(function (Connection $connection) use ($holidaySaveDto): array|Error {
            [$where, $key] = $this->key($holidaySaveDto);
            $stored = $connection->fetchAssociative('SELECT id, day, name, version FROM holidays WHERE ' . $where . ' FOR UPDATE', [$key]);
            if (false === $stored || !is_numeric($stored['version']) || !is_numeric($stored['id'])) {
                return $this->adminVersionGuard->goneError();
            }

            $id = (int) $stored['id'];
            $version = (int) $stored['version'];
            if (null !== $holidaySaveDto->version && $holidaySaveDto->version !== $version) {
                return $this->adminVersionGuard->conflictError();
            }

            $storedDay = substr(is_string($stored['day']) ? $stored['day'] : '', 0, 10);
            if ($holidaySaveDto->day === $storedDay && $stored['name'] === $holidaySaveDto->name) {
                return [$id, $version];
            }

            $connection->executeStatement(
                'UPDATE holidays SET day = ?, name = ?, version = version + 1 WHERE id = ?',
                [$holidaySaveDto->day, $holidaySaveDto->name, $id],
            );

            return [$id, $version + 1];
        });
    }

    /**
     * The row an edit addresses: by its id when the client sends one, else by
     * the day it was stored on (a client that predates #1134).
     *
     * @return array{string, int|string}
     */
    private function key(HolidaySaveDto $holidaySaveDto): array
    {
        return 0 !== $holidaySaveDto->id ? ['id = ?', $holidaySaveDto->id] : ['day = ?', $holidaySaveDto->originalDay];
    }

    /**
     * The query reading the stored day of the holiday an edit addresses.
     *
     * @return array{string, list<int|string>}
     */
    private function stored(HolidaySaveDto $holidaySaveDto): array
    {
        return 0 !== $holidaySaveDto->id ? [self::SELECT_HOLIDAY_DAY_BY_ID, [$holidaySaveDto->id]] : [self::SELECT_HOLIDAY_DAY, [$holidaySaveDto->originalDay]];
    }

    private function dayTaken(): Error
    {
        return new Error($this->translate('A holiday already exists for this date.'), \Symfony\Component\HttpFoundation\Response::HTTP_CONFLICT);
    }
}
