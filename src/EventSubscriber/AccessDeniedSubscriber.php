<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\BearerChallenge;
use App\Util\ClientExpectation;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;

use function in_array;
use function rawurldecode;

final readonly class AccessDeniedSubscriber implements EventSubscriberInterface
{
    private const string MIME_TYPE_JSON = 'application/json';

    /** @var list<string> paths whose anonymous callers the firewall's entry point answers */
    private const array ENTRY_POINT_PATHS = ['/mcp', '/oauth/authorize'];

    public function __construct(
        private Security $security,
        private RouterInterface $router,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Priority 15 to run before ExceptionSubscriber (priority 10)
        return [
            KernelEvents::EXCEPTION => ['onKernelException', 15],
        ];
    }

    public function onKernelException(ExceptionEvent $exceptionEvent): void
    {
        $throwable = $exceptionEvent->getThrowable();

        // Without a login the switch to another user (?simulateUserId=) ends with the
        // second exception, before the access check.
        if (!$throwable instanceof AccessDeniedException && !$throwable instanceof AuthenticationCredentialsNotFoundException) {
            return;
        }

        $request = $exceptionEvent->getRequest();
        $user = $this->security->getUser();

        // The session ended while the consent page was open. Symfony stores the address
        // for the return after the login only for a GET, so the browser asks again.
        if ($request->isMethod('POST') && '/oauth/authorize' === $request->getPathInfo() && !$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            $exceptionEvent->setResponse(new RedirectResponse($this->router->generate('oauth_authorize', $request->query->all()), Response::HTTP_SEE_OTHER));

            return;
        }

        // The token firewall answers for itself on the MCP endpoint (a 401 with the
        // OAuth challenge), and a visitor sent here by an OAuth client has to come
        // back after the login: Symfony's entry point stores the address, the plain
        // redirect below does not (ADR-030).
        if (!$user instanceof UserInterface && in_array(rawurldecode($request->getPathInfo()), self::ENTRY_POINT_PATHS, true)) {
            return;
        }

        // Case 1: User is not authenticated at all
        if (!$user instanceof UserInterface) {
            $exceptionEvent->setResponse($this->loginRequired($request));

            return;
        }

        // Case 2: authenticated, but not full-fledged — a session resumed from
        // the REMEMBERME cookie hitting an IS_AUTHENTICATED_FULLY-guarded
        // endpoint, or a half-done 2FA login (password ok, code outstanding).
        // A data request of a remembered session gets the 401 that opens the
        // sign-in overlay of the web interface. For everything else set no
        // response and defer: Symfony's security ExceptionListener
        // (priority 1) restarts authentication at the form_login entry point —
        // saving the target path and redirecting to /login WITHOUT touching the
        // session or the REMEMBERME cookie (a remembered user must be stepped
        // up, never logged out, #587) — and scheb's listener (priority 2)
        // answers the 2FA case with the challenge signal instead.
        if (!$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            if (!ClientExpectation::isPage($request) && !$this->security->isGranted('IS_AUTHENTICATED_2FA_IN_PROGRESS')) {
                $exceptionEvent->setResponse($this->unauthorized());
            }

            return;
        }

        // Case 3: User is fully authenticated but lacks required permissions
        // This is a real "forbidden" case (e.g., non-admin accessing /admin)

        // For API/JSON requests, return JSON response with consistent message
        $acceptHeader = (string) $request->headers->get('Accept', '');
        $contentType = (string) $request->headers->get('Content-Type', '');
        $pathInfo = $request->getPathInfo();

        // If explicitly requesting HTML, let Symfony render error403.html.twig
        $prefersHtml = str_contains($acceptHeader, 'text/html') && !str_contains($acceptHeader, self::MIME_TYPE_JSON);
        if ($prefersHtml) {
            return;
        }

        // Check if request expects JSON response (headers or API-like paths)
        $isJsonRequest = str_contains($acceptHeader, self::MIME_TYPE_JSON)
            || str_contains($contentType, self::MIME_TYPE_JSON)
            || 'XMLHttpRequest' === $request->headers->get('X-Requested-With')
            || str_starts_with($pathInfo, '/get')
            || str_starts_with($pathInfo, '/getAll')
            || str_ends_with($pathInfo, '/save')
            || str_ends_with($pathInfo, '/delete')
            || str_contains($pathInfo, '/api/');

        if ($isJsonRequest) {
            $response = new JsonResponse([
                'error' => 'Forbidden',
                'message' => 'You are not allowed to perform this action.',
            ], Response::HTTP_FORBIDDEN);
            $exceptionEvent->setResponse($response);
        }

        // For HTML requests, let Symfony's default exception handling render error403.html.twig
    }

    /**
     * A page redirects to the login, a data request gets a 401. A stale
     * remember_me cookie is cleared in both answers.
     */
    private function loginRequired(Request $request): Response
    {
        $response = ClientExpectation::isPage($request)
            ? new RedirectResponse($this->router->generate('_login'))
            : $this->unauthorized();

        // Use secure=false to ensure cookie is cleared over HTTP (dev) and HTTPS (prod)
        if ($request->cookies->has('REMEMBERME')) {
            $response->headers->clearCookie('REMEMBERME', '/', null, false);
        }

        return $response;
    }

    private function unauthorized(): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'Unauthorized', 'message' => 'You need to login.'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => BearerChallenge::LOGIN_REQUIRED],
        );
    }
}
