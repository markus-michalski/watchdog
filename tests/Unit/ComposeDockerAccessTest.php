<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Only the worker runs checks against the Docker API. The scheduler just dispatches due
 * checks, so it must not get the Docker socket or the Docker group on stage and live.
 *
 * The message consumers must also not run as root, and the worker (the only consumer with
 * Docker access) must not share the agent's UID (82).
 *
 * @see https://github.com/markus-michalski/watchdog/issues/132
 * @see https://github.com/markus-michalski/watchdog/issues/133
 */
final class ComposeDockerAccessTest extends TestCase
{
    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function workerRunsAsNonRootAndNotTheAgentUid(string $file): void
    {
        $uid = $this->userUid($this->service($file, 'worker'));

        self::assertNotNull($uid, sprintf('%s: worker must set an explicit non-root user', $file));
        self::assertNotSame(0, $uid, sprintf('%s: worker must not run as root', $file));
        self::assertNotSame(82, $uid, sprintf('%s: worker must not share the agent UID (82)', $file));
    }

    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function schedulerRunsAsNonRoot(string $file): void
    {
        $uid = $this->userUid($this->service($file, 'scheduler'));

        self::assertNotNull($uid, sprintf('%s: scheduler must set an explicit non-root user', $file));
        self::assertNotSame(0, $uid, sprintf('%s: scheduler must not run as root', $file));
    }

    /** @return iterable<string, array{string}> */
    public static function allComposeFileProvider(): iterable
    {
        yield 'local' => ['compose.yml'];
        yield 'stage' => ['compose.stage.yml'];
        yield 'live' => ['compose.live.yml'];
    }

    #[Test]
    #[DataProvider('composeFileProvider')]
    public function schedulerHasNoDockerAccess(string $file): void
    {
        $scheduler = $this->service($file, 'scheduler');

        self::assertArrayNotHasKey('group_add', $scheduler);
        self::assertNull($this->socketMount($scheduler), 'scheduler must not mount the Docker socket');
    }

    #[Test]
    #[DataProvider('composeFileProvider')]
    public function workerKeepsDockerAccess(string $file): void
    {
        $worker = $this->service($file, 'worker');

        self::assertArrayHasKey('group_add', $worker);
        self::assertNotNull($this->socketMount($worker), 'worker needs the Docker socket for the docker checks');
    }

    /** @return iterable<string, array{string}> */
    public static function composeFileProvider(): iterable
    {
        yield 'stage' => ['compose.stage.yml'];
        yield 'live' => ['compose.live.yml'];
    }

    /** @return array<string, mixed> */
    private function service(string $file, string $name): array
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 2).'/'.$file);
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'][$name] ?? null, sprintf('%s has no service "%s"', $file, $name));

        return $compose['services'][$name];
    }

    /**
     * Resolve the UID a service runs as from its compose `user:` entry.
     * Returns null when no user is set (would run as the image default — root here).
     *
     * @param array<string, mixed> $service
     */
    private function userUid(array $service): ?int
    {
        $user = $service['user'] ?? null;
        if (!is_string($user) || '' === $user) {
            return null;
        }

        $uidPart = explode(':', $user)[0];

        if ('root' === $uidPart) {
            return 0;
        }

        return is_numeric($uidPart) ? (int) $uidPart : null;
    }

    /** @param array<string, mixed> $service */
    private function socketMount(array $service): ?string
    {
        foreach ($service['volumes'] ?? [] as $volume) {
            if (is_string($volume) && str_contains($volume, 'docker.sock')) {
                return $volume;
            }
        }

        return null;
    }
}
