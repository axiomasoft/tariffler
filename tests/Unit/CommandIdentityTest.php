<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;

final class CommandIdentityTest extends TestCase
{
    private const string ID = 'abcd4321-99aa-4700-bb00-b0cc55112233';

    public function test_canonical_json_sorts_fields_normalizes_uuids_and_preserves_large_integers(): void
    {
        $space = new Ref('tariffler', 'space', strtoupper(self::ID));
        $source = new Ref('host', 'source', 'JobQueue');
        $first = CommandIdentity::fromJson($space, $source, 'assign', strtoupper(self::ID),
            '{"value":12345678901234567890123456789012345678,"id":"'.strtoupper(self::ID).'"}');
        $same = CommandIdentity::fromPayload($space, $source, 'assign', self::ID,
            ['id' => self::ID, 'value' => '12345678901234567890123456789012345678']);
        $different = CommandIdentity::fromJson($space, $source, 'assign', self::ID,
            '{"value":12345678901234567890123456789012345679,"id":"'.self::ID.'"}');

        self::assertEquals($first, $same);
        self::assertNotSame($first->inputDigest, $different->inputDigest);
        self::assertSame(self::ID, $first->operationKey);
        self::assertSame(self::ID, $first->space->externalId);
        self::assertSame('JobQueue', $first->source->externalId);
    }

    public function test_a_command_json_payload_must_be_an_object(): void
    {
        $space = new Ref('tariffler', 'space', self::ID);
        $source = new Ref('host', 'source', 'job');
        $this->expectException(InvalidArgumentException::class);
        CommandIdentity::fromJson($space, $source, 'assign', 'key', '[]');
    }
}
