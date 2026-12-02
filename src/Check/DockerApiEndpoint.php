<?php

declare(strict_types=1);

namespace App\Check;

/**
 * The Docker API endpoint used by the docker / docker_exec checks.
 *
 * Accepts either a unix socket (a bare filesystem path or a unix:// URL) or a TCP endpoint
 * (tcp://host:port). The TCP form is how the worker reaches the Docker socket proxy on stage
 * and live instead of mounting the raw socket — see epic #127 / issue #134.
 *
 * The value comes from DOCKER_SOCKET_PATH (config/services.yaml).
 */
final class DockerApiEndpoint
{
    private function __construct(
        /** Address passed to stream_socket_client(). */
        public readonly string $streamAddress,
        /** Filesystem path for a unix socket; null for a TCP endpoint. */
        public readonly ?string $socketFilePath,
        /** Human-readable endpoint for status messages. */
        public readonly string $label,
    ) {
    }

    public static function fromString(string $value): self
    {
        $value = trim($value);

        if (str_starts_with($value, 'tcp://')) {
            return new self($value, null, $value);
        }

        $path = str_starts_with($value, 'unix://') ? substr($value, 7) : $value;

        return new self('unix://'.$path, $path, $path);
    }

    /**
     * A unix socket can be probed as a file before connecting. A TCP endpoint cannot, so its
     * reachability is decided by the connection attempt itself (this returns true for TCP).
     */
    public function isReachable(): bool
    {
        return null === $this->socketFilePath || file_exists($this->socketFilePath);
    }
}
