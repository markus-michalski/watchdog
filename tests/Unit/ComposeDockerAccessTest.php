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

    /**
     * By default (docker_exec opt-in disabled, issue #135) the base compose files run the proxy
     * read-only: GET is limited to the container inspect the `docker` check needs, and no write
     * method is allowed at all — so the `exec` endpoints (arbitrary command execution) are rejected.
     */
    #[Test]
    #[DataProvider('allComposeFileProvider')]
    public function baseProxyAllowlistIsReadOnly(string $file): void
    {
        $get = $this->allowRegex($file, 'GET');

        foreach (['/containers/my-app/json', '/v1.45/containers/my.app_1/json'] as $path) {
            self::assertSame(1, preg_match($get, $path), sprintf('%s: GET %s must be allowed', $file, $path));
        }
        // Exec inspect belongs to docker_exec; it must be rejected while exec is opt-out.
        foreach (['/containers/json', '/images/json', '/containers/x/logs', '/info', '/containers/x/json?size=1', '/exec/abc/start', '/exec/abc123/json'] as $path) {
            self::assertSame(0, preg_match($get, $path), sprintf('%s: GET %s must be rejected', $file, $path));
        }

        // No write method is allowlisted by default, so the proxy rejects every exec/write request.
        self::assertNull($this->allowRegexOrNull($file, 'POST'), sprintf('%s: the base proxy must not allow POST (docker_exec opt-in)', $file));
        self::assertSame(['GET'], $this->allowedMethods($this->proxyCommand($file)), sprintf('%s: the base proxy must allow only GET', $file));
    }

    /**
     * The opt-in overlay (compose.docker-exec.yml, issue #135) restores the exec profile: GET also
     * allows the exec inspect and POST allows exactly the two exec endpoints the docker_exec check
     * uses — and nothing else (no container create/start/stop/kill/restart).
     */
    #[Test]
    public function execOverlayEnablesTheExecEndpoints(): void
    {
        $command = $this->execOverlayProxyCommand();
        self::assertNotEmpty($command);

        // compose replaces a `command` list wholesale, so the overlay must hold exactly one
        // allowlist per method (no leftover read-only entry) and keep the base's other arguments.
        self::assertCount(1, array_filter($command, static fn (string $a): bool => str_starts_with($a, '-allowGET=')), 'overlay: exactly one -allowGET');
        self::assertCount(1, array_filter($command, static fn (string $a): bool => str_starts_with($a, '-allowPOST=')), 'overlay: exactly one -allowPOST');
        self::assertSame(
            $this->nonAllowArguments($this->proxyCommand('compose.live.yml')),
            $this->nonAllowArguments($command),
            'overlay must keep the base proxy arguments (-listenip, -allowfrom) it replaces',
        );
        self::assertContains('-listenip=0.0.0.0', $command);
        self::assertContains('-allowfrom=0.0.0.0/0', $command);

        $get = '#'.str_replace('$$', '$', $this->allowArg($command, 'GET')).'#';
        $post = '#'.str_replace('$$', '$', $this->allowArg($command, 'POST')).'#';

        foreach (['/containers/my-app/json', '/v1.45/containers/my.app_1/json', '/exec/abc123/json'] as $path) {
            self::assertSame(1, preg_match($get, $path), sprintf('overlay: GET %s must be allowed', $path));
        }
        // The widened GET must not leak container enumeration, images, logs or the exec start.
        foreach (['/containers/json', '/images/json', '/containers/x/logs', '/info', '/containers/x/json?size=1', '/exec/abc/start'] as $path) {
            self::assertSame(0, preg_match($get, $path), sprintf('overlay: GET %s must be rejected', $path));
        }
        foreach (['/containers/my-app/exec', '/v1.45/containers/my-app/exec', '/exec/abc123/start'] as $path) {
            self::assertSame(1, preg_match($post, $path), sprintf('overlay: POST %s must be allowed', $path));
        }
        foreach (['/containers/create', '/containers/x/start', '/containers/x/stop', '/containers/x/kill', '/containers/x/restart', '/exec/abc/resize', '/containers/x/exec/y'] as $path) {
            self::assertSame(0, preg_match($post, $path), sprintf('overlay: POST %s must be rejected', $path));
        }

        self::assertSame(['GET', 'POST'], $this->allowedMethods($command), 'overlay: the exec proxy must allow only GET and POST');
    }

    /**
     * The overlay must only widen the proxy command — it must not reintroduce raw Docker access
     * (a socket mount, the Docker group) on any service, which would defeat the proxy entirely.
     */
    #[Test]
    public function execOverlayOnlyOverridesTheProxyCommand(): void
    {
        $overlay = $this->compose('compose.docker-exec.yml');

        self::assertSame(['docker-proxy'], array_keys($overlay['services']), 'the overlay must touch only the docker-proxy service');

        $proxy = $overlay['services']['docker-proxy'];
        self::assertIsArray($proxy);
        self::assertSame(['command'], array_keys($proxy), 'the overlay must override only the proxy command');

        foreach ($overlay['services'] as $name => $service) {
            self::assertNull($this->socketMount(is_array($service) ? $service : []), sprintf('overlay: service "%s" must not mount the Docker socket', $name));
            self::assertArrayNotHasKey('group_add', is_array($service) ? $service : [], sprintf('overlay: service "%s" must not add the Docker group', $name));
        }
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

    /**
     * The opt-in switch lives in the Makefile: DOCKER_EXEC=1 must add the overlay, anything else
     * must not, and every compose invocation (stage, live, local) must carry the flag.
     */
    #[Test]
    public function makefileDockerExecFlagAddsTheOverlayOnlyWhenEnabled(): void
    {
        $makefile = (string) file_get_contents(dirname(__DIR__, 2).'/Makefile');

        self::assertSame(
            1,
            preg_match('/^DOCKER_EXEC_FLAG\s*:=\s*\$\(if \$\(filter ([^,)]+),\$\(DOCKER_EXEC\)\),-f compose\.docker-exec\.yml,\)\s*$/m', $makefile, $m),
            'DOCKER_EXEC_FLAG must add -f compose.docker-exec.yml only when DOCKER_EXEC is truthy',
        );
        $truthy = preg_split('/\s+/', trim($m[1]));
        self::assertIsArray($truthy);
        self::assertContains('1', $truthy);
        self::assertNotContains('0', $truthy, 'DOCKER_EXEC=0 must not enable exec');
        self::assertNotContains('', $truthy, 'an empty DOCKER_EXEC must not enable exec');

        foreach (['DC', 'DC_LIVE', 'DC_LOCAL'] as $variable) {
            self::assertSame(
                1,
                preg_match('/^'.$variable.'\s*:=\s*docker compose -f compose[a-z.]*\.yml\b[^\n]*\$\(DOCKER_EXEC_FLAG\)/m', $makefile),
                sprintf('%s must include $(DOCKER_EXEC_FLAG)', $variable),
            );
        }

        self::assertFileExists(dirname(__DIR__, 2).'/compose.docker-exec.yml');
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
        $regex = $this->allowRegexOrNull($file, $method);
        if (null === $regex) {
            self::fail(sprintf('%s: proxy has no -allow%s', $file, $method));
        }

        return $regex;
    }

    /** Like allowRegex(), but returns null when the method is not allowlisted (rejected). */
    private function allowRegexOrNull(string $file, string $method): ?string
    {
        $raw = $this->allowArgOrNull($this->proxyCommand($file), $method);

        return null === $raw ? null : '#'.str_replace('$$', '$', $raw).'#';
    }

    /**
     * The raw -allow<METHOD> regex argument value from a proxy command, or null when absent.
     *
     * @param list<string> $command
     */
    private function allowArgOrNull(array $command, string $method): ?string
    {
        foreach ($command as $argument) {
            if (str_starts_with($argument, '-allow'.$method.'=')) {
                return substr($argument, strlen('-allow'.$method.'='));
            }
        }

        return null;
    }

    /** @param list<string> $command */
    private function allowArg(array $command, string $method): string
    {
        $raw = $this->allowArgOrNull($command, $method);
        self::assertNotNull($raw, sprintf('proxy command has no -allow%s', $method));

        return $raw;
    }

    /**
     * The HTTP methods a proxy command allowlists, sorted.
     *
     * @param list<string> $command
     *
     * @return list<string>
     */
    private function allowedMethods(array $command): array
    {
        $methods = [];
        foreach ($command as $argument) {
            if (1 === preg_match('/^-allow([A-Z]+)=/', $argument, $m)) {
                $methods[] = $m[1];
            }
        }
        sort($methods);

        return $methods;
    }

    /** The docker-proxy command list from the opt-in overlay. @return list<string> */
    private function execOverlayProxyCommand(): array
    {
        $command = $this->compose('compose.docker-exec.yml')['services']['docker-proxy']['command'] ?? [];
        self::assertIsArray($command);

        return array_values(array_map('strval', $command));
    }

    /**
     * The proxy arguments that are not an -allow<METHOD> allowlist.
     *
     * @param list<string> $command
     *
     * @return list<string>
     */
    private function nonAllowArguments(array $command): array
    {
        return array_values(array_filter($command, static fn (string $a): bool => 1 !== preg_match('/^-allow[A-Z]+=/', $a)));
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
