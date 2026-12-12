<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Dto\AdminDeleteDto;
use App\Entity\Activity;
use App\Exception\EntityAlreadyDeletedException;
use App\Model\JsonResponse;
use App\Model\Response;
use App\Response\Error;
use App\Service\Admin\AdminVersionGuard;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function assert;
use function sprintf;

final class DeleteActivityAction extends BaseController
{
    public function __construct(private readonly AdminVersionGuard $adminVersionGuard)
    {
    }

    #[Route(path: '/activity/delete', name: 'deleteActivity_attr', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(#[MapRequestPayload] AdminDeleteDto $adminDeleteDto): JsonResponse|Error|Response
    {
        try {
            $id = $adminDeleteDto->id;
            $doctrine = $this->doctrineRegistry;

            $activity = $doctrine->getRepository(Activity::class)
                ->find($id);

            $em = $this->doctrineRegistry->getManager();
            assert($em instanceof EntityManagerInterface);
            if ($activity instanceof Activity) {
                // The version the list showed (#1159): a record changed since is not removed.
                $refused = $this->adminVersionGuard->remove($em, $activity, $adminDeleteDto->version);
                if ($refused instanceof Error) {
                    return $refused;
                }
            } elseif (null !== $adminDeleteDto->version) {
                return $this->adminVersionGuard->goneError();
            } else {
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
}
