<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Tests\Consumer\ConsumerData;
use Tariffler\Tests\Consumer\QuotaFixture as Check;
use Tariffler\Tests\Consumer\QuotaSandbox;
use Tariffler\Tests\Consumer\QuotaScenarios;

require __DIR__.'/QuotaFixture.php';
require __DIR__.'/QuotaScenarios.php';

return static function (Application $app, QuotaSandbox $sandbox, string $profile): array {
    $sponsored = $profile === 'runtime-all';
    $scenarios = new QuotaScenarios($app, $sandbox, $sponsored);
    $proof = [
        'call' => SettleUsage::class.'::settle',
        'fixture' => ConsumerData::E35,
        'self_pay' => $scenarios->direct(),
        'shared' => $scenarios->shared(),
        'replacements' => $scenarios->replacements(),
        'annual' => $scenarios->annual(),
        'release_contracts' => $scenarios->releaseContracts(),
    ];
    $s12 = json_decode(file_get_contents(__DIR__.'/e34-receipt.json'), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    Check::same($s12['old_window_generations'][0]['payload']['generation'], $proof['shared']['reseal'][0], 'E3.4 first generation');
    Check::same($s12['old_window_generations'][1]['payload']['generation'], $proof['shared']['reseal'][1], 'E3.4 repaired generation');
    Check::same($s12['outbox_revisions'][0]['quantity'], $proof['shared']['B_initial_export']['quantity'], 'E3.4 original export');
    Check::same($s12['outbox_revisions'][1]['quantity'], $proof['replacements']['150'][1], 'E3.4 zero replacement');
    $proof['upstream']['E3.4'] = hash_file('sha256', __DIR__.'/e34-receipt.json');
    if ($sponsored) {
        $e23 = json_decode(file_get_contents(__DIR__.'/e23-receipt.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['outcome', 'reason', 'selector', 'included', 'overage', 'payer'] as $field) {
            Check::same($e23['mixed'][$field], $proof['shared']['coverage'][$field], 'E2.3 mixed coverage '.$field);
        }
        $proof['upstream']['E2.3'] = hash_file('sha256', __DIR__.'/e23-receipt.json');
        $proof['tranche'] = $scenarios->tranche();
    }

    return $proof;
};
