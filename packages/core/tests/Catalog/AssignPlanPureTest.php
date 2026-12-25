<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\PlanVersionState;

final class AssignPlanPureTest extends TestCase
{
    private const string SPACE = 'e11b0000-0000-4000-8000-000000000001';

    private const string V1 = 'e11b0000-0000-4000-8000-000000000011';

    private const string ASSIGNMENT = 'e11b0000-0000-4000-8000-000000000101';

    public function test_plan_pure_builds_new_assignment_without_mutating_input(): void
    {
        $subject = new Ref('acme', 'school', 'school-A');
        $evidence = new Ref('commerce', 'evidence', 'approval-1');
        $input = AssignPlan::input(
            self::V1,
            $subject,
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            $evidence,
            'site-1',
            'site',
            1,
            FundingMode::None,
        );
        $snapshot = $input;

        $plan = AssignPlan::planPure(
            self::SPACE,
            'school-a-site',
            null,
            PlanVersionState::Published->value,
            0,
            $input,
            static fn (): string => self::ASSIGNMENT,
        );

        self::assertSame($snapshot, $input);
        self::assertSame(self::ASSIGNMENT, $plan['assignment_id']);
        self::assertSame('school-a-site', $plan['assignment_key']);
        self::assertSame([
            'space_id' => self::SPACE,
            'id' => self::ASSIGNMENT,
            'assignment_key' => 'school-a-site',
        ], $plan['insert_assignment']);
        self::assertSame('[2026-04-10T00:00:00.000000Z,2026-04-20T00:00:00.000000Z)', $plan['valid']);
        self::assertSame(0, $plan['expected_revision']);
        self::assertSame($subject->key(), $plan['fields']['subject_ref']);
        self::assertSame($evidence->key(), $plan['fields']['evidence_ref']);
        self::assertSame('site-1', $plan['fields']['service_context']);
        self::assertSame('site', $plan['fields']['slot']);
        self::assertSame(self::V1, $plan['fields']['plan_version_id']);
        self::assertArrayNotHasKey('valid', $plan['fields']);
        self::assertSame([
            'result_ref' => self::ASSIGNMENT,
            'valid' => '[2026-04-10T00:00:00.000000Z,2026-04-20T00:00:00.000000Z)',
            'plan_version_id' => self::V1,
        ], $plan['command_result']);
    }

    public function test_plan_pure_reuses_existing_assignment_id_without_inserting_header(): void
    {
        $input = AssignPlan::input(
            self::V1,
            new Ref('acme', 'school', 'school-A'),
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            new Ref('commerce', 'evidence', 'rectify-1'),
        );

        $plan = AssignPlan::planPure(
            self::SPACE,
            'school-a-site',
            self::ASSIGNMENT,
            PlanVersionState::Published->value,
            1,
            $input,
            static fn (): string => throw new \LogicException('Must not allocate a new ID for an existing assignment.'),
        );

        self::assertSame(self::ASSIGNMENT, $plan['assignment_id']);
        self::assertNull($plan['insert_assignment']);
        self::assertSame(1, $plan['expected_revision']);
    }

    #[TestWith(['draft'])]
    #[TestWith(['retired'])]
    public function test_plan_pure_rejects_unpublished_version_state(string $state): void
    {
        $input = AssignPlan::input(
            self::V1,
            new Ref('acme', 'school', 'school-A'),
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            new Ref('commerce', 'evidence', 'approval-1'),
        );

        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('version_unavailable');

        AssignPlan::planPure(
            self::SPACE,
            'school-a-site',
            null,
            $state,
            0,
            $input,
            static fn (): string => self::ASSIGNMENT,
        );
    }

    #[TestWith(['', 'key', 0])]
    #[TestWith([self::SPACE, '', 0])]
    #[TestWith([self::SPACE, 'key', -1])]
    public function test_plan_pure_rejects_invalid_boundaries(string $spaceId, string $assignmentKey, int $expectedRevision): void
    {
        $input = AssignPlan::input(
            self::V1,
            new Ref('acme', 'school', 'school-A'),
            new DateTimeImmutable('2026-04-10T00:00:00Z'),
            new DateTimeImmutable('2026-04-20T00:00:00Z'),
            new Ref('commerce', 'evidence', 'approval-1'),
        );

        $this->expectException(InvalidArgumentException::class);

        AssignPlan::planPure(
            $spaceId,
            $assignmentKey,
            null,
            PlanVersionState::Published->value,
            $expectedRevision,
            $input,
            static fn (): string => self::ASSIGNMENT,
        );
    }

    public function test_plan_pure_signature_has_no_database_container_or_clock_dependencies(): void
    {
        $method = new ReflectionMethod(AssignPlan::class, 'planPure');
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
