<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\PlanVersionState;
use Tariffler\Core\Enums\RuleState;

final class PublishPlanVersionPureTest extends TestCase
{
    private const string SPACE = 'e11a0000-0000-4000-8000-000000000001';

    private const string V1 = 'e11a0000-0000-4000-8000-000000000011';

    private const string V2 = 'e11a0000-0000-4000-8000-000000000012';

    private const string DIGEST = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const string RECORDED_AT = '2026-12-25T10:00:00.000000Z';

    private const string ACTOR_KEY = '{"external_id":"catalog-admin","namespace":"commerce","type":"operator"}';

    public function test_plan_pure_materializes_only_inherited_terms_deterministically_without_mutating_input(): void
    {
        $meterRef = new Ref('commerce', 'meter_policy', 'seats');
        $termZ = $this->term('term-z', 'zeta', 'feat-z', FeatureKind::Metered, RuleState::Limited, '10', self::V1, $meterRef, ['ratio' => 1.5]);
        $termA = $this->term('term-a', 'alpha', 'feat-a', FeatureKind::Boolean, RuleState::Enabled, null, self::V1, null, []);
        $termOwn = $this->term('term-own', 'middle', 'feat-m', FeatureKind::Boolean, RuleState::Denied, null, self::V2, null, []);

        $inputFirst = [
            'zeta' => ['term' => $termZ, 'paramsJson' => '{"ratio":1.5}'],
            'middle' => ['term' => $termOwn, 'paramsJson' => null],
            'alpha' => ['term' => $termA, 'paramsJson' => '{}'],
        ];
        $inputSnapshot = $inputFirst;
        $inputPermuted = [
            'alpha' => ['term' => $termA, 'paramsJson' => '{}'],
            'middle' => ['term' => $termOwn, 'paramsJson' => null],
            'zeta' => ['term' => $termZ, 'paramsJson' => '{"ratio":1.5}'],
        ];

        $planFirst = PublishPlanVersion::planPure(
            self::SPACE, self::V2, PlanVersionState::Draft->value, 3, 3,
            $inputFirst, self::DIGEST, self::RECORDED_AT, self::ACTOR_KEY,
            $this->sequence(),
        );
        $planPermuted = PublishPlanVersion::planPure(
            self::SPACE, self::V2, PlanVersionState::Draft->value, 3, 3,
            $inputPermuted, self::DIGEST, self::RECORDED_AT, self::ACTOR_KEY,
            $this->sequence(),
        );

        self::assertSame($inputSnapshot, $inputFirst);
        self::assertSame($planFirst, $planPermuted);
        self::assertSame(self::V2, $planFirst['version_id']);
        self::assertSame([
            [
                'space_id' => self::SPACE,
                'id' => 'e11a0000-0000-4000-8000-000000000101',
                'version_id' => self::V2,
                'feature_id' => 'feat-a',
                'feature_key' => 'alpha',
                'rule_state' => 'enabled',
                'limit_minor' => null,
                'meter_policy_ref' => null,
                'params_json' => '{}',
                'schema_version' => '1',
                'override_policy' => 'forbidden',
                'origin_version_id' => self::V1,
            ],
            [
                'space_id' => self::SPACE,
                'id' => 'e11a0000-0000-4000-8000-000000000102',
                'version_id' => self::V2,
                'feature_id' => 'feat-z',
                'feature_key' => 'zeta',
                'rule_state' => 'limited',
                'limit_minor' => '10',
                'meter_policy_ref' => $meterRef->key(),
                'params_json' => '{"ratio":1.5}',
                'schema_version' => '1',
                'override_policy' => 'forbidden',
                'origin_version_id' => self::V1,
            ],
        ], $planFirst['inherited_terms']);
        self::assertSame([
            'state' => 'published',
            'terms_digest' => self::DIGEST,
            'published_at' => self::RECORDED_AT,
            'published_by' => self::ACTOR_KEY,
        ], $planFirst['version_update']);
        self::assertSame([
            'result_ref' => self::V2,
            'terms_digest' => self::DIGEST,
            'inherited_count' => 2,
        ], $planFirst['command_result']);
    }

    #[TestWith(['draft', 2, 3])]
    #[TestWith(['published', 3, 3])]
    #[TestWith(['retired', 3, 3])]
    public function test_plan_pure_rejects_stale_revision_or_non_draft_state(string $state, int $draftRevision, int $expectedRevision): void
    {
        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('stale_revision');

        PublishPlanVersion::planPure(
            self::SPACE, self::V2, $state, $draftRevision, $expectedRevision,
            [], self::DIGEST, self::RECORDED_AT, self::ACTOR_KEY,
            $this->sequence(),
        );
    }

    #[TestWith(['NOT_HEX', self::RECORDED_AT, self::ACTOR_KEY])]
    #[TestWith([self::DIGEST, '', self::ACTOR_KEY])]
    #[TestWith([self::DIGEST, self::RECORDED_AT, '   '])]
    public function test_plan_pure_rejects_invalid_digest_or_position(string $digest, string $recordedAt, string $actorKey): void
    {
        $this->expectException(InvalidArgumentException::class);

        PublishPlanVersion::planPure(
            self::SPACE, self::V2, PlanVersionState::Draft->value, 3, 3,
            [], $digest, $recordedAt, $actorKey,
            $this->sequence(),
        );
    }

    public function test_plan_pure_signature_has_no_database_container_or_clock_dependencies(): void
    {
        $method = new ReflectionMethod(PublishPlanVersion::class, 'planPure');
        self::assertTrue($method->isStatic());
        self::assertTrue($method->isPublic());

        $forbidden = [
            'PostgresConnection',
            'Connection',
            'Builder',
            'Container',
            'Application',
            'CatalogStore',
            'CommandJournal',
            'HandlerRegistry',
            'DateTime',
            'Clock',
            'PolicyView',
        ];
        foreach ($method->getParameters() as $parameter) {
            $type = (string) $parameter->getType();
            foreach ($forbidden as $name) {
                self::assertStringNotContainsString($name, $type, "Parameter \${$parameter->getName()} must not depend on {$name}.");
            }
        }
    }

    /** @return callable(): string */
    private function sequence(): callable
    {
        $counter = 100;

        return static function () use (&$counter): string {
            $counter++;

            return sprintf('e11a0000-0000-4000-8000-%012d', $counter);
        };
    }

    /** @param array<string, mixed> $params */
    private function term(
        string $id,
        string $featureKey,
        string $featureId,
        FeatureKind $kind,
        RuleState $ruleState,
        ?string $limitMinor,
        string $originVersionId,
        ?Ref $meterPolicyRef,
        array $params,
    ): PlanTermView {
        return new PlanTermView(
            $id, $featureKey, $featureId, 1, $kind, $ruleState, $limitMinor,
            OverridePolicy::Forbidden, $originVersionId, 'builtin', '1.0.0', '1',
            $params, $meterPolicyRef,
        );
    }
}
