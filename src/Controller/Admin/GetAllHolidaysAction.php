<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Model\JsonResponse;
use App\Model\Response;
use Doctrine\DBAL\Connection;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function is_numeric;
use function is_string;
use function substr;

final class GetAllHolidaysAction extends BaseController
{
    #[Route(path: '/getAllHolidays', name: '_getAllHolidays_attr', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(): Response|JsonResponse
    {
        // Direct SQL, like the other holiday endpoints: the list needs only day and name.
        /** @var Connection $connection */
        $connection = $this->doctrineRegistry->getConnection();
        $rows = $connection->fetchAllAssociative('SELECT id, day, name, version FROM holidays ORDER BY day ASC');

        // Row-wrapped to match the other admin list endpoints ({customer:…}, {project:…}).
        // The id is the holiday's own: an edit names it, so a holiday deleted and
        // stored again on its day is another record (#1134); `day` drives the keyed delete.
        $data = [];
        foreach ($rows as $row) {
            $dayValue = $row['day'] ?? null;
            $nameValue = $row['name'] ?? null;
            $day = substr(is_string($dayValue) ? $dayValue : '', 0, 10);
            $data[] = ['holiday' => [
                'id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
                'day' => $day,
                'name' => is_string($nameValue) ? $nameValue : '',
                'version' => is_numeric($row['version'] ?? null) ? (int) $row['version'] : 1,
            ]];
        }

        return new JsonResponse($data);
    }
}
