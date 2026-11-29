<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Storage\CommandJournal;

/**
 * @internal
 *
 * @phpstan-type HeadRow stdClass&object{epoch: int|string, observed_through: int|string,
 *     blocked: bool|'0'|'1', stream_gap: bool|'0'|'1', proof_policy_version: string}
 */
final class AuthorityHeads
{
    public const string STREAM_SCOPE_KEY = '*';

    public static function query(
        PostgresConnection $database,
        string $spaceId,
        Ref $authority,
        Ref $stream,
        AuthorityHeadKind $kind,
        string $scopeKey,
    ): Builder {
        return $database->table('trf_authority_heads')->useWritePdo()->where('space_id', $spaceId)
            ->whereRaw('authority_key = (?::jsonb)::text', [$authority->key()])
            ->whereRaw('stream_scope_key = (?::jsonb)::text', [$stream->key()])
            ->where('head_kind', $kind->value)->where('scope_key', $scopeKey);
    }

    public static function key(Ref $authority, Ref $stream, AuthorityHeadKind $kind, string $scopeKey): string
    {
        return CanonicalJson::encode([$authority->key(), $stream->key(), $kind->value, $scopeKey]);
    }

    /** @return HeadRow|null */
    public static function current(Builder $query, ?string $lock = null): ?stdClass
    {
        if ($lock !== null) {
            $query->lock($lock);
        }

        /** @var HeadRow|null */
        return $query->first();
    }

    /**
     * @return array{head_key: string, head: array{epoch: int|string, observed_through: int|string,
     *     blocked: bool, stream_gap: bool, proof_policy_version: string}, gap_target: int|string}|null
     */
    public static function recordedHead(PostgresConnection $database, string $spaceId, string $key, int $epoch): ?array
    {
        /** @var string|null $body */
        $body = $database->table('trf_commands')->useWritePdo()->where('space_id', $spaceId)
            ->where('command_kind', ApplyAuthorityChange::ACTION)->where('policy_epoch', '<=', $epoch)
            ->whereRaw("result_body->>'head_key' = ?", [$key])
            ->orderByDesc('policy_epoch')->value('result_body');

        /** @var array{head_key: string, head: array{epoch: int|string, observed_through: int|string, blocked: bool,
         *     stream_gap: bool, proof_policy_version: string}, gap_target: int|string}|null
         */
        return $body === null ? null : json_decode($body, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    public static function binds(AuthorityProof $proof, AccessQuery $query, string $action, ?string $operationKey = null): bool
    {
        return $proof->action === $action && $proof->operationKey === Ref::normalizeId($operationKey)
            && $proof->actor->key() === $query->actor->key()
            && $proof->beneficiary->key() === $query->beneficiary->key()
            && $proof->context === $query->serviceContext;
    }

    /**
     * @param  list<AuthorityEvidence>  $evidences
     */
    public function check(
        PostgresConnection $database,
        string $spaceId,
        array $evidences,
        string $action,
        DateTimeImmutable $at,
        bool $required = true,
        bool $lock = false,
        ?int $historicalEpoch = null,
    ): ?DecisionReason {
        if ($evidences === []) {
            return $required ? DecisionReason::AuthorityUnavailable : null;
        }
        $staleness = Config::integer('tariffler.authority.max_staleness_seconds', 60);
        if ($staleness < 0) {
            throw new InvalidArgumentException('Tariffler authority staleness must be nonnegative.');
        }
        $keys = [];
        $checks = [];
        foreach ($evidences as $evidence) {
            if ($evidence->scope !== $action) {
                return $historicalEpoch === null ? DecisionReason::AuthorityUnavailable : DecisionReason::HistoryUnavailable;
            }
            $streamKey = self::key($evidence->authorityRef, $evidence->streamScopeRef, AuthorityHeadKind::Stream, self::STREAM_SCOPE_KEY);
            $subjectScopeKey = $evidence->subjectScopeRef->key();
            $subjectKey = self::key($evidence->authorityRef, $evidence->streamScopeRef, AuthorityHeadKind::Subject, $subjectScopeKey);
            $keys[$streamKey] = [$evidence, AuthorityHeadKind::Stream, self::STREAM_SCOPE_KEY];
            $keys[$subjectKey] = [$evidence, AuthorityHeadKind::Subject, $subjectScopeKey];
            $checks[] = [$evidence, $streamKey, $subjectKey];
        }

        uasort($keys, static fn (array $a, array $b): int => [
            $a[0]->authorityRef->key(), $a[0]->streamScopeRef->key(), $a[1]->value, $a[2],
        ] <=> [
            $b[0]->authorityRef->key(), $b[0]->streamScopeRef->key(), $b[1]->value, $b[2],
        ]);
        $heads = [];
        foreach ($keys as $key => [$evidence, $kind, $scopeKey]) {
            if ($historicalEpoch !== null) {
                $history = self::recordedHead($database, $spaceId, $key, $historicalEpoch);
                $heads[$key] = $history === null ? null : (object) $history['head'];

                continue;
            }
            $query = self::query($database, $spaceId, $evidence->authorityRef, $evidence->streamScopeRef, $kind, $scopeKey);
            $heads[$key] = self::current($query, $lock ? 'for share' : null);
        }

        if ($lock) {
            $at = CommandJournal::now($database);
        }
        $oldest = $at->modify("-$staleness seconds");
        $reason = null;
        foreach ($checks as [$evidence, $streamKey, $subjectKey]) {
            $stream = $heads[$streamKey];
            $subject = $heads[$subjectKey];
            $fresh = $evidence->checkedAt >= $oldest && $evidence->checkedAt <= $at && $at < $evidence->validUntil;
            if (($fresh && $evidence->outcome === EvidenceOutcome::Deny) || (bool) ($subject->blocked ?? false)
                || (bool) ($stream->blocked ?? false)) {
                return DecisionReason::AuthorityRevoked;
            }
            if ($historicalEpoch !== null && ($stream === null || $subject === null || ! $fresh
                || $evidence->outcome === EvidenceOutcome::Unavailable)) {
                $reason = DecisionReason::HistoryUnavailable;

                continue;
            }
            if ($stream === null || $subject === null || ! $fresh || $evidence->outcome !== EvidenceOutcome::Allow
                || ! self::usable($stream, $evidence) || ! self::usable($subject, $evidence)
                || (int) $subject->epoch !== $evidence->expectedEpoch) {
                $reason ??= DecisionReason::AuthorityUnavailable;
            }
        }

        return $reason;
    }

    /** @param HeadRow $head */
    private static function usable(stdClass $head, AuthorityEvidence $evidence): bool
    {
        return ! $head->stream_gap && (int) $head->observed_through >= $evidence->minimumSourceSeq;
    }
}
