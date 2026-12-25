<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\RuleState;

final class SetOverridePureTest extends TestCase
{
    private const string SPACE = 'e11c0000-0000-4000-8000-000000000001';

    private const string FEATURE = 'e11c0000-0000-4000-8000-000000000011';

    private const string ASSIGNMENT = 'e11c0000-0000-4000-8000-000000000101';

    public function test_plan_pure_builds_narrow_limit_plan_without_mutating_input(): void
    {
        $target = new Ref('acme', 'school', 'school-A');
        $authority = new Ref('acme', 'operator', 'catalog-admin');
        $evidence = new Ref('commerce', 'evidence', 'exception-1');
        $input = SetOverride::input(
            $target,
            self::FEATURE,
            OverrideAction::NarrowLimit,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            $authority,
            $evidence,
            'site-1',
            self::ASSIGNMENT,
            ['limit_minor' => '5'],
            priority: 10,
        );
        $snapshot = $input;

        $plan = SetOverride::planPure(
            self::SPACE,
            'school-a-april',
            FeatureKind::Metered->value,
            assignmentExists: true,
            expectedRevision: 0,
            input: $input,
        );

        self::assertSame($snapshot, $input);
        self::assertSame('school-a-april', $plan['override_key']);
        self::assertSame('[2026-04-10T00:00:00.000000Z,2026-04-20T00:00:00.000000Z)', $plan['valid']);
        self::assertSame(10, $plan['priority']);
        self::assertSame('narrow_limit:'.self::ASSIGNMENT, $plan['slot']);
        self::assertSame(0, $plan['expected_revision']);
        self::assertSame($target->key(), $plan['fields']['target_ref']);
        self::assertSame($authority->key(), $plan['fields']['authority_ref']);
        self::assertSame($evidence->key(), $plan['fields']['evidence_ref']);
        self::assertSame('site-1', $plan['fields']['service_context']);
        self::assertSame(self::FEATURE, $plan['fields']['feature_id']);
        self::assertSame(self::ASSIGNMENT, $plan['fields']['assignment_id']);
        self::assertSame('narrow_limit', $plan['fields']['action']);
        self::assertSame(10, $plan['fields']['priority']);
        self::assertSame('{"limit_minor":"5","rule_state":"limited"}', $plan['fields']['value']);
        self::assertArrayNotHasKey('valid', $plan['fields']);
        self::assertSame([
            'override_key' => 'school-a-april',
            'valid' => '[2026-04-10T00:00:00.000000Z,2026-04-20T00:00:00.000000Z)',
            'priority' => 10,
            'target_ref' => $target->key(),
            'feature_id' => self::FEATURE,
            'assignment_id' => self::ASSIGNMENT,
            'action' => 'narrow_limit',
        ], $plan['command_result']);
    }

    public function test_plan_pure_builds_local_block_and_replace_rule_with_priority(): void
    {
        $target = new Ref('acme', 'school', 'school-A');
        $authority = new Ref('acme', 'operator', 'catalog-admin');
        $evidence = new Ref('commerce', 'evidence', 'block-1');

        $blockInput = SetOverride::input(
            $target,
            self::FEATURE,
            OverrideAction::LocalBlock,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            null,
            $authority,
            $evidence,
            'site-1',
            priority: -5,
        );
        $blockPlan = SetOverride::planPure(self::SPACE, 'school-block', FeatureKind::Boolean->value, false, 0, $blockInput);
        self::assertSame('local_block', $blockPlan['slot']);
        self::assertSame(-5, $blockPlan['priority']);
        self::assertNull($blockPlan['fields']['assignment_id']);
        self::assertNull($blockPlan['fields']['value']);
        self::assertSame('[2026-04-10T00:00:00.000000Z,)', $blockPlan['valid']);

        $replaceInput = SetOverride::input(
            $target,
            self::FEATURE,
            OverrideAction::ReplaceRule,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            $authority,
            $evidence,
            'site-1',
            self::ASSIGNMENT,
            ['rule_state' => RuleState::Denied->value],
            priority: 2,
        );
        $replacePlan = SetOverride::planPure(self::SPACE, 'school-replace', FeatureKind::Metered->value, true, 1, $replaceInput);
        self::assertSame('replace_rule:'.self::ASSIGNMENT, $replacePlan['slot']);
        self::assertSame(2, $replacePlan['priority']);
        self::assertSame(1, $replacePlan['expected_revision']);
        self::assertSame('{"limit_minor":null,"rule_state":"denied"}', $replacePlan['fields']['value']);
    }

    #[TestWith([null])]
    #[TestWith(['unknown'])]
    public function test_plan_pure_rejects_unavailable_feature_kind(?string $featureKind): void
    {
        $input = SetOverride::input(
            new Ref('acme', 'school', 'school-A'),
            self::FEATURE,
            OverrideAction::LocalBlock,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            new Ref('acme', 'operator', 'catalog-admin'),
            new Ref('commerce', 'evidence', 'block-1'),
        );

        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('feature_unavailable');

        SetOverride::planPure(self::SPACE, 'k', $featureKind, false, 0, $input);
    }

    public function test_plan_pure_rejects_missing_assignment(): void
    {
        $input = SetOverride::input(
            new Ref('acme', 'school', 'school-A'),
            self::FEATURE,
            OverrideAction::NarrowLimit,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            new Ref('acme', 'operator', 'catalog-admin'),
            new Ref('commerce', 'evidence', 'narrow-1'),
            'site-1',
            self::ASSIGNMENT,
            ['limit_minor' => '5'],
        );

        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('assignment_unavailable');

        SetOverride::planPure(self::SPACE, 'k', FeatureKind::Metered->value, false, 0, $input);
    }

    public function test_plan_pure_rejects_incompatible_feature_kind_and_rule_state(): void
    {
        $input = SetOverride::input(
            new Ref('acme', 'school', 'school-A'),
            self::FEATURE,
            OverrideAction::NarrowLimit,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            new Ref('acme', 'operator', 'catalog-admin'),
            new Ref('commerce', 'evidence', 'narrow-1'),
            'site-1',
            self::ASSIGNMENT,
            ['limit_minor' => '5'],
        );

        $this->expectException(InvalidArgumentException::class);

        SetOverride::planPure(self::SPACE, 'k', FeatureKind::Boolean->value, true, 0, $input);
    }

    #[TestWith(['', 'k', 0, '[2026-04-10T00:00:00.000000Z,2026-04-20T00:00:00.000000Z)'])]
    #[TestWith([self::SPACE, '', 0, '[2026-04-10T00:00:00.000000Z,2026-04-20T00:00:00.000000Z)'])]
    #[TestWith([self::SPACE, 'k', -1, '[2026-04-10T00:00:00.000000Z,2026-04-20T00:00:00.000000Z)'])]
    #[TestWith([self::SPACE, 'k', 0, '[2026-04-20T00:00:00.000000Z,2026-04-10T00:00:00.000000Z)'])]
    #[TestWith([self::SPACE, 'k', 0, '[2026-04-10T00:00:00.000000Z,2026-04-10T00:00:00.000000Z)'])]
    #[TestWith([self::SPACE, 'k', 0, 'invalid-range'])]
    public function test_plan_pure_rejects_invalid_boundaries(string $spaceId, string $overrideKey, int $expectedRevision, string $valid): void
    {
        $input = SetOverride::input(
            new Ref('acme', 'school', 'school-A'),
            self::FEATURE,
            OverrideAction::LocalBlock,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            new Ref('acme', 'operator', 'catalog-admin'),
            new Ref('commerce', 'evidence', 'block-1'),
        );
        $input['valid'] = $valid;

        $this->expectException(InvalidArgumentException::class);

        SetOverride::planPure($spaceId, $overrideKey, FeatureKind::Metered->value, false, $expectedRevision, $input);
    }

    public function test_plan_pure_signature_has_no_database_container_or_clock_dependencies(): void
    {
        $method = new ReflectionMethod(SetOverride::class, 'planPure');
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
}
