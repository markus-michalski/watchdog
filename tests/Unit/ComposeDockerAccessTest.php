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
 * @see https://github.com/markus-michalski/watchdog/issues/132
 */
final class ComposeDockerAccessTest extends TestCase
{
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
