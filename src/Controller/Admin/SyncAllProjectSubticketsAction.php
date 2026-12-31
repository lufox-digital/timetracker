<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Exception\SubticketSyncException;
use App\Model\JsonResponse;
use App\Response\Error;
use App\Service\SubticketSyncService;
use Exception;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Service\Attribute\Required;

use function count;

final class SyncAllProjectSubticketsAction extends BaseController
{
    private SubticketSyncService $subticketSyncService;

    #[Required]
    public function setSubticketSyncService(SubticketSyncService $subticketSyncService): void
    {
        $this->subticketSyncService = $subticketSyncService;
    }

    /**
     * @throws Exception
     */
    #[Route(path: '/projects/syncsubtickets', name: 'syncAllSubtickets_attr', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(): JsonResponse|Error
    {
        $this->subticketSyncService->limitToWebRequest();

        try {
            $results = $this->subticketSyncService->syncProjects($this->subticketSyncService->startFullRun());
        } catch (SubticketSyncException $subticketSyncException) {
            return new Error($this->translate($subticketSyncException->messageId, $subticketSyncException->parameters), $subticketSyncException->getCode());
        }

        $failed = [];
        $notTried = [];
        foreach ($results as $result) {
            $project = [
                'project_id' => $result->project->getId(),
                'project' => $result->project->getName(),
                'customer' => (string) $result->project->getCustomer()?->getName(),
            ];
            if (!$result->tried) {
                $notTried[] = $project + ['ticket_system_id' => $result->project->getTicketSystem()?->getId()];
            } elseif (null !== $result->failure) {
                $failed[] = $project + ['reason' => $this->translate($result->failure->messageId, $result->failure->parameters)];
            }
        }

        return new JsonResponse([
            'success' => [] === $failed && [] === $notTried,
            'synced' => count($results) - count($failed) - count($notTried),
            'failed' => $failed,
            'not_tried' => $notTried,
        ]);
    }
}
