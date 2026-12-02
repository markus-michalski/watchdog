<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Check\DockerCheck;
use App\Check\DockerExecCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The Docker API endpoint of the docker / docker_exec checks comes from DOCKER_SOCKET_PATH
 * (default /var/run/docker.sock) via the container, not from the constructor default.
 *
 * @see https://github.com/markus-michalski/watchdog/issues/131
 */
final class DockerSocketWiringTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['DOCKER_SOCKET_PATH'], $_ENV['DOCKER_SOCKET_PATH']);
        putenv('DOCKER_SOCKET_PATH');
        parent::tearDown();
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('checkProvider')]
    public function containerInjectsTheDefaultEndpointWhenTheEnvVarIsUnset(string $class): void
    {
        self::bootKernel();

        self::assertSame('/var/run/docker.sock', $this->socketPathOf(self::getContainer()->get($class)));
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('checkProvider')]
    public function containerInjectsTheEndpointFromTheEnvVar(string $class): void
    {
        $_SERVER['DOCKER_SOCKET_PATH'] = $_ENV['DOCKER_SOCKET_PATH'] = '/run/docker-proxy/docker.sock';
        self::bootKernel();

        self::assertSame('/run/docker-proxy/docker.sock', $this->socketPathOf(self::getContainer()->get($class)));
    }

    /** @return iterable<string, array{class-string}> */
    public static function checkProvider(): iterable
    {
        yield 'DockerCheck' => [DockerCheck::class];
        yield 'DockerExecCheck' => [DockerExecCheck::class];
    }

    private function socketPathOf(object $check): mixed
    {
        return (new \ReflectionProperty($check, 'dockerSocketPath'))->getValue($check);
    }
}
