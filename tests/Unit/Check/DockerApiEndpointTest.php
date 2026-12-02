<?php

declare(strict_types=1);

namespace App\Tests\Unit\Check;

use App\Check\DockerApiEndpoint;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DockerApiEndpointTest extends TestCase
{
    #[Test]
    public function bareFilesystemPathIsAUnixSocket(): void
    {
        $endpoint = DockerApiEndpoint::fromString('/var/run/docker.sock');

        self::assertSame('unix:///var/run/docker.sock', $endpoint->streamAddress);
        self::assertSame('/var/run/docker.sock', $endpoint->socketFilePath);
        self::assertSame('/var/run/docker.sock', $endpoint->label);
    }

    #[Test]
    public function unixSchemeIsStrippedForTheFilePath(): void
    {
        $endpoint = DockerApiEndpoint::fromString('unix:///run/docker-proxy/docker.sock');

        self::assertSame('unix:///run/docker-proxy/docker.sock', $endpoint->streamAddress);
        self::assertSame('/run/docker-proxy/docker.sock', $endpoint->socketFilePath);
    }

    #[Test]
    public function tcpEndpointHasNoSocketFileAndIsAlwaysReachable(): void
    {
        $endpoint = DockerApiEndpoint::fromString('tcp://docker-proxy:2375');

        self::assertSame('tcp://docker-proxy:2375', $endpoint->streamAddress);
        self::assertNull($endpoint->socketFilePath);
        self::assertSame('tcp://docker-proxy:2375', $endpoint->label);
        self::assertTrue($endpoint->isReachable(), 'a TCP endpoint cannot be probed as a file, so reachability defers to the connect');
    }

    #[Test]
    public function unixSocketReachabilityReflectsTheFile(): void
    {
        $missing = sys_get_temp_dir().'/watchdog-missing-'.uniqid().'.sock';
        self::assertFalse(DockerApiEndpoint::fromString($missing)->isReachable());

        $existing = tempnam(sys_get_temp_dir(), 'watchdog-endpoint-');
        self::assertIsString($existing);
        try {
            self::assertTrue(DockerApiEndpoint::fromString($existing)->isReachable());
        } finally {
            @unlink($existing);
        }
    }
}
