<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Dto\HolidayDeleteDto;
use App\Exception\EntityAlreadyDeletedException;
use App\Model\JsonResponse;
use App\Model\Response;
use App\Response\Error;
use App\Service\Admin\AdminVersionGuard;
use Doctrine\DBAL\Connection;
use Exception;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function sprintf;

final class DeleteHolidayAction extends BaseController
{
    public function __construct(private readonly AdminVersionGuard $adminVersionGuard)
    {
    }

    #[Route(path: '/holiday/delete', name: 'deleteHoliday_attr', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(#[MapRequestPayload] HolidayDeleteDto $holidayDeleteDto): JsonResponse|Error|Response
    {
        try {
            // Delete via DBAL. A client that names the holiday's id deletes that
            // record, checked against the version it names (#1159); one that
            // names only the day (a validated Y-m-d string) deletes the holiday
            // stored on it.
            /** @var Connection $connection */
            $connection = $this->doctrineRegistry->getConnection();
            if (0 !== $holidayDeleteDto->id) {
                $refused = $this->deleteById($connection, $holidayDeleteDto);
                if ($refused instanceof Error) {
                    return $refused;
                }
            } elseif (0 === $connection->delete('holidays', ['day' => $holidayDeleteDto->day])) {
                throw new EntityAlreadyDeletedException('Already deleted');
            }
        } catch (Exception $exception) {
            $reason = '';
            if (str_contains($exception->getMessage(), 'Integrity constraint violation')) {
                $reason = $this->translate('Other datasets refer to this one.');
            }

            $msg = sprintf($this->translate('Dataset could not be removed. %s'), $reason);

            return new Error($msg, \Symfony\Component\HttpFoundation\Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * Deletes the holiday by its id under a row lock, unless its version is no
     * longer the one the delete names.
     *
     * @throws EntityAlreadyDeletedException when the holiday is gone and the delete names no version
     */
    private function deleteById(Connection $connection, HolidayDeleteDto $holidayDeleteDto): ?Error
    {
        return $connection->transactional(function (Connection $connection) use ($holidayDeleteDto): ?Error {
            if (null !== $holidayDeleteDto->version) {
                $refused = $this->adminVersionGuard->lockedVersionError($connection, 'holidays', $holidayDeleteDto->id, $holidayDeleteDto->version);
                if ($refused instanceof Error) {
                    return $refused;
                }
            }

            if (0 === $connection->delete('holidays', ['id' => $holidayDeleteDto->id])) {
                throw new EntityAlreadyDeletedException('Already deleted');
            }

            return null;
        });
    }
}
