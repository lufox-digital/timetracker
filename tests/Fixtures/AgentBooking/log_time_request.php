<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

/*
 * One log_time call in a process of its own, with its own database connection. It says "ready",
 * waits for the file "go" in the shared directory, books, and prints what the rule answered.
 */

use App\Entity\Entry;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Kernel;
use App\Mcp\Tool\LogTimeTool;
use App\Repository\UserRepository;
use App\Security\ApiToken\ApiAccessToken;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Tests\Fixtures\Jira\FileJira;
use Tests\Fixtures\Jira\FileJiraApiFactory;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

$arguments = $_SERVER['argv'] ?? null;
assert(is_array($arguments));
[, $directory, $name, $other, $username, $createDelay, $agentStart, $agentMinutes] = array_values(array_filter($arguments, is_string(...)));

$kernel = new Kernel('test', (bool) ($_SERVER['APP_DEBUG'] ?? false));
$kernel->boot();
$publicService = static fn (string $id): mixed => $kernel->getContainer()->get($id);
$container = $publicService('test.service_container');
assert($container instanceof Container);
$service = static fn (string $id): mixed => $container->get($id);
$container->set(JiraOAuthApiFactory::class, FileJiraApiFactory::in($container, new FileJira($directory . '/jira.json', (int) $createDelay)));

$users = $service(UserRepository::class);
$tokens = $service('security.token_storage');
$doctrine = $service('doctrine');
$tool = $service(LogTimeTool::class);
assert($users instanceof UserRepository && $tokens instanceof TokenStorageInterface);
assert($doctrine instanceof ManagerRegistry && $tool instanceof LogTimeTool);
$user = $users->findOneBy(['username' => $username]);
assert($user instanceof User);
$tokens->setToken(new ApiAccessToken($user, array_values($user->getRoles()), ['entries:write', 'reporting:read']));

// Before it writes a new human entry the request waits until the other one is there too, or a second
// and a half: two requests that do not wait for each other both decided to write one by then.
$manager = $doctrine->getManager();
assert($manager instanceof EntityManagerInterface);
$manager->getEventManager()->addEventListener(Events::prePersist, new readonly class($directory . '/' . $name, $directory . '/' . $other) {
    public function __construct(private string $own, private string $other)
    {
    }

    public function prePersist(PrePersistEventArgs $event): void
    {
        $entry = $event->getObject();
        if (!$entry instanceof Entry || EntrySource::HUMAN !== $entry->getSource()) {
            return;
        }

        touch($this->own);
        for ($waited = 0; $waited < 150 && !file_exists($this->other); ++$waited) {
            clearstatcache();
            usleep(10_000);
        }
    }
});

echo "ready\n";
for ($waited = 0; $waited < 60_000 && !file_exists($directory . '/go'); ++$waited) {
    clearstatcache();
    usleep(1000);
}

$began = microtime(true);
try {
    $booking = $tool->logTime(
        project: '1',
        activity: '1',
        ticket: 'SA-1',
        start: $agentStart,
        date: '2023-10-24',
        description: 'work of ' . $name,
        agentWalltimeMinutes: (int) $agentMinutes,
        humanMinutes: 5,
    );
    $rule = $booking['booking_rule'] ?? null;
} catch (Throwable $throwable) {
    $rule = $throwable::class . ': ' . $throwable->getMessage();
}

echo json_encode(['began' => $began, 'ended' => microtime(true), 'rule' => $rule], \JSON_THROW_ON_ERROR), "\n";
