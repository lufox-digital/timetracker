<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Dto\ActivitySaveDto;
use App\Entity\Activity;
use App\Model\JsonResponse;
use App\Model\Response;
use App\Repository\ActivityRepository;
use App\Response\Error;
use App\Service\Admin\AdminVersionGuard;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function assert;

final class SaveActivityAction extends BaseController
{
    public function __construct(
        private readonly ObjectMapperInterface $objectMapper,
        private readonly AdminVersionGuard $adminVersionGuard,
    ) {
    }

    /**
     * @throws BadRequestException
     * @throws Exception
     */
    #[Route(path: '/activity/save', name: 'saveActivity_attr', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(#[MapRequestPayload] ActivitySaveDto $activitySaveDto): Response|Error|JsonResponse
    {
        $objectRepository = $this->doctrineRegistry->getRepository(Activity::class);
        assert($objectRepository instanceof ActivityRepository);

        $id = $activitySaveDto->id;

        if (0 !== $id) {
            $activity = $objectRepository->find($id);
            if (null === $activity) {
                $message = $this->translator->trans('No entry for id.');

                return new Error($message, \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
            }

            if (!$activity instanceof Activity) {
                return new Error($this->translate('No entry for id.'), \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
            }
        } else {
            $activity = new Activity();
        }

        $stale = $this->adminVersionGuard->staleError($activity, 0 !== $id, $activitySaveDto->version);
        if ($stale instanceof Error) {
            return $stale;
        }

        // activities.name has no unique index, so legacy duplicates exist. Like
        // UniqueActivityNameValidator, check only a new or changed name:
        // findOneByName() may return the OTHER record of a duplicate pair, and an
        // unchanged name would then be rejected as a duplicate of itself (#1074).
        $nameUnchanged = 0 !== $id && $activity->getName() === $activitySaveDto->name;
        $sameNamedActivity = $nameUnchanged ? null : $objectRepository->findOneByName($activitySaveDto->name);
        if ($sameNamedActivity instanceof Activity && $activity->getId() !== $sameNamedActivity->getId()) {
            $response = new Response($this->translate('The activity name provided already exists.'));
            $response->setStatusCode(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_ACCEPTABLE);

            return $response;
        }

        try {
            $this->objectMapper->map($activitySaveDto, $activity);

            $em = $this->doctrineRegistry->getManager();
            assert($em instanceof EntityManagerInterface);
            $refused = $this->adminVersionGuard->flush($em, $activity, $activitySaveDto->version);
            if ($refused instanceof Error) {
                return $refused;
            }
        } catch (Exception $exception) {
            $response = new Response($this->translate('Error on save') . ': ' . $exception->getMessage());
            $response->setStatusCode(\Symfony\Component\HttpFoundation\Response::HTTP_INTERNAL_SERVER_ERROR);

            return $response;
        }

        $data = [$activity->getId(), $activity->getName(), $activity->getNeedsTicket(), $activity->getFactor()];
        $data['version'] = $activity->getVersion();

        return new JsonResponse($data);
    }
}
