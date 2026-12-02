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
    public function proxyAllowlistPermitsOnlyTheCheckEndpoints(string $file): void
    {
        $get = $this->allowRegex($file, 'GET');
        $post = $this->allowRegex($file, 'POST');

        foreach (['/containers/my-app/json', '/v1.45/containers/my.app_1/json', '/exec/abc123/json'] as $path) {
            self::assertSame(1, preg_match($get, $path), sprintf('%s: GET %s must be allowed', $file, $path));
        }
        foreach (['/containers/json', '/images/json', '/containers/x/logs', '/info', '/containers/x/json?size=1', '/exec/abc/start'] as $path) {
            self::assertSame(0, preg_match($get, $path), sprintf('%s: GET %s must be rejected', $file, $path));
        }

        foreach (['/containers/my-app/exec', '/v1.45/containers/my-app/exec', '/exec/abc123/start'] as $path) {
            self::assertSame(1, preg_match($post, $path), sprintf('%s: POST %s must be allowed', $file, $path));
        }
        foreach (['/containers/create', '/containers/x/start', '/containers/x/stop', '/containers/x/kill', '/containers/x/restart', '/exec/abc/resize', '/containers/x/exec/y'] as $path) {
            self::assertSame(0, preg_match($post, $path), sprintf('%s: POST %s must be rejected', $file, $path));
        }
    }

    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function proxyAllowsNoMethodsBesidesGetAndPost(string $file): void
    {
        $methods = [];
        foreach ($this->proxyCommand($file) as $argument) {
            if (1 === preg_match('/^-allow([A-Z]+)=/', $argument, $m)) {
                $methods[] = $m[1];
            }
        }
        sort($methods);

        self::assertSame(['GET', 'POST'], $methods, sprintf('%s: the proxy must allow only GET and POST', $file));
    }

    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function dockerProxyNetworkIsInternalAndOnlyTheWorkerJoinsIt(string $file): void
    {
        $compose = $this->compose($file);
        $networks = $compose['networks'] ?? [];
        self::assertIsArray($networks);
        self::assertIsArray($networks['docker_proxy'] ?? null, sprintf('%s: docker_proxy network missing', $file));
        self::assertTrue($networks['docker_proxy']['internal'] ?? false, sprintf('%s: docker_proxy must be internal', $file));

        foreach ($compose['services'] as $name => $service) {
            $joined = is_array($service) && in_array('docker_proxy', (array) ($service['networks'] ?? []), true);
            self::assertSame(
                in_array($name, ['worker', 'docker-proxy'], true),
                $joined,
                sprintf('%s: only worker and docker-proxy may join docker_proxy (service "%s")', $file, $name),
            );
        }
    }

    #[Test]
    public function entrypointsSetAGroupWritableUmask(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (['bin/console', 'public/index.php'] as $entrypoint) {
            self::assertStringContainsString(
                'umask(0002);',
                (string) file_get_contents($root.'/'.$entrypoint),
                sprintf('%s must set umask(0002) so files shared across app/worker/scheduler UIDs stay group-writable', $entrypoint),
            );
        }
    }

    /** @return iterable<string, array{string}> */
    public static function composeFileProvider(): iterable
    {
        yield 'stage' => ['compose.stage.yml'];
        yield 'live' => ['compose.live.yml'];
    }

    /** @return list<string> */
    private function proxyCommand(string $file): array
    {
        $command = $this->service($file, 'docker-proxy')['command'] ?? [];
        self::assertIsArray($command);

        return array_values(array_map('strval', $command));
    }

    /** The proxy's -allow<METHOD> regex as a PCRE pattern; compose's `$$` escape is a literal `$`. */
    private function allowRegex(string $file, string $method): string
    {
        foreach ($this->proxyCommand($file) as $argument) {
            if (str_starts_with($argument, '-allow'.$method.'=')) {
                return '#'.str_replace('$$', '$', substr($argument, strlen('-allow'.$method.'='))).'#';
            }
        }

        self::fail(sprintf('%s: proxy has no -allow%s', $file, $method));
    }

    /** @return array{services: array<string, mixed>, networks?: mixed} */
    private function compose(string $file): array
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 2).'/'.$file);
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'] ?? null);

        /* @var array{services: array<string, mixed>, networks?: mixed} $compose */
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
