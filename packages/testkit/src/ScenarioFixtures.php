<?php

declare(strict_types=1);

namespace Tariffler\Testkit;

use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\Ref;

final class ScenarioFixtures
{
    public const string E35 = 'tariffler.e3.5.v1';

    public static function ref(string $type, string $id): Ref
    {
        return new Ref('fixture', $type, $id);
    }

    /** @return array<string, string> */
    public static function space(string $id): array
    {
        return [
            'id' => $id, 'seller_namespace' => 'fixture', 'seller_type' => 'seller',
            'seller_external_id' => $id, 'environment' => 'test', 'namespace' => 'fixture', 'space_key' => $id,
        ];
    }

    public static function school(string $space, string $school): AccessQuery
    {
        $subject = self::ref('school', $school);

        return new AccessQuery(self::ref('space', $space), $subject, $subject, 'tokens', 'school');
    }
}
