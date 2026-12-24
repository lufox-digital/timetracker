<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Oauth;

use App\Entity\User;
use App\Service\Oauth\ConsentRequest;
use App\Service\Oauth\OAuthServer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function array_filter;
use function array_intersect;
use function array_values;
use function is_array;
use function is_string;

/**
 * The OAuth consent page (ADR-030). Like minting an API token it needs a full
 * login: a session resumed from the REMEMBERME cookie signs in again first.
 */
final class AuthorizeAction extends AbstractController
{
    private const string CSRF_TOKEN_ID = 'oauth_authorize';

    public function __construct(private readonly OAuthServer $server)
    {
    }

    #[Route(path: '/oauth/authorize', name: 'oauth_authorize', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function __invoke(Request $request, #[CurrentUser] User $user): Response
    {
        try {
            $consent = $this->server->describe($request);
        } catch (BadRequestHttpException) {
            return $this->errorPage('This connection is not possible. The program that sent you here is unknown, not allowed, cannot be reached, or sent an invalid request.');
        }

        if (!$consent instanceof ConsentRequest) {
            return $consent;
        }

        if (!$request->isMethod('POST')) {
            return $this->page($request, $consent, $user);
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_csrf_token'))) {
            return $this->errorPage('This page was open for too long. Please start the connection again in the program that sent you here.');
        }

        if ('allow' !== $request->request->getString('decision')) {
            return $this->server->decide($request, $user, []);
        }

        $ticked = $request->request->all()['scopes'] ?? [];
        $scopes = array_values(array_intersect($consent->scopes, is_array($ticked) ? array_filter($ticked, is_string(...)) : []));

        return [] === $scopes
            ? $this->page($request, $consent, $user, nothingTicked: true)
            : $this->server->decide($request, $user, $scopes);
    }

    /**
     * The general error page only says "try again later", which does not help here.
     */
    private function errorPage(string $message): Response
    {
        $response = $this->render('oauth/error.html.twig', [
            'message' => $message,
            'apptitle' => $this->getParameter('app_title'),
            'logo_url' => $this->getParameter('app_logo_url'),
        ], new Response(status: Response::HTTP_BAD_REQUEST));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function page(Request $request, ConsentRequest $consent, User $user, bool $nothingTicked = false): Response
    {
        // The attribute is ContentSecurityPolicySubscriber::FORM_LEAVES_SITE_ATTRIBUTE.
        $request->attributes->set('_csp_form_leaves_site', true);

        $response = $this->render('oauth/authorize.html.twig', [
            'consent' => $consent,
            'username' => $user->getUsername(),
            'csrf_token_id' => self::CSRF_TOKEN_ID,
            'nothing_ticked' => $nothingTicked,
            'apptitle' => $this->getParameter('app_title'),
            'logo_url' => $this->getParameter('app_logo_url'),
        ], new Response(status: $nothingTicked ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
