<?php

/*
 * Copyright (c) 2027 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Model\JsonResponse;
use App\Service\UpdateCheckService;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The update check of the status page. It has its own route, because it can wait for GitHub
 * and the diagnostics must not wait with it.
 */
final class GetUpdateStatusAction extends BaseController
{
    #[Route(path: '/admin/status/update', name: 'admin_status_update_attr', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(UpdateCheckService $updateCheckService): JsonResponse
    {
        return new JsonResponse($updateCheckService->check());
    }
}
