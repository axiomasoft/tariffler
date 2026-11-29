<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Meters;

use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final readonly class Barrier
{
    public Process $process;

    public int $pid;

    private InputStream $input;

    public function __construct(string $schema, string ...$args)
    {
        $this->input = new InputStream;
        $this->process = new Process([PHP_BINARY, __DIR__.'/meter-worker.php', $schema, ...$args], timeout: 15);
        $this->process->setInput($this->input);
        $this->process->start();
        Assert::assertTrue($this->process->waitUntil(
            static fn (string $type, string $output): bool => $type === Process::OUT && ctype_digit(trim($output)),
        ), $this->process->getErrorOutput());
        $this->pid = (int) trim($this->process->getOutput());
    }

    public function signal(string $phase): void
    {
        $this->input->write($phase."\n");
    }

    public function await(string $phase): void
    {
        Assert::assertTrue($this->process->waitUntil(
            static fn (string $type, string $output): bool => $type === Process::OUT && trim($output) === $phase,
        ), $this->process->getErrorOutput());
    }

    public function awaitLock(PostgresConnection $observer, string $query): void
    {
        $deadline = microtime(true) + 4;
        do {
            $waiting = $observer->selectOne('SELECT wait_event_type, query FROM pg_stat_activity WHERE pid = ?', [$this->pid], false);
            if ($waiting?->wait_event_type === 'Lock' && str_contains($waiting->query, $query)) {
                return;
            }
            usleep(10000);
        } while ($this->process->isRunning() && microtime(true) < $deadline);
        Assert::fail('Worker did not contend on '.$query.'. '.$this->process->getErrorOutput());
    }

    /** @return array<string, mixed> */
    public function result(): array
    {
        $this->input->close();
        Assert::assertSame(0, $this->process->wait(), $this->process->getErrorOutput());
        $lines = explode("\n", trim($this->process->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
