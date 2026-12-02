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
 * The worker reaches the Docker API only through a socket proxy that forwards just the
 * endpoints the checks use; the raw socket and the Docker group live on the proxy, not the
 * worker.
 *
 * @see https://github.com/markus-michalski/watchdog/issues/132
 * @see https://github.com/markus-michalski/watchdog/issues/133
 * @see https://github.com/markus-michalski/watchdog/issues/134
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
    #[DataProvider('allComposeFileProvider')]
    public function workerDoesNotMountTheRawDockerSocket(string $file): void
    {
        $worker = $this->service($file, 'worker');

        self::assertNull($this->socketMount($worker), 'worker must not mount the raw Docker socket; it uses the proxy');
        self::assertArrayNotHasKey('group_add', $worker, 'worker must not be in the Docker group; only the proxy is');
    }

    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function workerReachesDockerThroughTheTcpProxy(string $file): void
    {
        $env = $this->service($file, 'worker')['environment'] ?? [];
        self::assertIsArray($env);
        $endpoint = $env['DOCKER_SOCKET_PATH'] ?? null;

        self::assertIsString($endpoint, sprintf('%s: worker must set DOCKER_SOCKET_PATH', $file));
        self::assertStringStartsWith('tcp://', $endpoint, 'worker must reach Docker over TCP (the proxy)');
    }

    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function onlyTheProxyMountsTheDockerSocket(string $file): void
    {
        $proxy = $this->service($file, 'docker-proxy');

        self::assertNotNull($this->socketMount($proxy), 'the proxy must mount the Docker socket');
        self::assertArrayHasKey('group_add', $proxy, 'the proxy needs the Docker group to reach the socket');
        self::assertArrayNotHasKey('ports', $proxy, 'the proxy must not publish ports; it is reachable only on the internal network');

        $compose = $this->compose($file);
        foreach ($compose['services'] as $name => $service) {
            if ('docker-proxy' === $name) {
                continue;
            }
            self::assertNull(
                $this->socketMount(is_array($service) ? $service : []),
                sprintf('%s: service "%s" must not mount the Docker socket', $file, $name),
            );
        }
    }

    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function proxyAllowlistPermitsOnlyReadsAndExecStart(string $file): void
    {
        $command = $this->service($file, 'docker-proxy')['command'] ?? [];
        self::assertIsArray($command);
        $joined = implode("\n", array_map('strval', $command));

        self::assertStringContainsString('-allowGET=', $joined);
        self::assertStringContainsString('-allowPOST=', $joined);
        // No write methods beyond the two exec POSTs: container create/start/stop/delete stay blocked.
        self::assertStringNotContainsString('-allowPUT=', $joined);
        self::assertStringNotContainsString('-allowDELETE=', $joined);
    }

    /** @return iterable<string, array{string}> */
    public static function composeFileProvider(): iterable
    {
        yield 'stage' => ['compose.stage.yml'];
        yield 'live' => ['compose.live.yml'];
    }

    /** @return array{services: array<string, mixed>} */
    private function compose(string $file): array
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 2).'/'.$file);
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'] ?? null);

        /* @var array{services: array<string, mixed>} $compose */
        return $compose;
    }

    /** @return array<string, mixed> */
    private function service(string $file, string $name): array
    {
        $services = $this->compose($file)['services'];
        self::assertIsArray($services[$name] ?? null, sprintf('%s has no service "%s"', $file, $name));

        return $services[$name];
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
