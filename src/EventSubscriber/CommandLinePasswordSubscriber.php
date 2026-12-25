<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\EventSubscriber;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Override;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use function is_string;

/**
 * Hides the command line of app:user:create, which can hold a password. Symfony logs it
 * and Sentry reports it when the command fails, also when the arguments themselves are
 * wrong and the command never runs.
 */
#[AsMonologProcessor]
final readonly class CommandLinePasswordSubscriber implements EventSubscriberInterface
{
    private const string HIDDEN = '(hidden, it can hold a password)';

    public function __construct(private HubInterface $hub)
    {
    }

    /**
     * After Sentry's own listener (priority 128), which stores the command line.
     */
    #[Override]
    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => 'onCommand'];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $input = $event->getInput();
        if ($input instanceof ArgvInput) {
            $commandLine = $this->mask((string) $input);
            $this->hub->configureScope(static function (Scope $scope) use ($commandLine): void {
                $scope->setExtra('Full command', $commandLine);
            });
        }
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $commandLine = $record->context['command'] ?? null;

        return is_string($commandLine)
            ? $record->with(context: ['command' => $this->mask($commandLine)] + $record->context)
            : $record;
    }

    /**
     * The line is hidden as a whole: a mistyped or forgotten option can put the password
     * anywhere in it. Command names may be abbreviated and written in capitals.
     */
    private function mask(string $commandLine): string
    {
        return 0 === preg_match('/-pas|\ba\w*:u\w*:/i', $commandLine) ? $commandLine : self::HIDDEN;
    }
}
