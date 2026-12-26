<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Data\AccessBatchQuery;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\HandlerRegistry;

final class CoreSupportPureTest extends TestCase
{
    public function test_authority_heads_key_and_binds(): void
    {
        $authority = new Ref('acme', 'authority', 'auth-1');
        $stream = new Ref('acme', 'stream', 'default');
        $key1 = AuthorityHeads::key($authority, $stream, AuthorityHeadKind::Stream, AuthorityHeads::STREAM_SCOPE_KEY);
        $key2 = AuthorityHeads::key($authority, $stream, AuthorityHeadKind::Subject, $authority->key());
        self::assertNotSame($key1, $key2);

        $actor = new Ref('acme', 'user', 'u1');
        $beneficiary = new Ref('acme', 'org', 'o1');
        $query = new AccessQuery(
            new Ref('acme', 'space', 's1'),
            $actor,
            $beneficiary,
            'ai.chat',
            serviceContext: 'SVC-1',
        );
        $proof = new AuthorityProof(
            action: 'decide',
            actor: $actor,
            beneficiary: $beneficiary,
            context: 'SVC-1',
            operationKey: 'OP-1',
            evidences: [],
        );

        self::assertTrue(AuthorityHeads::binds($proof, $query, 'decide', 'OP-1'));
        self::assertFalse(AuthorityHeads::binds($proof, $query, 'other', 'op-1'));
        self::assertFalse(AuthorityHeads::binds($proof, $query, 'decide', 'op-2'));
    }

    public function test_builtin_feature_evaluator_validate_and_overrides(): void
    {
        $eval = new BuiltinFeatureEvaluator;
        self::assertSame(BuiltinFeatureEvaluator::ID, $eval->id());
        self::assertSame(BuiltinFeatureEvaluator::VERSION, $eval->version());
        $eval->validate([], '1');

        try {
            $eval->validate(['x' => 1], '1');
            self::fail('Expected InvalidArgumentException for non-empty params.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $term = new PlanTermView(
            id: 'term-1',
            featureKey: 'ai.tokens',
            featureId: 'feat-1',
            definitionVersion: 1,
            kind: FeatureKind::Metered,
            ruleState: RuleState::Unlimited,
            limitMinor: null,
            overridePolicy: OverridePolicy::Allowed,
            originVersionId: 'ver-1',
            handlerId: BuiltinFeatureEvaluator::ID,
            handlerVersion: BuiltinFeatureEvaluator::VERSION,
            schemaVersion: '1',
            params: [],
            meterPolicyRef: null,
        );

        // LocalBlock wins over everything
        self::assertSame(
            RuleState::Denied,
            $eval->evaluate($term, [['action' => OverrideAction::LocalBlock->value]], [])->ruleState,
        );

        // ReplaceRule + NarrowLimit pick the smaller decimal string
        $replaced = $eval->evaluate($term, [
            ['action' => OverrideAction::ReplaceRule->value, 'value' => ['rule_state' => 'limited', 'limit_minor' => '100']],
            ['action' => OverrideAction::NarrowLimit->value, 'value' => ['limit_minor' => '99']],
            ['action' => OverrideAction::NarrowLimit->value, 'value' => ['limit_minor' => '150']],
        ], []);
        self::assertSame(RuleState::Limited, $replaced->ruleState);
        self::assertSame('99', $replaced->limitMinor);

        // Forbidden override policy ignores ReplaceRule/NarrowLimit
        $forbidden = new PlanTermView(
            $term->id, $term->featureKey, $term->featureId, 1, $term->kind, RuleState::Unlimited, null,
            OverridePolicy::Forbidden, 'ver-1', BuiltinFeatureEvaluator::ID, '1', '1', [], null,
        );
        self::assertSame(
            RuleState::Unlimited,
            $eval->evaluate($forbidden, [['action' => OverrideAction::ReplaceRule->value, 'value' => ['rule_state' => 'denied']]], [])->ruleState,
        );

        $this->expectException(InvalidArgumentException::class);
        BuiltinFeatureEvaluator::overrideRule(['rule_state' => 'limited', 'extra' => 1]);
    }

    public function test_canonical_json_duplicate_keys_floats_unicode_and_errors(): void
    {
        $rawDup = '{"a":1,"a":2}';
        /** @var stdClass $decodedDup */
        $decodedDup = json_decode($rawDup, flags: JSON_THROW_ON_ERROR);
        self::assertTrue(CanonicalJson::hasDuplicateKeys($rawDup, $decodedDup));

        $rawOk = '{"b":1,"a":2}';
        /** @var stdClass $decodedOk */
        $decodedOk = json_decode($rawOk, flags: JSON_THROW_ON_ERROR);
        self::assertFalse(CanonicalJson::hasDuplicateKeys($rawOk, $decodedOk));

        // UTF-16BE key sorting for non-ASCII keys
        $encoded = CanonicalJson::encode(["\u{00E9}" => 1, "\u{1F600}" => 2, 'a' => 3]);
        self::assertSame('{"a":3,"é":1,"😀":2}', $encoded);

        // Command result encodes integer floats with .0 and stringifies large ints
        $cmdJson = CanonicalJson::encodeCommandResult(['f' => 2.0, 'big' => 9007199254740993, 'id' => 'ABC']);
        self::assertSame('{"big":"9007199254740993","f":2.0,"id":"ABC"}', $cmdJson);

        // Scientific notation formatting & subnormal boundaries
        self::assertSame('1e-7', CanonicalJson::encode(1e-7));
        self::assertSame('1e+21', CanonicalJson::encode(1e21));
        self::assertSame('0', CanonicalJson::encode(-0.0));

        // Rejects non-object stored JSON, precision loss, non-finite float, and unrepresentable objects
        foreach ([
            fn () => CanonicalJson::decodeStoredObject('[]'),
            fn () => CanonicalJson::decodeStoredObject('{"n":9007199254740993}'),
            fn () => CanonicalJson::encode(INF),
            fn () => CanonicalJson::encode(9007199254740993),
            fn () => CanonicalJson::encode(new DateTimeImmutable),
        ] as $bad) {
            try {
                $bad();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_core_dtos_admin_proof_command_effect_batch_query_subject_ref_and_feature_evaluation(): void
    {
        $space = new Ref('acme', 'space', 's1');
        $actor = new Ref('acme', 'user', 'u1');
        $beneficiary = new Ref('acme', 'org', 'o1');
        $source = new Ref('acme', 'source', 'admin');

        $batch = new AccessBatchQuery($space, $actor, $beneficiary, ['ai.chat', 'ai.embed'], serviceContext: 'SVC', environment: 'prod');
        self::assertSame('SVC', $batch->serviceContext);
        self::assertSame(['ai.chat', 'ai.embed'], $batch->featureKeys);

        $query = new AccessQuery($space, $actor, $beneficiary, 'ai.chat', 'SVC', environment: 'prod');
        $subject = SubjectRef::fromQuery($query);
        $roundTrip = $subject->toAccessQuery('ai.embed', 'svc');
        self::assertSame('ai.embed', $roundTrip->featureKey);
        self::assertSame('prod', $roundTrip->environment);

        $digest = AdminProof::digest($actor, $source, 'SPACE-1', 'publish', 'RES-1', 'OP-1', 0, ['k' => 'V']);
        $legacy = AdminProof::legacyDigest($actor, CanonicalJson::encode($source), 'SPACE-1', 'publish', 'RES-1', 'OP-1', 0, ['k' => 'V']);
        self::assertSame(64, strlen($digest));
        self::assertSame(64, strlen($legacy));
        $proof = new AdminProof($actor, $source, 'SPACE-1', 'publish', 'RES-1', 'OP-1', $digest, new DateTimeImmutable('+1 hour'));
        self::assertSame('SPACE-1', $proof->spaceId);
        self::assertSame('RES-1', $proof->resource);
        self::assertSame('OP-1', $proof->operationKey);

        $effect = new CommandEffect(CommandResultCode::Succeeded, 'r1', ['ok' => true], 1, new DateTimeImmutable('2026-01-01T00:00:00Z'));
        self::assertSame(1, $effect->policyEpoch);

        $eval = new FeatureEvaluation(RuleState::Limited, '10', ['tier' => 'pro', 'tags' => ['a', 'b']]);
        self::assertSame(['tier' => 'pro', 'tags' => ['a', 'b']], $eval->attributes);

        foreach ([
            fn () => new AccessBatchQuery($space, $actor, $beneficiary, []),
            fn () => new AccessBatchQuery($space, $actor, $beneficiary, ['']),
            fn () => new SubjectRef($space, $beneficiary, environment: ''),
            fn () => new CommandEffect(CommandResultCode::Busy),
            fn () => new CommandEffect(CommandResultCode::Succeeded, policyEpoch: 1),
            fn () => new CommandEffect(CommandResultCode::Rejected, policyEpoch: 1, recordedAt: new DateTimeImmutable),
            fn () => new FeatureEvaluation(RuleState::Enabled, null, ['bad' => ['nested' => 1]]),
            fn () => new FeatureEvaluation(RuleState::Enabled, null, ['bad' => new stdClass]),
            fn () => new FeatureEvaluation(RuleState::Enabled, null, ['bad' => [new stdClass]]),
        ] as $bad) {
            try {
                $bad();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_central_connection_and_handler_registry_errors(): void
    {
        $extensions = $this->createStub(Extensions::class);
        $extensions->method('handler')->willReturn(new stdClass);
        $registry = new HandlerRegistry($extensions);

        try {
            $registry->resolve(BuiltinFeatureEvaluator::class, 'tariffler.builtin', '1');
            self::fail('Expected LogicException for mismatched handler contract.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        // CentralConnection::name() requires a booted Laravel config repository; covered in PG19 suite.
    }
}
