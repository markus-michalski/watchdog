<?php

declare(strict_types=1);

namespace App\Tests\Unit\Check;

/**
 * Minimal Docker-API stand-in listening on a unix socket in a child PHP process.
 *
 * A single-process fake cannot work: the checks block reading the response, so the server
 * has to run elsewhere. Each connection is answered from a route table keyed by the start of
 * the request line ("GET /containers/x/json"); unknown requests get a 404.
 */
final class FakeDockerSocket
{
    private const SERVER_SCRIPT = <<<'PHP'
        <?php
        [, $sock, $routesJson, $log, $max] = $argv;
        $routes = json_decode($routesJson, true);
        $srv = stream_socket_server('unix://'.$sock, $errno, $errstr);
        for ($i = 0; $i < (int) $max; ++$i) {
            $c = @stream_socket_accept($srv, 10);
            if (false === $c) {
                break;
            }
            $req = '';
            while (!str_contains($req, "\r\n\r\n")) {
                $d = fread($c, 8192);
                if (false === $d || '' === $d) {
                    break;
                }
                $req .= $d;
            }
            [$head, $body] = explode("\r\n\r\n", $req, 2) + [1 => ''];
            if (1 === preg_match('/Content-Length: (\d+)/i', $head, $m)) {
                while (strlen($body) < (int) $m[1]) {
                    $d = fread($c, 8192);
                    if (false === $d || '' === $d) {
                        break;
                    }
                    $body .= $d;
                }
            }
            $line = strtok($head, "\r\n");
            file_put_contents($log, $line."\n", FILE_APPEND);
            $resp = "HTTP/1.0 404 Not Found\r\n\r\n";
            foreach ($routes as $prefix => [$status, $payload]) {
                if (str_starts_with((string) $line, $prefix)) {
                    $resp = "HTTP/1.0 $status X\r\nContent-Type: application/json\r\n\r\n".$payload;
                    break;
                }
            }
            fwrite($c, $resp);
            fclose($c);
        }
        PHP;

    /** @var resource|null */
    private $process;

    private string $socketPath = '';
    private string $scriptPath = '';
    private string $logPath = '';

    /**
     * @param array<string, array{0: int, 1: string}> $routes request-line prefix => [status, body]
     */
    public function start(array $routes, int $connections): string
    {
        $id = bin2hex(random_bytes(6));
        $this->socketPath = sys_get_temp_dir().'/wd-'.$id.'.sock';
        $this->scriptPath = sys_get_temp_dir().'/wd-'.$id.'.php';
        $this->logPath = sys_get_temp_dir().'/wd-'.$id.'.log';
        file_put_contents($this->scriptPath, self::SERVER_SCRIPT);

        $process = proc_open(
            [PHP_BINARY, $this->scriptPath, $this->socketPath, json_encode($routes, JSON_THROW_ON_ERROR), $this->logPath, (string) $connections],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start fake Docker socket server');
        }
        $this->process = $process;

        $deadline = microtime(true) + 5;
        while (!file_exists($this->socketPath)) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('Fake Docker socket did not come up');
            }
            usleep(20_000);
        }

        return $this->socketPath;
    }

    /** @return list<string> request lines in arrival order */
    public function requests(): array
    {
        if (!is_file($this->logPath)) {
            return [];
        }

        return array_values(array_filter(explode("\n", (string) file_get_contents($this->logPath))));
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
        foreach ([$this->socketPath, $this->scriptPath, $this->logPath] as $file) {
            if ('' !== $file && file_exists($file)) {
                @unlink($file);
            }
        }
    }
}
