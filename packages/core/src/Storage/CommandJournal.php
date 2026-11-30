<?php

declare(strict_types=1);

namespace Tariffler\Core\Storage;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use LogicException;
use PDOException;
use stdClass;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Throwable;

/**
 * @phpstan-type JournalRow object{
 *     operation_key: string, source_key: string, input_digest: string, digest_version: int|string,
 *     result_code: string, result_ref: ?string,
 *     result_body: string, recorded_utc: string, policy_epoch: int|string|null
 * }&stdClass
 */
final class CommandJournal
{
    /** @internal */
    public const string UTC_FORMAT = 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"';

    /** @param callable(PostgresConnection): CommandEffect $callback */
    public function run(CommandIdentity $identity, callable $callback): CommandReceipt
    {
        return $this->execute($identity, $callback);
    }

    /**
     * @internal Compatibility for verified E1.2 catalog commands.
     *
     * @param  callable(PostgresConnection): CommandEffect  $callback
     * @param  callable(string, string): ?string  $legacyDigest  E1.2 digest using the recorded operation and source keys.
     */
    public function runCatalog(CommandIdentity $identity, callable $callback, callable $legacyDigest): CommandReceipt
    {
        return $this->execute($identity, $callback, $legacyDigest);
    }

    /**
     * @param  callable(PostgresConnection): CommandEffect  $callback
     * @param  (callable(string, string): ?string)|null  $legacyDigest
     */
    private function execute(CommandIdentity $identity, callable $callback, ?callable $legacyDigest = null): CommandReceipt
    {
        $database = CentralConnection::database();
        if ($database->transactionLevel() > 0) {
            return $this->participate($database, $identity, $callback, $legacyDigest);
        }

        return $this->standalone($identity, fn (PostgresConnection $db): CommandReceipt => $this->record($db, $identity, $callback, $legacyDigest));
    }

    /** @internal Run a participant with the standalone command retry policy.
     * @param  callable(PostgresConnection): CommandReceipt  $participant
     */
    public function standalone(CommandIdentity $identity, callable $participant): CommandReceipt
    {
        $database = CentralConnection::database();
        if ($database->transactionLevel() !== 0) {
            throw new LogicException('Standalone commands require an independent transaction.');
        }
        $attempts = Config::integer('tariffler.retry.max_attempts', 3);
        $backoff = Config::integer('tariffler.retry.backoff_ms', 25);
        if ($attempts < 1 || $backoff < 0) {
            throw new InvalidArgumentException('Tariffler retry needs positive attempts and nonnegative backoff.');
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $database->transaction(function () use ($database, $participant): CommandReceipt {
                    $database->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                    $this->setLockTimeout($database);

                    return $participant($database);
                });
            } catch (Throwable $exception) {
                if (! self::hasSqlState($exception, '40P01', '55P03')) {
                    throw $exception;
                }
                if ($attempt === $attempts) {
                    return $this->transient($identity, CommandResultCode::Busy);
                }
                usleep($backoff * 1000);
            }
        }
    }

    /**
     * Participate on the caller's connection. The owner decides whether to retry the whole transaction.
     *
     * @param  callable(PostgresConnection): CommandEffect  $callback
     */
    public function runInTransaction(PostgresConnection $database, CommandIdentity $identity, callable $callback): CommandReceipt
    {
        try {
            return $this->participate($database, $identity, $callback, null);
        } catch (DeadlockException $exception) {
            // Laravel wraps errors from nested transactions. Preserve the driver's SQLSTATE for the host.
            $cause = $exception;
            while ($cause instanceof DeadlockException && $cause->getPrevious() !== null) {
                $cause = $cause->getPrevious();
            }
            throw $cause;
        }
    }

    /**
     * @param  callable(PostgresConnection): CommandEffect  $callback
     * @param  (callable(string, string): ?string)|null  $legacyDigest
     */
    private function participate(PostgresConnection $database, CommandIdentity $identity, callable $callback, ?callable $legacyDigest): CommandReceipt
    {
        if ($database->transactionLevel() < 1) {
            throw new LogicException('A command participant requires an active transaction.');
        }

        return $database->transaction(function () use ($database, $identity, $callback, $legacyDigest): CommandReceipt {
            /** @var string $previous */
            $previous = $database->scalar("SELECT current_setting('lock_timeout')", [], false);
            $this->setLockTimeout($database);
            $receipt = $this->record($database, $identity, $callback, $legacyDigest);
            $database->selectOne("SELECT set_config('lock_timeout', ?, true)", [$previous], false);

            return $receipt;
        });
    }

    /** Read the committed outcome by key. A host authorizes the status request before calling storage. */
    public function lookup(CommandIdentity $identity): ?CommandReceipt
    {
        $database = CentralConnection::database(direct: true);
        if ($database->transactionLevel() !== 0) {
            throw new LogicException('Committed status requires a direct connection outside an active transaction.');
        }

        return $this->previous($database, $identity);
    }

    /**
     * @param  callable(PostgresConnection): CommandEffect  $callback
     * @param  (callable(string, string): ?string)|null  $legacyDigest
     */
    private function record(PostgresConnection $database, CommandIdentity $identity, callable $callback, ?callable $legacyDigest): CommandReceipt
    {
        if (Config::integer('tariffler.digest_version', 1) !== $identity->digestVersion) {
            throw new InvalidArgumentException('Unsupported configured Tariffler command digest version.');
        }
        if (Ref::isUuid($identity->source->externalId) || Ref::isUuid($identity->operationKey)) {
            $legacy = $this->previous($database, $identity, $legacyDigest);
            if ($legacy !== null) {
                return $legacy;
            }
        }
        $table = $database->getQueryGrammar()->wrapTable('trf_commands');
        $inserted = $database->affectingStatement(<<<SQL
            INSERT INTO $table (space_id, source_ref, command_kind, operation_key, input_digest,
                digest_version, result_code, recorded_at)
            VALUES (?, ?, ?, ?, ?, ?, 'busy', clock_timestamp())
            ON CONFLICT (space_id, source_key, command_kind, operation_key) DO NOTHING
            SQL, [
            $identity->space->externalId, $identity->source->key(), $identity->kind, $identity->operationKey,
            $identity->inputDigest, $identity->digestVersion,
        ]);

        if ($inserted === 0) {
            // PostgreSQL waits for the conflicting insert. A new READ COMMITTED statement sees its winner.
            $row = $this->read($database, $identity);
            if ($row === null) {
                throw new LogicException('The winning journal entry disappeared before it could be read.');
            }

            return $this->replay($identity, $row, $legacyDigest);
        }

        $effect = $callback($database);
        $recordedAt = $effect->recordedAt ?? self::now($database);
        $this->entry($database, $identity)->update([
            'result_code' => $effect->code->value,
            'result_ref' => Ref::normalizeId($effect->ref),
            'result_body' => CanonicalJson::encodeCommandResult($effect->body),
            'recorded_at' => CatalogStore::timestamp($recordedAt),
            'policy_epoch' => $effect->policyEpoch,
        ]);

        $row = $this->read($database, $identity);
        if ($row === null) {
            throw new LogicException('The completed journal entry disappeared before it could be read.');
        }

        return $this->replay($identity, $row, replayed: false);
    }

    /** @return JournalRow|null */
    private function read(PostgresConnection $database, CommandIdentity $identity): ?stdClass
    {
        /** @var JournalRow|null $row */
        $row = $this->withRecordingTime($this->entry($database, $identity))->first();

        return $row;
    }

    /** @param (callable(string, string): ?string)|null $legacyDigest */
    private function previous(PostgresConnection $database, CommandIdentity $identity, ?callable $legacyDigest = null): ?CommandReceipt
    {
        /** @var list<JournalRow> $matches */
        $matches = $this->withRecordingTime($this->entry($database, $identity, legacy: true))->limit(2)->get()->values()->all();

        return match (count($matches)) {
            0 => null,
            1 => $this->replay($identity, $matches[0], $legacyDigest),
            default => $this->transient($identity, CommandResultCode::IdempotencyConflict),
        };
    }

    private function withRecordingTime(Builder $query): Builder
    {
        return $query->select('*')->selectRaw("to_char(recorded_at AT TIME ZONE 'UTC', ?) AS recorded_utc", [self::UTC_FORMAT]);
    }

    /**
     * @param  JournalRow  $row
     * @param  (callable(string, string): ?string)|null  $legacyDigest
     */
    private function replay(CommandIdentity $identity, stdClass $row, ?callable $legacyDigest = null, bool $replayed = true): CommandReceipt
    {
        $code = CommandResultCode::from($row->result_code);
        if ((int) $row->digest_version !== $identity->digestVersion
            || (! hash_equals($row->input_digest, $identity->inputDigest)
                && ($code !== CommandResultCode::Succeeded || $legacyDigest === null
                    || ! hash_equals($row->input_digest, $legacyDigest($row->operation_key, $row->source_key) ?? '')))) {
            return $this->transient($identity, CommandResultCode::IdempotencyConflict);
        }
        if ($code === CommandResultCode::Busy) {
            return $this->transient($identity, $code);
        }
        /** @var array<string, mixed> $body */
        $body = json_decode($row->result_body, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

        return $this->receipt(
            $identity, $code, $replayed, new DateTimeImmutable($row->recorded_utc)->setTimezone(new DateTimeZone('UTC')),
            $row->result_ref, $body, $row->policy_epoch === null ? null : (int) $row->policy_epoch,
            $row->input_digest,
        );
    }

    private function entry(PostgresConnection $database, CommandIdentity $identity, bool $legacy = false): Builder
    {
        $query = $database->table('trf_commands')->useWritePdo()
            ->where('space_id', $identity->space->externalId)->where('command_kind', $identity->kind);
        if ($legacy) {
            RefKey::whereId($query, 'operation_key', $identity->operationKey);
        } else {
            $query->where('operation_key', $identity->operationKey);
        }

        return RefKey::where($query, 'source_key', $identity->source, $legacy);
    }

    private function transient(CommandIdentity $identity, CommandResultCode $code): CommandReceipt
    {
        return $this->receipt($identity, $code, false, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /** @param array<string, mixed> $body */
    private function receipt(
        CommandIdentity $identity,
        CommandResultCode $code,
        bool $replayed,
        DateTimeImmutable $recordedAt,
        ?string $ref = null,
        array $body = [],
        ?int $epoch = null,
        ?string $digest = null,
    ): CommandReceipt {
        return new CommandReceipt(
            $identity->space->externalId, $identity->source, $identity->kind, $identity->operationKey,
            $digest ?? $identity->inputDigest, $code, $replayed, $ref, $body, $recordedAt, $epoch,
        );
    }

    private function setLockTimeout(PostgresConnection $database): void
    {
        $timeout = Config::integer('tariffler.lock_timeout_ms', 2000);
        if ($timeout < 1) {
            throw new InvalidArgumentException('Tariffler lock timeout must be positive.');
        }
        $database->selectOne("SELECT set_config('lock_timeout', ?, true)", [$timeout.'ms'], false);
    }

    /** @internal */
    public static function now(PostgresConnection $database): DateTimeImmutable
    {
        /** @var string $now */
        $now = $database->scalar("SELECT to_char(clock_timestamp() AT TIME ZONE 'UTC', ?)", [self::UTC_FORMAT], false);

        return new DateTimeImmutable($now)->setTimezone(new DateTimeZone('UTC'));
    }

    /** @internal */
    public static function hasSqlState(Throwable $exception, string ...$states): bool
    {
        do {
            if ($exception instanceof PDOException && in_array((string) $exception->getCode(), $states, true)) {
                return true;
            }
        } while (($exception = $exception->getPrevious()) !== null);

        return false;
    }
}
