<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Enums\PlanVersionState;

final class RetirePlanVersionPureTest extends TestCase
{
    private const string SPACE = 'e11d0000-0000-4000-8000-000000000001';

    private const string V1 = 'e11d0000-0000-4000-8000-000000000011';

    private const string RECORDED_AT = '2026-12-25T10:30:00.000000Z';

    public function test_plan_pure_builds_retirement_update_for_published_version(): void
    {
        $plan = RetirePlanVersion::planPure(
            self::SPACE,
            self::V1,
            PlanVersionState::Published->value,
            3,
            3,
            self::RECORDED_AT,
        );

        self::assertSame(self::V1, $plan['version_id']);
        self::assertSame([
            'state' => 'retired',
            'retired_at' => self::RECORDED_AT,
        ], $plan['version_update']);
        self::assertSame([
            'result_ref' => self::V1,
            'state' => 'retired',
            'retired_at' => self::RECORDED_AT,
        ], $plan['command_result']);
    }

    #[TestWith([null, null, 1])]
    #[TestWith(['draft', 1, 1])]
    #[TestWith(['retired', 1, 1])]
    #[TestWith(['published', 2, 1])]
    #[TestWith(['published', 1, 2])]
    public function test_plan_pure_rejects_non_published_or_stale_revision(
        ?string $state,
        ?int $draftRevision,
        int $expectedRevision,
    ): void {
        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('stale_revision');

        RetirePlanVersion::planPure(self::SPACE, self::V1, $state, $draftRevision, $expectedRevision, self::RECORDED_AT);
    }

    #[TestWith(['', self::V1, 0, self::RECORDED_AT])]
    #[TestWith([self::SPACE, '', 0, self::RECORDED_AT])]
    #[TestWith([self::SPACE, self::V1, -1, self::RECORDED_AT])]
    #[TestWith([self::SPACE, self::V1, 0, ''])]
    public function test_plan_pure_rejects_invalid_boundaries(
        string $spaceId,
        string $versionId,
        int $expectedRevision,
        string $retiredAt,
    ): void {
        $this->expectException(InvalidArgumentException::class);

        RetirePlanVersion::planPure(
            $spaceId,
            $versionId,
            PlanVersionState::Published->value,
            $expectedRevision,
            $expectedRevision,
            $retiredAt,
        );
    }

    public function test_plan_pure_signature_has_no_database_container_or_clock_dependencies(): void
    {
        $method = new ReflectionMethod(RetirePlanVersion::class, 'planPure');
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
