<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Api\V2;

use App\Dto\Response\EntryDto;
use App\Entity\Entry;
use App\Entity\User;
use App\Repository\EntryRepository;
use App\Security\ApiToken\RequireScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One time entry (ADR-022). The owner reads it, admins and project leads read
 * every entry; for anybody else it reads as not found (404, no existence
 * disclosure). GET /tracking/entry/{id} stays the row form of the grid.
 */
final readonly class GetEntryAction
{
    public function __construct(
        private EntryRepository $entryRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
        private TranslatorInterface $translator,
    ) {
    }

    #[RequireScope('entries:read')]
    #[Route(path: '/api/v2/entries/{id}', name: 'api_v2_entry_get', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function __invoke(int $id, #[CurrentUser] ?User $user = null): JsonResponse
    {
        if (!$user instanceof User) {
            return new JsonResponse(['message' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        $entry = $this->entryRepository->find($id);
        if (!$entry instanceof Entry || !$this->mayRead($entry, $user)) {
            return new JsonResponse(['message' => $this->translator->trans('No entry for id.')], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(EntryDto::fromEntity($entry));
    }

    private function mayRead(Entry $entry, User $user): bool
    {
        // Project leads carry ROLE_ADMIN too (UserType::getRoles()).
        return $entry->getUserId() === $user->getId() || $this->authorizationChecker->isGranted('ROLE_ADMIN');
    }
}
