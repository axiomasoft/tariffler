<?php

declare(strict_types=1);

namespace Tariffler\Testkit;

use RuntimeException;
use Symfony\Component\Process\Process;

final class Barrier
{
    private int $offset = 0;

    public function __construct(private readonly Process $process, private readonly float $seconds = 5.0) {}

    public function awaitLine(string $pattern): string
    {
        $deadline = hrtime(true) + (int) ($this->seconds * 1_000_000_000);
        do {
            $running = $this->process->isRunning();
            $output = $this->process->getOutput();
            while (($end = strpos($output, "\n", $this->offset)) !== false) {
                $line = substr($output, $this->offset, $end - $this->offset);
                $this->offset = $end + 1;
                if (preg_match($pattern, $line) === 1) {
                    return $line;
                }
            }
            if ($running) {
                $this->process->checkTimeout();
                usleep(10000);
            }
        } while ($running && hrtime(true) < $deadline);

        throw new RuntimeException('Worker did not reach '.$pattern.': '.$this->process->getOutput().$this->process->getErrorOutput());
    }

    /** @param resource $input */
    public static function awaitSignal($input, string $expected, int $seconds = 10): void
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $blocking = stream_get_meta_data($input)['blocked'];
        stream_set_blocking($input, false);
        $line = '';
        try {
            while (! feof($input) && ($remaining = $deadline - hrtime(true)) > 0) {
                $line .= (string) fgets($input);
                if (str_ends_with($line, "\n")) {
                    if (rtrim($line, "\r\n") === $expected) {
                        return;
                    }
                    break;
                }
                $read = [$input];
                $write = $except = null;
                if (stream_select($read, $write, $except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1000)) !== 1) {
                    break;
                }
            }
        } finally {
            stream_set_blocking($input, $blocking);
        }

        throw new RuntimeException("Worker did not receive $expected.");
    }
}
