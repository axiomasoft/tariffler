<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Coverage;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Throwable;

final readonly class SetCoverage
{
    public const string ACTION = 'set_coverage';

    public function __construct(private CatalogStore $catalog, private CoverageStore $store) {}

    /** The host grants this exact edge, including its relationship, funding, window and right to delegate. */
    public function setCoverage(string $key, int $expectedRevision, CoverageEdge $edge, CoveragePeriod $valid, AdminProof $evidence): CatalogResult
    {
        if ($key === '' || $expectedRevision < 0 || ! Ref::isUuid($evidence->spaceId)) {
            throw new InvalidArgumentException('Coverage requires a key, space UUID and nonnegative expected revision.');
        }
        $key = Ref::normalizeId($key);
        $input = self::input($edge, $valid);
        $database = $this->catalog->connection();
        $write = fn (): CatalogResult => $this->catalog->mutate(
            $evidence->spaceId, $evidence, self::ACTION, $key, $evidence->operationKey, $expectedRevision, $input,
            fn (PostgresConnection $connection, int $epoch, string $recordedAt): string => $this->store->replace(
                $connection, $evidence->spaceId, $key, $expectedRevision, $edge, $valid, $epoch, $recordedAt,
            ),
        );

        if ($database->transactionLevel() > 0) {
            return $this->fenced($database, $evidence->spaceId, $write);
        }

        $attempts = Config::integer('tariffler.retry.max_attempts', 3);
        $backoff = Config::integer('tariffler.retry.backoff_ms', 25);
        if ($attempts < 1 || $backoff < 0) {
            throw new InvalidArgumentException('Tariffler retry needs positive attempts and nonnegative backoff.');
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->fenced($database, $evidence->spaceId, $write);
            } catch (Throwable $exception) {
                if (! CommandJournal::hasSqlState($exception, '40P01', '55P03')) {
                    throw $exception;
                }
                if ($attempt === $attempts) {
                    return new CatalogResult(rejection: CommandResultCode::Busy->value);
                }
                usleep($backoff * 1000);
            }
        }
    }

    /** @return array<string, bool|int|string|null> Pass to AdminProof::digest(). */
    public static function input(CoverageEdge $edge, CoveragePeriod $valid): array
    {
        return ['valid' => $valid->range, ...$edge->fields()];
    }

    /** @param callable(): CatalogResult $write */
    private function fenced(PostgresConnection $database, string $spaceId, callable $write): CatalogResult
    {
        $ownsTransaction = $database->transactionLevel() === 0;

        return $database->transaction(static function () use ($database, $spaceId, $write, $ownsTransaction): CatalogResult {
            if ($ownsTransaction) {
                $database->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            $timeout = Config::integer('tariffler.lock_timeout_ms', 2000);
            if ($timeout < 0) {
                throw new InvalidArgumentException('Tariffler lock timeout must be nonnegative.');
            }
            /** @var string $previous */
            $previous = $database->scalar("SELECT current_setting('lock_timeout')", [], false);
            $database->selectOne("SELECT set_config('lock_timeout', ?, true)", [$timeout.'ms'], false);
            // Acquire the space lock before the journal insert takes an FK key-share lock.
            $database->table('trf_spaces')->where('id', $spaceId)->lockForUpdate()->first(['id']);
            $result = $write();
            $database->selectOne("SELECT set_config('lock_timeout', ?, true)", [$previous], false);

            return $result;
        });
    }
}
