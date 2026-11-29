<?php

declare(strict_types=1);

namespace Tariffler\Tests\Access;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tariffler\Core\Data\CoverageDecision;

final class AccessReadProbe
{
    /** @var list<string>|null */
    private ?array $sql = null;

    public function __construct(private readonly string $tablePrefix)
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($this->sql !== null) {
                $this->sql[] = $query->sql;
            }
        });
    }

    /** @param callable(): CoverageDecision $read */
    public function decision(callable $read, ?bool $searchesCoverage = null): CoverageDecision
    {
        $this->sql = [];
        try {
            $decision = $read();
        } finally {
            $statements = $this->sql;
            $this->sql = null;
        }

        Assert::assertContains('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $statements);
        $coverageReads = 0;
        foreach ($statements as $sql) {
            Assert::assertMatchesRegularExpression('/^(?:select|set transaction)\b/i', $sql);
            Assert::assertDoesNotMatchRegularExpression('/\b(?:insert|update|delete|truncate|merge)\b/i', $sql);
            Assert::assertDoesNotMatchRegularExpression('/trf_(?:pools|pool_bindings|meters|consents|reservations|overage_lines)\b/i', $sql);
            if (str_contains($sql, '"'.$this->tablePrefix.'trf_coverages"')) {
                $coverageReads++;
            }
        }
        if ($searchesCoverage !== null) {
            Assert::assertSame($searchesCoverage, $coverageReads > 0);
        }

        return $decision;
    }
}
