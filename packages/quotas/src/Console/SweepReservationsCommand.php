<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Console;

use Illuminate\Console\Command;

final class SweepReservationsCommand extends Command
{
    protected $signature = 'tariffler:sweep-reservations {--limit=100}';

    protected $description = 'Expire held reservations and flag expired dispatches for reconciliation';

    public function handle(SweepReservations $sweep): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false) {
            $this->error('The limit must be a positive integer.');

            return self::INVALID;
        }
        $this->info(sprintf('Processed %d reservations.', count($sweep($limit))));

        return self::SUCCESS;
    }
}
