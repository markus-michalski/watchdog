<?php

declare(strict_types=1);

namespace App\Tests\Unit\Check;

use App\Check\DockerCheck;
use App\Entity\Client;
use App\Entity\SiteCheck;
use App\Enum\CheckStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DockerCheckTest extends TestCase
{
    #[Test]
    public function testGetTypeReturnsDocker(): void
    {
        self::assertSame('docker', (new DockerCheck())->getType());
    }

    #[Test]
    public function testGetLabelReturnsDockerContainerHealth(): void
    {
        self::assertSame('Docker Container Health', (new DockerCheck())->getLabel());
    }

    #[Test]
    public function testRunWithEmptyContainerNameReturnsUnknownStatus(): void
    {
        $check = $this->createSiteCheck(['container_name' => '']);

        $result = (new DockerCheck())->run($check);

        self::assertSame(CheckStatus::Unknown, $result->getStatus());
        self::assertSame('No container_name configured', $result->getMessage());
    }

    #[Test]
    public function testRunWithMissingDockerSocketReturnsUnknownStatus(): void
    {
        if (file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('Docker socket exists on this host; cannot test the missing-socket branch.');
        }

        $check = $this->createSiteCheck(['container_name' => 'my-app']);

        $result = (new DockerCheck())->run($check);

        self::assertSame(CheckStatus::Unknown, $result->getStatus());
        self::assertStringContainsString('Docker socket not available', (string) $result->getMessage());
    }

    #[Test]
    public function testRunReportsConfiguredSocketPathWhenMissing(): void
    {
        $socketPath = sys_get_temp_dir().'/watchdog-missing-'.uniqid().'/docker.sock';
        $check = $this->createSiteCheck(['container_name' => 'my-app']);

        $result = (new DockerCheck($socketPath))->run($check);

        self::assertSame(CheckStatus::Unknown, $result->getStatus());
        self::assertSame('Docker socket not available at '.$socketPath, (string) $result->getMessage());
    }

    #[Test]
    public function testRunConnectsToConfiguredSocket(): void
    {
        $fake = new FakeDockerSocket();
        try {
            $socketPath = $fake->start([
                'GET /containers/my-app/json' => [200, '{"State":{"Running":true,"Health":{"Status":"healthy"}}}'],
            ], 1);

            $result = (new DockerCheck($socketPath))->run($this->createSiteCheck(['container_name' => 'my-app']));

            self::assertSame(CheckStatus::Ok, $result->getStatus());
            self::assertSame('healthy', $result->getMessage());
            self::assertSame(['GET /containers/my-app/json HTTP/1.0'], $fake->requests());
        } finally {
            $fake->stop();
        }
    }

    #[Test]
    public function testRunConnectsOverTcpToTheProxy(): void
    {
        $fake = new FakeDockerSocket();
        try {
            $endpoint = $fake->startTcp([
                'GET /containers/my-app/json' => [200, '{"State":{"Running":true,"Health":{"Status":"healthy"}}}'],
            ], 1);

            self::assertStringStartsWith('tcp://', $endpoint);

            $result = (new DockerCheck($endpoint))->run($this->createSiteCheck(['container_name' => 'my-app']));

            self::assertSame(CheckStatus::Ok, $result->getStatus());
            self::assertSame('healthy', $result->getMessage());
            self::assertSame(['GET /containers/my-app/json HTTP/1.0'], $fake->requests());
        } finally {
            $fake->stop();
        }
    }

    #[Test]
    public function testDefaultSocketPathIsTheDockerSocket(): void
    {
        $property = new \ReflectionProperty(DockerCheck::class, 'dockerSocketPath');

        self::assertSame('/var/run/docker.sock', $property->getValue(new DockerCheck()));
    }

    private function createSiteCheck(array $config): SiteCheck
    {
        $check = new SiteCheck();
        $check->setClient(new Client());
        $check->setType('docker');
        $check->setConfig($config);

        return $check;
    }
}
