<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

final class CatalogTermsTest extends TestCase
{
    public function test_digest_v1_preserves_rfc_8785_object_order_and_number_forms(): void
    {
        $input = json_decode(<<<'JSON'
            {"\ufb33":1,"\u20ac":2,"\ud83d\ude00":3,"\r":4,"1":5,"ö":6,"\u0080":7}
            JSON, flags: JSON_THROW_ON_ERROR);
        self::assertSame('{"\r":4,"1":5,"'.chr(194).chr(128).'":7,"ö":6,"€":2,"😀":3,"דּ":1}', CanonicalJson::encode($input));

        $input = [333333333.33333329, 1E30, 4.50, 2e-3, 1e-27, -0.0, 1e-6, 1e20, 1e21];
        self::assertSame('[333333333.3333333,1e+30,4.5,0.002,1e-27,0,0.000001,100000000000000000000,1e+21]', CanonicalJson::encode($input));
        self::assertSame(CanonicalJson::digest(['a' => 1, 'b' => 2]), CanonicalJson::digest(['b' => 2, 'a' => 1]));
        self::assertNotSame(CanonicalJson::digest([[]]), CanonicalJson::digest([(object) []]));
        self::assertSame('{"external_id":"opaque/Ω","namespace":"commerce","type":"actor"}', (new Ref('commerce', 'actor', 'opaque/Ω'))->key());
    }

    public function test_digest_v1_rejects_an_integer_that_would_change_in_canonical_json(): void
    {
        self::assertSame('9007199254740992', CanonicalJson::encode(9007199254740992));
        self::assertSame('"9007199254740993"', CanonicalJson::encode('9007199254740993'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use a decimal string.');
        CanonicalJson::digest(['number' => 9007199254740993]);
    }

    public function test_digest_v1_preserves_float_precision_when_the_ini_setting_is_locked(): void
    {
        $process = new Process([
            PHP_BINARY, '-d', 'serialize_precision=3', '-r', <<<'PHP'
                namespace Tariffler\Core\Data;

                // Simulate PHP-FPM refusing to override php_admin_value.
                function ini_set(string $name, string $value): string|false
                {
                    return $name === 'serialize_precision' ? false : \ini_set($name, $value);
                }

                require 'vendor/autoload.php';

                echo CanonicalJson::encode([
                    1.23456789, 2 ** -24, -2 ** -24, 5e-324, PHP_FLOAT_MAX,
                    1424953923781206.25, 1e-6, 1e20, 1e21,
                ]);
                PHP,
        ], dirname(__DIR__, 2));
        $process->mustRun();

        self::assertSame(
            '[1.23456789,5.960464477539063e-8,-5.960464477539063e-8,5e-324,1.7976931348623157e+308,1424953923781206.2,0.000001,100000000000000000000,1e+21]',
            $process->getOutput(),
        );
    }

    public function test_digest_v1_preserves_number_precision_when_ini_set_is_disabled(): void
    {
        $process = new Process([
            PHP_BINARY, '-d', 'disable_functions=ini_set', '-d', 'serialize_precision=3', '-r', <<<'PHP'
                require 'vendor/autoload.php';

                echo \Tariffler\Core\Data\CanonicalJson::encode([1, 9007199254740992, 1.23456789]);
                PHP,
        ], dirname(__DIR__, 2));
        $process->mustRun();

        self::assertSame('[1,9007199254740992,1.23456789]', $process->getOutput());
    }

    public function test_stored_numbers_preserve_their_decimal_value_and_json_type(): void
    {
        $params = CanonicalJson::decodeStoredObject(<<<'JSON'
            {"entries":[100000000000000000000,0.12500,-0.0000001,"quoted: \"100000000000000000001\""],"9007199254740993":{}}
            JSON);

        self::assertSame(
            '{"9007199254740993":{},"entries":[100000000000000000000,0.125,-1e-7,"quoted: \"100000000000000000001\""]}',
            CanonicalJson::encode($params),
        );
    }

    public function test_stored_numbers_that_change_when_canonicalized_are_rejected(): void
    {
        foreach (['9007199254740993', '100000000000000000001', '-100000000000000000001.0', '0.125000000000000001', '1e-325', '1e309'] as $number) {
            try {
                CanonicalJson::decodeStoredObject('{"nested":[{"number":'.$number.'}]}');
                self::fail("Lossy number $number was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('Use a decimal string.', $exception->getMessage());
            }
        }
    }

    public function test_uncanonical_quantities_are_rejected_before_sql(): void
    {
        foreach (['-1', '00', '1e3', str_repeat('9', 39), null] as $invalid) {
            try {
                PlanTermView::validateLimit(RuleState::Limited, $invalid);
                self::fail('Noncanonical quantity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('canonical numeric(38,0)', $exception->getMessage());
            }
        }
    }

    public function test_term_parameters_are_isolated_from_constructor_arguments(): void
    {
        $max = 1;
        $limits = (object) ['max' => &$max];
        $term = new PlanTermView(
            'term', 'journal', 'feature', 1, FeatureKind::Boolean, RuleState::Enabled, null, OverridePolicy::Forbidden,
            'version', BuiltinFeatureEvaluator::ID, BuiltinFeatureEvaluator::VERSION, '1',
            params: ['entries' => [$limits], 'max' => &$max],
        );
        $max = 2;
        $limits->local = true;

        self::assertSame(1, $term->params['max']);
        self::assertSame(1, $term->params['entries'][0]->max);
        self::assertFalse(isset($term->params['entries'][0]->local));
    }

    public function test_evaluator_applies_exact_narrowing_and_local_block_without_widening(): void
    {
        $large = '99999999999999999999999999999999999998';
        $larger = '99999999999999999999999999999999999999';
        $term = new PlanTermView(
            'term', 'tokens', 'feature', 1, FeatureKind::Metered, RuleState::Limited, $larger, OverridePolicy::NarrowOnly,
            'version', BuiltinFeatureEvaluator::ID, BuiltinFeatureEvaluator::VERSION, '1',
        );
        $evaluator = new BuiltinFeatureEvaluator;
        $overrides = [
            ['action' => 'narrow_limit', 'value' => ['limit_minor' => $large]],
            ['action' => 'narrow_limit', 'value' => ['limit_minor' => $larger]],
            ['action' => 'replace_rule', 'value' => ['rule_state' => 'unlimited']],
        ];
        self::assertSame($large, $evaluator->evaluate($term, $overrides, [])->limitMinor);
        self::assertSame('0', $evaluator->evaluate($term, [['action' => 'narrow_limit', 'value' => ['limit_minor' => '0']]], [])->limitMinor);
        self::assertSame(RuleState::Denied, $evaluator->evaluate($term, [...$overrides, ['action' => 'local_block']], [])->ruleState);
    }
}
