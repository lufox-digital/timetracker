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
use Sentry\SentryBundle\Sentry;
use Sentry\State\IsolationScope;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use function is_string;

/**
 * Hides the command line of app:user:create, which can hold a password. Symfony logs it
 * and Sentry reports it when the command fails, also when the arguments themselves are
 * wrong and the command never runs. The text of such an error is replaced as well.
 */
#[AsMonologProcessor]
final readonly class CommandLinePasswordSubscriber implements EventSubscriberInterface
{
    private const string HIDDEN = '(hidden, it can hold a password)';

    public function __construct(private Sentry $sentry)
    {
    }

    /**
     * onCommand runs after Sentry's own listener (priority 128), which stores the command line.
     * onError runs before the listeners of Sentry (-64) and of Symfony's log (-128), which report the error.
     */
    #[Override]
    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => 'onCommand', ConsoleEvents::ERROR => 'onError'];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $input = $event->getInput();
        if ($input instanceof ArgvInput && self::HIDDEN === $this->mask((string) $input)) {
            $this->sentry->configureIsolationScope(static function (IsolationScope $scope): void {
                // @phpstan-ignore method.internalClass (IsolationScope is public, its base class is marked by mistake: getsentry/sentry-php#2543)
                $scope->setExtra('Full command', self::HIDDEN);
            });
        }
    }

    /**
     * An error in the command line quotes the word that Symfony does not understand, and that
     * can be the password. Errors of the command itself keep their text, and so does an aborted
     * prompt, for which Symfony raises an error of its own.
     */
    public function onError(ConsoleErrorEvent $event): void
    {
        $input = $event->getInput();
        $error = $event->getError();
        if ($error instanceof ExceptionInterface && !$error instanceof MissingInputException && $input instanceof ArgvInput && self::HIDDEN === $this->mask((string) $input)) {
            $event->setError(new RuntimeException('The command line is wrong. The details are hidden, because they can hold a password. Run the command with --help to see its options.'));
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
