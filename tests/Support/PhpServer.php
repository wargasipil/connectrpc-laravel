<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Support;

/**
 * Runs the test app (tests/Server/index.php) under PHP's built-in server on
 * 127.0.0.1, for tests over real HTTP.
 */
final class PhpServer
{
    /** @var resource|null */
    private $process;

    public readonly string $url;

    /**
     * @param array<string, string> $env
     */
    public function __construct(array $env = [])
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('cannot find a free port');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        $this->url = 'http://127.0.0.1:'.$port;

        $root = dirname(__DIR__, 2);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, $root.'/tests/Server/index.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $root,
            $env + getenv(),
        );
        if ($process === false) {
            throw new \RuntimeException('cannot start php -S');
        }
        $this->process = $process;

        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $connection = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 0.2);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }
        $this->stop();
        throw new \RuntimeException('php -S did not start on port '.$port);
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
