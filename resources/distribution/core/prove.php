<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Testkit\FakeAuthority;
use Tariffler\Testkit\FrozenClock;
use Tariffler\Tests\Consumer\QuotaSandbox;

return static function (Application $app, QuotaSandbox $sandbox, string $profile): array {
    Config::set('tariffler.authority.require_proof_for_read', false);
    $db = $sandbox->connection();
    $space = (string) Str::uuid();
    $plan = (string) Str::uuid();
    $feature = (string) Str::uuid();
    $db->table('trf_spaces')->insert(['id' => $space, 'seller_namespace' => 'test', 'seller_type' => 'seller',
        'seller_external_id' => $space, 'environment' => 'test', 'namespace' => 'test', 'space_key' => $space]);
    $db->table('trf_plans')->insert(['space_id' => $space, 'id' => $plan, 'plan_key' => 'journal', 'family_key' => 'test', 'title' => 'Journal']);
    $db->table('trf_features')->insert(['space_id' => $space, 'id' => $feature, 'feature_key' => 'journal', 'definition_version' => 1,
        'kind' => 'boolean', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID,
        'handler_version' => '1', 'config_schema_ref' => (new Ref('test', 'schema', 'boolean'))->key(), 'config_schema_version' => '1']);
    $school = new Ref('test', 'school', 'reader');
    $source = new Ref('test', 'source', 'consumer');
    $evidence = new Ref('test', 'evidence', 'assignment');
    $proof = static fn (string $action, string $resource, string $op, int $revision, array $input): AdminProof => new AdminProof(
        $school, $source, $space, $action, $resource, $op,
        AdminProof::digest($school, $source, $space, $action, $resource, $op, $revision, $input), new DateTimeImmutable('+5 minutes'),
    );
    $publish = static function (int $number, RuleState $state) use ($app, $space, $plan, $feature, $proof): string {
        $draft = $app->make(CatalogStore::class)->createDraft($space, $plan, $number, terms: [
            'journal' => ['featureId' => $feature, 'ruleState' => $state],
        ]);
        $publisher = $app->make(PublishPlanVersion::class);
        $key = "publish-$number";
        $result = $publisher->publish($space, $draft, 2, $key,
            $proof(PublishPlanVersion::ACTION, $draft, $key, 2, $publisher->input($space, $draft)));

        return $result->resultRef ?? throw new RuntimeException('Publish failed: '.$result->rejection);
    };
    $v1 = $publish(1, RuleState::Enabled);
    $from = new DateTimeImmutable('-1 day');
    $assignment = $app->make(AssignPlan::class)->assign(
        $space, 'school', $v1, $school, $from, null, 0, 'assign',
        $proof(AssignPlan::ACTION, 'school', 'assign', 0, AssignPlan::input($v1, $school, $from, null, $evidence)), $evidence,
    );
    ArchiveApplication::check($assignment->resultRef !== null, 'Assignment failed: '.$assignment->rejection);
    $query = new AccessQuery(new Ref('test', 'space', $space), $school, $school, 'journal');
    $decide = $app->make(DecideAccess::class);
    $before = $decide->decide($query);
    $v2 = $publish(2, RuleState::Denied);
    $commandCount = $db->table('trf_commands')->count();
    $after = $decide->decide($query);
    ArchiveApplication::check($v1 !== $v2 && $before->outcome === DecisionOutcome::Allow && $after->outcome === DecisionOutcome::Allow
        && $before->planVersionId === $v1 && $after->planVersionId === $v1 && $before->termId === $after->termId
        && $db->table('trf_commands')->count() === $commandCount, 'S1 must retain the v1 term and avoid write effects on read.');

    $result = ['call' => DecideAccess::class.'::decide', 'outcome' => $after->outcome->value, 'pinned_plan' => $v1, 'published_plan' => $v2];
    if ($profile === 'dev-testkit') {
        $clock = new FrozenClock(new DateTimeImmutable('2026-12-01T00:59:59+01:00'));
        $authority = new FakeAuthority($clock);
        $authority->grant($query, new Ref('test', 'authority', 'identity'), new Ref('test', 'stream', 'schools'), $school);
        $clock->advance('+1 second');
        $checkedAt = $authority->verify($query, DecideAccess::ACTION)->evidences[0]->checkedAt->format('c');
        ArchiveApplication::check($checkedAt === '2026-12-01T00:00:00+00:00', 'Dev testkit must produce time-bound fixture evidence.');
        $result['call'] = FakeAuthority::class.'::verify';
        $result['testkit_checked_at'] = $checkedAt;
    }

    return $result;
};
