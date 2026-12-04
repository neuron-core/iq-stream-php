<?php

declare(strict_types=1);

namespace IQStream\Tests\Support;

use IQStream\ServerUrl;
use RuntimeException;

use function array_filter;
use function array_values;
use function fclose;
use function fgets;
use function file_get_contents;
use function implode;
use function is_array;
use function is_resource;
use function preg_match;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function unserialize;

use const PHP_BINARY;

/**
 * Runs tests/Fixtures/fake-server.php in a process of its own, so that the client under test can block on its
 * sockets while the server plays its scenario.
 */
final class FakeServer
{
    private function __construct(
        public readonly int $port,
        private readonly string $record,
        private readonly mixed $process,
        /** @var array<int, resource> */
        private readonly array $pipes
    ) {
    }

    public static function start(string $scenario): self
    {
        $record = (string) tempnam(sys_get_temp_dir(), 'iq-fake-');
        $command = [PHP_BINARY, __DIR__ . '/../Fixtures/fake-server.php', $scenario, $record];

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the fake server.');
        }

        $line = (string) fgets($pipes[1]);
        if (preg_match('/^PORT (\d+)$/', trim($line), $match) !== 1) {
            throw new RuntimeException('The fake server did not start: ' . stream_get_contents($pipes[2]));
        }

        return new self((int) $match[1], $record, $process, $pipes);
    }

    public function url(): ServerUrl
    {
        return ServerUrl::parse("http://127.0.0.1:{$this->port}");
    }

    /** Waits for the scenario to end, and returns every byte the server read. */
    public function received(): string
    {
        return implode('', $this->connections());
    }

    /**
     * Waits for the scenario to end, and returns the bytes the server read on each connection, in order.
     *
     * @return list<string>
     */
    public function connections(): array
    {
        $this->stop();
        $connections = unserialize((string) file_get_contents($this->record), ['allowed_classes' => false]);
        @unlink($this->record);

        return is_array($connections) ? array_values(array_filter($connections, is_string(...))) : [];
    }

    public function __destruct()
    {
        $this->stop();
        @unlink($this->record);
    }

    private function stop(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
    }
}
