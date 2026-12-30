<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\EventSubscriber;

use App\Command\CreateUserCommand;
use App\EventSubscriber\CommandLinePasswordSubscriber;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Options;
use Sentry\SentryBundle\EventListener\ConsoleListener;
use Sentry\SentryBundle\Sentry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\EventListener\ErrorListener;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function fopen;
use function fwrite;
use function is_array;
use function is_scalar;
use function print_r;
use function rewind;

/**
 * @internal
 */
#[CoversClass(CommandLinePasswordSubscriber::class)]
final class CommandLinePasswordSubscriberTest extends KernelTestCase
{
    private const string HIDDEN = '(hidden, it can hold a password)';

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('failingCommandLines')]
    public function testThePasswordOfAFailedCommandStaysOutOfLogAndSentry(array $arguments): void
    {
        [$records, $sent] = $this->runFailing($arguments);

        // The error itself and, at debug, the exit code.
        self::assertCount(2, $records);
        foreach ($records as $record) {
            self::assertSame(self::HIDDEN, $record->context['command']);
        }

        self::assertSame([['Full command' => self::HIDDEN]], array_map(static fn (Event $event): array => $event->getExtra(), $sent));
    }

    /**
     * Symfony quotes a word that it does not understand in the text of the error.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('commandLinesWithThePasswordInTheErrorText')]
    public function testThePasswordStaysOutOfTheErrorText(array $arguments): void
    {
        [$records, $sent, $output] = $this->runFailing($arguments);

        self::assertNotSame([], $records);
        foreach ($records as $record) {
            self::assertStringNotContainsString('s3cret', print_r($this->texts($record), true));
        }

        self::assertCount(1, $sent);
        foreach ($sent[0]->getExceptions() as $exception) {
            self::assertStringNotContainsString('s3cret', $exception->getValue());
        }

        self::assertStringContainsString('Run the command with --help', $output);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function commandLinesWithThePasswordInTheErrorText(): iterable
    {
        yield 'the option before the command' => [['--password', 's3cret', 'app:user:create', 'jane']];
        yield 'the password as an option' => [['app:user:create', 'jane', '--s3cret']];
    }

    /**
     * Sentry filters the values of options with a sensitive name itself.
     */
    public function testTheFilterOfSentryStaysInPlaceForOtherCommands(): void
    {
        [, $sent] = $this->runFailing(['tt:example', 'jane', '--token=s3cret']);

        self::assertCount(1, $sent);
        self::assertSame(['Full command' => "'tt:example' jane --token=[Filtered]"], $sent[0]->getExtra());
    }

    private function otherCommand(): Command
    {
        return new Command('tt:example')
            ->addArgument('username', InputArgument::REQUIRED)
            ->addOption('token', null, InputOption::VALUE_REQUIRED)
            ->setCode(static fn (): int => throw new RuntimeException('The database is gone'));
    }

    public function testAnErrorOfTheCommandKeepsItsText(): void
    {
        [$records] = $this->runFailing(['app:user:create', 'jane', '--password=s3cret']);

        self::assertContains('The database is gone', $this->texts($records[0]));
    }

    /**
     * Symfony raises an error of its own when the operator ends the prompt, but the command
     * line is right then.
     */
    public function testAnAbortedPromptKeepsItsText(): void
    {
        // Without -v, the SHELL_VERBOSITY=-1 of phpunit.xml.dist turns the prompts off.
        [$records] = $this->runFailing(['app:user:create', '-v'], '');

        self::assertStringContainsString('Aborted', print_r($this->texts($records[0]), true));
        self::assertStringNotContainsString('The command line is wrong', print_r($this->texts($records[0]), true));
    }

    /**
     * What a log file shows of a record: exceptions with their text and trace.
     *
     * @return array<string>
     */
    private function texts(LogRecord $record): array
    {
        return array_map(static fn (mixed $value): string => $value instanceof Throwable || is_scalar($value) ? (string) $value : '', $record->context);
    }

    /**
     * @param list<string> $arguments
     * @param string|null  $typed     what the operator types at the prompts
     *
     * @return array{array<LogRecord>, list<Event>, string}
     */
    private function runFailing(array $arguments, ?string $typed = null): array
    {
        $records = new TestHandler();
        $sent = [];
        $sentry = new Sentry();
        $previousClient = $sentry->getClient();
        $sentry->bindClient(new ClientBuilder(new Options([
            'dsn' => 'https://public@sentry.example/1',
            'default_integrations' => false,
            'before_send' => static function (Event $event) use (&$sent): ?Event {
                $sent[] = $event;

                return null;
            },
        ]))->getClient());

        $subscriber = new CommandLinePasswordSubscriber($sentry);
        $sentryListener = new ConsoleListener($sentry);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ConsoleEvents::COMMAND, $sentryListener->handleConsoleCommandEvent(...), 128);
        $dispatcher->addListener(ConsoleEvents::ERROR, $sentryListener->handleConsoleErrorEvent(...), -64);
        $dispatcher->addListener(ConsoleEvents::TERMINATE, $sentryListener->handleConsoleTerminateEvent(...), -64);
        $dispatcher->addSubscriber($subscriber);
        $dispatcher->addSubscriber(new ErrorListener(new Logger('console', [$records], [$subscriber])));

        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willThrowException(new RuntimeException('The database is gone'));
        $command = new Command('app:user:create');
        $command->setCode(new CreateUserCommand($entityManager, self::createStub(UserPasswordHasherInterface::class)));

        $application = new Application();
        $application->setAutoExit(false);
        $application->setDispatcher($dispatcher);
        $application->addCommand($command);
        $application->addCommand($this->otherCommand());

        $input = new ArgvInput(['bin/console', ...$arguments]);
        if (null !== $typed) {
            $stream = fopen('php://memory', 'r+');
            self::assertIsResource($stream);
            fwrite($stream, $typed);
            rewind($stream);
            $input->setStream($stream);
        }

        $output = new BufferedOutput();

        try {
            self::assertNotSame(Command::SUCCESS, $application->run($input, $output));
        } finally {
            $sentry->bindClient($previousClient);
        }

        return [$records->getRecords(), $sent, $output->fetch()];
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function failingCommandLines(): iterable
    {
        yield 'the database is down' => [['app:user:create', 'jane', '--password=s3cret']];
        yield 'as a separate word' => [['app:user:create', 'jane', '--password', 's3cret', '--type=DEV']];
        yield 'an argument too many' => [['app:user:create', 'jane', 's3cret']];
        yield 'with one dash' => [['app:user:create', 'jane', '-password=s3cret']];
        yield 'the option mistyped' => [['app:user:create', 'jane', '--pssword=s3cret']];
        yield 'before the command' => [['--password=s3cret app:user:create', 'app:user:create', 'jane']];
        yield 'in capitals' => [['APP:USER:CREATE', 'jane', 's3cret']];
        yield 'abbreviated' => [['a:u:c', 'jane', 's3cret']];
    }

    #[DataProvider('otherCommandLines')]
    public function testOtherCommandLinesKeepTheirArguments(string $logged, string $expected): void
    {
        $record = new LogRecord(new DateTimeImmutable(), 'console', Level::Critical, '', ['command' => $logged, 'code' => 1]);

        self::assertSame(['command' => $expected, 'code' => 1], new CommandLinePasswordSubscriber(new Sentry())($record)->context);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function otherCommandLines(): iterable
    {
        yield 'another command' => ["tt:sync-worklogs --user=jane --from='2026-12-01'", "tt:sync-worklogs --user=jane --from='2026-12-01'"];
        yield 'a command with a similar name' => ["app:api-token:create jane ci --scope='entries:read'", "app:api-token:create jane ci --scope='entries:read'"];
        yield 'an unknown command' => ["'pap:usr:create' jane --Password=s3cret", self::HIDDEN];
    }

    public function testTheApplicationUsesItInTheLogAndAfterSentry(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $logger = $container->get('monolog.logger.console');
        self::assertInstanceOf(Logger::class, $logger);
        self::assertCount(1, array_filter($logger->getProcessors(), static fn (mixed $processor): bool => $processor instanceof CommandLinePasswordSubscriber));

        $dispatcher = $container->get(EventDispatcherInterface::class);
        self::assertInstanceOf(\Symfony\Component\EventDispatcher\EventDispatcherInterface::class, $dispatcher);
        $order = [];
        foreach ($dispatcher->getListeners(ConsoleEvents::COMMAND) as $listener) {
            if (is_array($listener) && ($listener[0] instanceof ConsoleListener || $listener[0] instanceof CommandLinePasswordSubscriber)) {
                $order[] = $listener[0]::class;
            }
        }

        self::assertSame([ConsoleListener::class, CommandLinePasswordSubscriber::class], $order);
    }
}
