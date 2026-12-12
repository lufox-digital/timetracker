<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\BaseController;
use App\Dto\TeamSaveDto;
use App\Entity\Team;
use App\Entity\User;
use App\Model\JsonResponse;
use App\Model\Response;
use App\Repository\TeamRepository;
use App\Response\Error;
use App\Service\Admin\AdminVersionGuard;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function assert;

final class SaveTeamAction extends BaseController
{
    public function __construct(private readonly AdminVersionGuard $adminVersionGuard)
    {
    }

    /**
     * @throws BadRequestException
     * @throws Exception
     */
    #[Route(path: '/team/save', name: 'saveTeam_attr', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(#[MapRequestPayload] TeamSaveDto $teamSaveDto): Response|JsonResponse|Error
    {
        $objectRepository = $this->doctrineRegistry->getRepository(Team::class);
        assert($objectRepository instanceof TeamRepository);

        $id = $teamSaveDto->id;
        $name = $teamSaveDto->name;
        $teamLead = 0 !== $teamSaveDto->lead_user_id
            ? $this->doctrineRegistry->getRepository(User::class)->find($teamSaveDto->lead_user_id)
            : null;

        if (0 !== $id) {
            $team = $objectRepository->find($id);
            if (null === $team) {
                $message = $this->translator->trans('No entry for id.');

                return new Error($message, \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
            }

            if (!$team instanceof Team) {
                return new Error($this->translate('No entry for id.'), \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND);
            }
        } else {
            $team = new Team();
        }

        $stale = $this->adminVersionGuard->staleError($team, 0 !== $id, $teamSaveDto->version);
        if ($stale instanceof Error) {
            return $stale;
        }

        // teams.name has no unique index, so legacy duplicates exist. Like
        // UniqueTeamNameValidator, check only a new or changed name: findOneByName()
        // may return the OTHER record of a duplicate pair, and an unchanged name
        // would then be rejected as a duplicate of itself (#1074).
        $nameUnchanged = 0 !== $id && $team->getName() === $name;
        $sameNamedTeam = $nameUnchanged ? null : $objectRepository->findOneByName($name);
        if ($sameNamedTeam instanceof Team && $team->getId() !== $sameNamedTeam->getId()) {
            $response = new Response($this->translate('The team name provided already exists.'));
            $response->setStatusCode(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_ACCEPTABLE);

            return $response;
        }

        if (!$teamLead instanceof User) {
            $response = new Response($this->translate('Please provide a valid user as team leader.'));
            $response->setStatusCode(\Symfony\Component\HttpFoundation\Response::HTTP_NOT_ACCEPTABLE);

            return $response;
        }

        try {
            $team
                ->setName($name)
                ->setLeadUser($teamLead);

            $em = $this->doctrineRegistry->getManager();
            assert($em instanceof EntityManagerInterface);
            $refused = $this->adminVersionGuard->flush($em, $team, $teamSaveDto->version);
            if ($refused instanceof Error) {
                return $refused;
            }
        } catch (Exception $exception) {
            $response = new Response($this->translate('Error on save') . ': ' . $exception->getMessage());
            $response->setStatusCode(\Symfony\Component\HttpFoundation\Response::HTTP_INTERNAL_SERVER_ERROR);

            return $response;
        }

        $data = [$team->getId(), $team->getName(), $team->getLeadUser() instanceof User ? $team->getLeadUser()->getId() : ''];
        $data['version'] = $team->getVersion();

        return new JsonResponse($data);
    }
}
