<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;

final readonly class ApplyAuthorityChange
{
    public const string ACTION = 'apply_authority_change';

    public function __construct(private CatalogStore $catalog) {}

    /**
     * The host authenticates the importer and authorizes the exact input with AdminProof.
     * A checkpoint attests the complete stream through sourceSeq, including the projected subject changes.
     * A replay delivery uses its own authorized operation key, as the gap observation has a durable receipt.
     */
    public function apply(
        string $spaceId,
        Ref $authorityRef,
        Ref $streamScopeRef,
        AuthorityHeadKind $headKind,
        ?Ref $subjectScopeRef,
        int $sourceSeq,
        int $epoch,
        bool $blocked,
        string $proofPolicyVersion,
        string $operationKey,
        AdminProof $adminProof,
        bool $checkpoint = false,
    ): CommandReceipt {
        $input = self::input($authorityRef, $streamScopeRef, $headKind, $subjectScopeRef, $sourceSeq, $epoch, $blocked, $proofPolicyVersion, $checkpoint);
        $scopeKey = $subjectScopeRef?->key() ?? AuthorityHeads::STREAM_SCOPE_KEY;
        $key = AuthorityHeads::key($authorityRef, $streamScopeRef, $headKind, $scopeKey);
        $spaceId = Ref::normalizeId($spaceId);

        try {
            return $this->catalog->command(
                $spaceId, $adminProof, self::ACTION, $key, $operationKey, $sourceSeq, $input,
                function (PostgresConnection $database, int $policyEpoch) use (
                    $spaceId, $key, $scopeKey, $authorityRef, $streamScopeRef, $headKind, $sourceSeq,
                    $epoch, $blocked, $proofPolicyVersion, $checkpoint,
                ): array {
                    $query = AuthorityHeads::query($database, $spaceId, $authorityRef, $streamScopeRef, $headKind, $scopeKey);
                    $previous = AuthorityHeads::current($query, 'for no key update');
                    $observed = (int) ($previous->observed_through ?? 0);
                    if ($sourceSeq <= $observed || $epoch < (int) ($previous->epoch ?? 0)) {
                        throw new CatalogRejection('stale_authority_change');
                    }

                    $target = 0;
                    $gap = false;
                    if ($headKind === AuthorityHeadKind::Stream) {
                        if ((bool) ($previous->stream_gap ?? false)) {
                            $target = (int) (AuthorityHeads::recordedHead($database, $spaceId, $key, $policyEpoch - 1)['gap_target']
                                ?? ($checkpoint ? $sourceSeq : PHP_INT_MAX));
                        }
                        if (! $checkpoint && $sourceSeq - $observed > 1) {
                            $gap = true;
                            $target = max($target, $sourceSeq);
                            $sourceSeq = $observed;
                            $epoch = (int) ($previous->epoch ?? 0);
                            $blocked = $blocked || (bool) ($previous->blocked ?? false);
                            $proofPolicyVersion = (string) ($previous->proof_policy_version ?? $proofPolicyVersion);
                        } else {
                            $gap = $sourceSeq < $target;
                        }
                    } elseif ($previous !== null && $epoch === (int) $previous->epoch
                        && ($blocked !== (bool) $previous->blocked || $proofPolicyVersion !== $previous->proof_policy_version)) {
                        throw new CatalogRejection('authority_epoch_required');
                    }

                    $head = [
                        'epoch' => $epoch,
                        'observed_through' => $sourceSeq,
                        'stream_gap' => $gap,
                        'blocked' => $blocked,
                        'proof_policy_version' => $proofPolicyVersion,
                    ];
                    if ($previous === null) {
                        $database->table('trf_authority_heads')->insert([
                            'space_id' => $spaceId,
                            'authority_ref' => $authorityRef->key(),
                            'stream_scope_ref' => $streamScopeRef->key(),
                            'head_kind' => $headKind->value,
                            'scope_key' => $scopeKey,
                            ...$head,
                        ]);
                    } else {
                        $query->update($head);
                    }

                    return ['ref' => $key, 'body' => ['head_key' => $key, 'head' => $head, 'gap_target' => $gap ? $target : 0]];
                },
            );
        } catch (CatalogRejection $rejection) {
            return new CommandReceipt(
                $spaceId, $adminProof->source, self::ACTION, $operationKey, $adminProof->inputDigest,
                CommandResultCode::Rejected, false, null, ['reason' => $rejection->getMessage()],
                new DateTimeImmutable('now', new DateTimeZone('UTC')),
            );
        }
    }

    /** Identifies the policy resource to bind into AdminProof. */
    public static function resource(Ref $authorityRef, Ref $streamScopeRef, ?Ref $subjectScopeRef = null): string
    {
        return AuthorityHeads::key(
            $authorityRef, $streamScopeRef, $subjectScopeRef === null ? AuthorityHeadKind::Stream : AuthorityHeadKind::Subject,
            $subjectScopeRef?->key() ?? AuthorityHeads::STREAM_SCOPE_KEY,
        );
    }

    /** @return array<string, mixed> Pass this payload and sourceSeq as the expected revision to AdminProof::digest(). */
    public static function input(
        Ref $authorityRef,
        Ref $streamScopeRef,
        AuthorityHeadKind $headKind,
        ?Ref $subjectScopeRef,
        int $sourceSeq,
        int $epoch,
        bool $blocked,
        string $proofPolicyVersion,
        bool $checkpoint = false,
    ): array {
        if (($headKind === AuthorityHeadKind::Subject) !== ($subjectScopeRef !== null)
            || ($checkpoint && $headKind !== AuthorityHeadKind::Stream)
            || $sourceSeq < 1 || $epoch < 0 || $proofPolicyVersion === '') {
            throw new InvalidArgumentException('Invalid authority head, source position or proof policy version.');
        }

        return [
            'authority_ref' => $authorityRef,
            'stream_scope_ref' => $streamScopeRef,
            'head_kind' => $headKind->value,
            'subject_scope_ref' => $subjectScopeRef,
            'source_seq' => $sourceSeq,
            'epoch' => $epoch,
            'blocked' => $blocked,
            'proof_policy_version' => $proofPolicyVersion,
            'checkpoint' => $checkpoint,
        ];
    }
}
