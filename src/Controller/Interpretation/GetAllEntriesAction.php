<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Interpretation;

use App\Controller\BaseController;
use App\Dto\InterpretationFiltersDto;
use App\Entity\User;
use App\Exception\InvalidPaginationException;
use App\Model\JsonResponse;
use App\Response\Error;
use App\Security\ApiToken\RequireScope;
use App\Service\Entry\EntryQueryService;
use App\Service\Response\PaginationLinkService;
use Exception;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class GetAllEntriesAction extends BaseController
{
    public function __construct(
        private readonly EntryQueryService $entryQueryService,
        private readonly PaginationLinkService $paginationLinkService,
    ) {
    }

    /**
     * POST is the deprecated alias of GET (ADR-022 §5). Both read the filters
     * from the query string.
     */
    #[RequireScope('reporting:read')]
    #[Route(path: '/interpretation/allEntries', name: 'interpretation_all_entries_attr', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(
        Request $request,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        InterpretationFiltersDto $interpretationFiltersDto,
        #[CurrentUser]
        ?User $user = null,
    ): JsonResponse|Error {
        $response = $this->entryPage($request, $interpretationFiltersDto, $user);
        if ($request->isMethod(Request::METHOD_POST)) {
            $response->headers->set('Deprecation', 'true');
        }

        return $response;
    }

    private function entryPage(Request $request, InterpretationFiltersDto $interpretationFiltersDto, ?User $user): JsonResponse|Error
    {
        // Check if user is either admin or PL type
        if (!$this->isGranted('ROLE_ADMIN') && (!$user instanceof User || !$user->getType()->isPl())) {
            return new Error($this->translate('You are not allowed to perform this action.'), Response::HTTP_FORBIDDEN);
        }

        try {
            $paginatedEntries = $this->entryQueryService->findPaginatedEntries($interpretationFiltersDto);
        } catch (Exception $exception) {
            // Return appropriate status codes based on error type
            if (str_contains($exception->getMessage(), 'Failed to parse')) {
                $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY; // 422
            } elseif ($exception instanceof InvalidPaginationException) {
                $statusCode = Response::HTTP_BAD_REQUEST; // 400
            } else {
                $statusCode = Response::HTTP_NOT_ACCEPTABLE; // 406
            }

            return new Error($this->translate($exception->getMessage()), $statusCode);
        }

        $links = $this->paginationLinkService->generateLinks($request, $paginatedEntries);
        $responseData = array_merge($links, ['data' => $paginatedEntries->toArray()]);

        return new JsonResponse($responseData);
    }
}
