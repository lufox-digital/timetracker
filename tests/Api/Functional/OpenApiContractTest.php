<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Api\Functional;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Yaml\Yaml;

use function assert;
use function dirname;
use function implode;
use function in_array;
use function is_array;
use function preg_replace;
use function sprintf;
use function strtoupper;

/**
 * The published description (public/api.yml) against the routes.
 *
 * @internal
 */
#[CoversNothing]
final class OpenApiContractTest extends KernelTestCase
{
    private const array METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /**
     * It looks only from the description to the routes. A route without a
     * description is not reported.
     */
    public function testEveryDocumentedOperationHasARoute(): void
    {
        $router = self::getContainer()->get('router');
        assert($router instanceof RouterInterface);

        $checked = 0;
        $missing = [];
        foreach ($this->documentedOperations() as [$method, $path]) {
            ++$checked;
            $router->getContext()->setMethod($method);
            try {
                $router->match((string) preg_replace('/\{\w+\}/', '1', $path));
            } catch (MethodNotAllowedException $methodNotAllowed) {
                $missing[] = sprintf('%s %s (the route allows %s)', $method, $path, implode(', ', $methodNotAllowed->getAllowedMethods()));
            } catch (ResourceNotFoundException) {
                $missing[] = sprintf('%s %s (no such route)', $method, $path);
            }
        }

        self::assertGreaterThan(50, $checked, 'the description must have been read');
        self::assertSame([], $missing);
    }

    /**
     * @return list<array{string, string}>
     */
    private function documentedOperations(): array
    {
        $description = Yaml::parseFile(dirname(__DIR__, 3) . '/public/api.yml');
        assert(is_array($description) && is_array($description['paths']));

        $operations = [];
        foreach ($description['paths'] as $path => $pathItem) {
            assert(is_array($pathItem));
            foreach ($pathItem as $method => $operation) {
                // A path item also holds keys that are no operation, "parameters" for example.
                if (in_array($method, self::METHODS, true)) {
                    $operations[] = [strtoupper($method), (string) $path];
                }
            }
        }

        return $operations;
    }
}
