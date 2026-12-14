<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Tests\Consumer\ConsumerData as Fixture;

final class QuotaFixture implements BillingRouteSupport
{
    public readonly string $space;

    public readonly string $meter;

    public readonly string $version;

    public readonly ConsumerAuthority $authority;

    public readonly ConsumerClock $clock;

    public readonly FundingCalendar $calendar;

    public readonly DateTimeImmutable $start;

    public readonly PostgresConnection $db;

    /** @var array<string, array{payer: Ref, price: Ref, meter: string, unit: string}> */
    private array $routes = [];

    private readonly Ref $source;

    private readonly Ref $evidence;

    private readonly string $feature;

    /** @param string|array{space: string, meter: string, version: string, feature: string}|null $existing */
    public function __construct(
        public readonly Container $app,
        public readonly QuotaSandbox $sandbox,
        ?DateTimeImmutable $at = null,
        string|array|null $existing = null,
    ) {
        $this->clock = new ConsumerClock($at ?? new DateTimeImmutable('2026-11-30T23:45:00Z'));
        $this->start = $this->clock->now()->modify('first day of this month')->setTime(0, 0);
        $sandbox->sync($this->clock);
        $this->db = $sandbox->connection();
        $this->authority = new ConsumerAuthority($this->clock);
        $app->instance(AuthorityVerifier::class, $this->authority);
        $app->instance(BillingRouteSupport::class, $this);
        if ($app instanceof \Illuminate\Container\Container) {
            $app->forgetScopedInstances();
        }
        $this->source = Fixture::ref('source', 'quota-worker');
        $this->evidence = Fixture::ref('evidence', 'e35-agreement');
        $this->calendar = new FundingCalendar(Fixture::ref('calendar', 'utc'), 'v1', 'UTC');

        if (is_string($existing)) {
            $this->space = $existing;
            $this->feature = $this->db->table('trf_features')->where('space_id', $this->space)->where('feature_key', 'tokens')->sole()->id;
            $this->version = $this->db->table('trf_plan_versions')->where('space_id', $this->space)->sole()->id;
            $this->meter = $this->db->table('trf_meters')->where('space_id', $this->space)->where('meter_key', 'token')->sole()->id;
            $this->grantAccess();

            return;
        }

        if (is_array($existing)) {
            $this->space = $existing['space'];
            $this->feature = $existing['feature'];
            $this->version = $existing['version'];
            $this->meter = $existing['meter'];

            return;
        }

        $this->space = (string) Str::uuid();
        $this->db->table('trf_spaces')->insert(Fixture::space($this->space));
        $plan = (string) Str::uuid();
        $this->feature = (string) Str::uuid();
        $this->db->table('trf_plans')->insert([
            'space_id' => $this->space, 'id' => $plan, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'Tokens',
        ]);
        $this->db->table('trf_features')->insert([
            'space_id' => $this->space, 'id' => $this->feature, 'feature_key' => 'tokens', 'definition_version' => 1,
            'kind' => 'metered', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1', 'config_schema_ref' => Fixture::ref('schema', 'builtin')->key(), 'config_schema_version' => '1',
        ]);
        $draft = $app->make(CatalogStore::class)->createDraft($this->space, $plan, 1, terms: [
            'tokens' => ['featureId' => $this->feature, 'ruleState' => RuleState::Unlimited],
        ]);
        $publish = $app->make(PublishPlanVersion::class);
        $result = $publish->publish($this->space, $draft, 2, 'publish',
            $this->proof(PublishPlanVersion::ACTION, $draft, 'publish', $publish->input($this->space, $draft), 2));
        $this->version = $result->resultRef ?? throw new RuntimeException('Publish: '.$result->rejection);

        $this->meter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => $this->space, 'id' => $this->meter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => hash('sha256', Fixture::E35),
        ]);

        $this->grantAccess(import: true);
    }

    private function grantAccess(bool $import = false): void
    {
        $authority = Fixture::ref('authority', 'identity');
        $stream = Fixture::ref('stream', 'schools');
        if ($import) {
            $this->head($authority, $stream);
        }
        foreach (['A', 'B'] as $school) {
            $this->allowSchool($school, recordHead: $import);
        }
    }

    /** @return array{space: string, meter: string, version: string, feature: string} */
    public function references(): array
    {
        return ['space' => $this->space, 'meter' => $this->meter, 'version' => $this->version, 'feature' => $this->feature];
    }

    public function allowSchool(string $school, bool $recordHead = false): void
    {
        $authority = Fixture::ref('authority', 'identity');
        $stream = Fixture::ref('stream', 'schools');
        $query = $this->query($school);
        if ($recordHead) {
            $this->head($authority, $stream, $query->actor);
        }
        $this->authority->grant($query, $authority, $stream, $query->actor);
    }

    public function query(string $school): AccessQuery
    {
        return Fixture::school($this->space, $school);
    }

    public function head(Ref $authority, Ref $stream, ?Ref $subject = null): void
    {
        $kind = $subject === null ? AuthorityHeadKind::Stream : AuthorityHeadKind::Subject;
        $resource = ApplyAuthorityChange::resource($authority, $stream, $subject);
        $key = 'head-'.hash('sha256', $resource);
        $input = ApplyAuthorityChange::input($authority, $stream, $kind, $subject, 1, 1, false, '1');
        self::result($this->app->make(ApplyAuthorityChange::class)->apply(
            $this->space, $authority, $stream, $kind, $subject, 1, 1, false, '1', $key,
            $this->proof(ApplyAuthorityChange::ACTION, $resource, $key, $input, 1),
        ), reference: false);
    }

    public function assign(string $key, Ref $subject, int $priority = 0, ?Ref $basis = null, ?Ref $payer = null,
        ?DateTimeImmutable $from = null, int $revision = 0): string
    {
        $mode = $basis === null ? FundingMode::None : FundingMode::SelfPay;
        $from ??= $this->start;
        $input = AssignPlan::input($this->version, $subject, $from, null, $this->evidence, 'school',
            priority: $priority, fundingMode: $mode, includedBasis: $basis, overageBasis: $basis, payer: $payer, slot: $key);
        $operation = "assign-$key-$revision";
        $result = $this->app->make(AssignPlan::class)->assign(
            $this->space, $key, $this->version, $subject, $from, null, $revision, $operation,
            $this->proof(AssignPlan::ACTION, $key, $operation, $input, $revision), $this->evidence, 'school',
            priority: $priority, fundingMode: $mode, includedBasis: $basis, overageBasis: $basis, payer: $payer, slot: $key,
        );

        return $result->resultRef ?? throw new RuntimeException('Assign: '.$result->rejection);
    }

    public function block(string $school): void
    {
        $subject = $this->query($school)->beneficiary;
        $authority = Fixture::ref('authority', 'identity');
        $input = SetOverride::input($subject, $this->feature, OverrideAction::LocalBlock, $this->start, null, $authority, $this->evidence, 'school');
        $result = $this->app->make(SetOverride::class)->override(
            $this->space, 'block', $subject, $this->feature, OverrideAction::LocalBlock, $this->start, null, 0, 'block',
            $this->proof(SetOverride::ACTION, 'block', 'block', $input), $authority, $this->evidence, 'school',
        );
        self::same(null, $result->rejection, 'Set local block');
    }

    public function pool(string $label, ?string $meter = null, PoolMode $mode = PoolMode::FiniteGrants, ?string $capacity = null): string
    {
        $args = [Fixture::ref('owner', $label), $meter ?? $this->meter, $mode, $this->calendar, $capacity];
        $key = "pool-$label";

        return self::result($this->app->make(ConfigureFunding::class)->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, $key, $key, ConfigureFunding::poolInput(...$args)), ...$args,
        ));
    }

    public function grant(string $pool, string $operation, array $args): CommandReceipt
    {
        return $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $pool, $operation, GrantLedger::issueInput(...$args)), ...$args,
        );
    }

    public function bind(string $school, string $assignment, Ref $basis, string $selector, string $pool, string $limit, ?string $meter = null): void
    {
        $args = [$assignment, $basis, $selector, $this->query($school)->beneficiary, $meter ?? $this->meter, $pool,
            $this->start, null, $school, $limit, $this->calendar];
        $key = 'binding-'.$school.($meter === null ? '' : "-$meter");
        self::result($this->app->make(ConfigureFunding::class)->bindPool(
            $this->proof(ConfigureFunding::BIND_POOL, $key, $key, ConfigureFunding::bindingInput(...$args)), 0, ...$args,
        ));
    }

    public function registerMeter(MeterDefinition $meter): string
    {
        $version = $meter->version();

        return self::result($this->app->make(ConfigureFunding::class)->registerMeter(
            $this->proof(ConfigureFunding::REGISTER_METER, $meter->id(), 'register-meter-'.$version,
                ConfigureFunding::meterInput($version, $meter)),
            $version, $meter,
        ));
    }

    public function meter(string $key, string $unit, MeterAggregation $aggregation): string
    {
        $id = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => $this->space, 'id' => $id, 'meter_key' => $key, 'version' => 'v1', 'unit' => $unit,
            'scale' => 0, 'aggregation' => $aggregation->value, 'dimension_schema' => '{}', 'handler_id' => $key,
            'handler_version' => 'v1', 'digest' => hash('sha256', $key.'@v1'),
        ]);

        return $id;
    }

    public function consent(Ref $basis, Ref $payer, string $cap, string $price = 'token-v1', ?string $meter = null,
        string $unit = 'token', string $component = 'overage'): string
    {
        $priceRef = Fixture::ref('price', $price);
        $meter ??= $this->meter;
        $this->allowRoute($basis, $payer, $price, $meter, $unit);
        $args = ['cap-'.$payer->externalId, $basis, $payer, $payer, Fixture::ref('agreement', $basis->externalId),
            'v1', Fixture::ref('component', $component), $meter, $unit, $cap, $this->calendar,
            'postpaid', $this->evidence, hash('sha256', $this->evidence->key()), $this->start, null, $priceRef, 'v1'];
        $key = 'consent-'.$payer->externalId;

        return self::result($this->app->make(ConfigureFunding::class)->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, $key, $key, ConfigureFunding::consentInput(...$args)), 0, ...$args,
        ));
    }

    public function allowRoute(Ref $basis, Ref $payer, string $price = 'token-v1', ?string $meter = null, string $unit = 'token'): void
    {
        $this->routes[$basis->key()] = [
            'payer' => $payer,
            'price' => Fixture::ref('price', $price),
            'meter' => $meter ?? $this->meter,
            'unit' => $unit,
        ];
    }

    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
    {
        $route = $this->routes[$basis->key()] ?? null;
        if ($route === null || $meter !== $route['meter'] || $unit !== $route['unit'] || $priceRef->key() !== $route['price']->key()) {
            return null;
        }
        self::same(0, $this->db->transactionLevel(), 'Billing qualification on writer');
        self::same(0, $this->sandbox->connection(direct: true)->transactionLevel(), 'Billing qualification on direct connection');

        $payer = $route['payer'];

        return new BillingRouteProof('v1', $this->clock->now()->modify('+5 minutes'), [
            'customerRef' => $payer, 'billingAccountRef' => Fixture::ref('account', $payer->externalId),
            'mappingRef' => Fixture::ref('mapping', $basis->externalId), 'priceRef' => $priceRef,
        ]);
    }

    public function window(string $period, DateTimeImmutable $from, DateTimeImmutable $until, Ref ...$bases): string
    {
        $id = (string) Str::uuid();
        $this->app->make(RecordSourceInput::class)->registerWindow(
            $this->space, $id, 'school-usage', $period, $from, $until, $bases, ["worker/$period" => $this->source],
            Fixture::ref('seller', $this->space), 'test', Fixture::ref('source', 'billium'),
        );

        return $id;
    }

    public function reserve(string $school, string $work, string $maximum, ?string $meter = null): ReservationReceipt
    {
        $meter ??= $this->meter;
        $query = $this->query($school);
        $identity = $this->identity($query, ReserveUsage::ACTION, $work, ReserveUsage::input($query, $meter, $maximum));

        return $this->app->make(ReserveUsage::class)->reserve($identity, $query, $meter, $maximum);
    }

    public function release(string $school, string $work, ReservationReceipt $hold): ReservationReceipt
    {
        $query = $this->query($school);
        $args = [$hold->reservationId, $hold->stateVersion, $hold->fence];
        $identity = $this->identity($query, DispatchReservation::RELEASE, "release-$work", DispatchReservation::input($query, ...$args));

        return $this->app->make(DispatchReservation::class)->release($identity, $query, ...$args);
    }

    public function dispatch(string $school, string $work, ReservationReceipt $hold): ReservationReceipt
    {
        $query = $this->query($school);
        $args = [$hold->reservationId, $hold->stateVersion, $hold->fence, "attempt-$work"];
        $identity = $this->identity($query, DispatchReservation::AUTHORIZE, "send-$work", DispatchReservation::input($query, ...$args));

        return $this->app->make(DispatchReservation::class)->authorizeDispatch($identity, $query, ...$args);
    }

    public function fact(ReservationReceipt $hold, string $work, string $quantity, SourcePosition $position,
        ?AllocationResult $previous = null, ?DateTimeImmutable $at = null): UsageFact
    {
        $at ??= $this->clock->now();

        return new UsageFact($this->source, "fact-$work", $hold->attempt, $this->meter, 'token', $quantity, $at,
            $at->modify('+1 second'), $this->evidence, workRef: $work, revision: $previous === null ? 1 : 2,
            predecessorDigest: $previous?->digest, snapshotId: $hold->snapshotId, positions: [$position]);
    }

    public function settle(string $school, ReservationReceipt $hold, UsageFact $fact, ?string $key = null): AllocationResult
    {
        $query = $this->query($school);
        $identity = $this->identity($query, SettleUsage::SETTLE, $key ?? 'settle-'.$fact->factId,
            SettleUsage::settleInput($query, $hold->reservationId, $fact), $fact->source);

        return $this->app->make(SettleUsage::class)->settle($identity, $query, $hold->reservationId, $fact);
    }

    public function correct(string $school, UsageFact $fact, string $key): AllocationResult
    {
        $query = $this->query($school);
        $reason = Fixture::ref('reason', 'supplier-replacement');
        $identity = $this->identity($query, CorrectUsage::ACTION, $key, CorrectUsage::input($query, $fact, $reason));

        return $this->app->make(CorrectUsage::class)->correct($identity, $query, $fact, $reason);
    }

    public function identity(AccessQuery $query, string $action, string $work, array $input, ?Ref $source = null): CommandIdentity
    {
        $identity = CommandIdentity::fromPayload($query->space, $source ?? $this->source, $action, $work, $input);
        $this->authority->bind($identity, $query);

        return $identity;
    }

    public function proof(string $action, string $resource, string $key, array $input, int $revision = 0): AdminProof
    {
        $actor = Fixture::ref('actor', 'admin');
        $digest = AdminProof::digest($actor, $this->source, $this->space, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $this->source, $this->space, $action, $resource, $key, $digest, $this->clock->now()->modify('+5 minutes'));
    }

    public function advance(string $interval): void
    {
        $this->clock->advance($interval);
        $this->sandbox->sync($this->clock);
    }

    public static function result(CommandReceipt $receipt, bool $reference = true): string
    {
        self::same(CommandResultCode::Succeeded, $receipt->resultCode, $receipt->kind.' '.json_encode($receipt->resultBody, JSON_THROW_ON_ERROR));

        return $receipt->resultRef ?? ($reference ? throw new RuntimeException('Missing result reference for '.$receipt->kind) : '');
    }

    public static function same(mixed $expected, mixed $actual, string $step): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($step.' expected '.var_export($expected, true).' but got '.var_export($actual, true));
        }
    }
}

final class ConsumerData
{
    public const string E35 = 'tariffler.e3.5.v1';

    public static function ref(string $type, string $id): Ref
    {
        return new Ref('fixture', $type, $id);
    }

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

final class ConsumerClock implements ClockInterface
{
    private DateTimeImmutable $instant;

    public function __construct(DateTimeImmutable $instant)
    {
        $this->set($instant);
    }

    public function now(): DateTimeImmutable
    {
        return $this->instant;
    }

    public function set(DateTimeImmutable $instant): void
    {
        $this->instant = $instant->setTimezone(new DateTimeZone('UTC'));
    }

    public function advance(string $interval): void
    {
        $this->set($this->instant->modify($interval));
    }
}

final class ConsumerAuthority implements AuthorityVerifier
{
    private array $relationships = [];

    private array $denied = [];

    private array $digests = [];

    public function __construct(private readonly ClockInterface $clock) {}

    public function grant(AccessQuery $query, Ref $authority, Ref $stream, Ref $subject): void
    {
        $this->relationships[self::pair($query)][] = [$authority, $stream, $subject];
    }

    public function revoke(AccessQuery $query): void
    {
        $this->denied[self::pair($query)] = true;
    }

    public function bind(CommandIdentity $command, AccessQuery $query): void
    {
        $this->digests[self::pair($query)][$command->kind][$command->operationKey] = $command->inputDigest;
    }

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $pair = self::pair($query);
        $now = $query->knownAt ?? $this->clock->now();
        $outcome = isset($this->denied[$pair]) ? EvidenceOutcome::Deny : EvidenceOutcome::Allow;
        $digests = $this->digests[$pair][$action] ?? [];
        $digest = $operationKey === null ? null : ($digests[$operationKey] ?? null);
        $evidences = [];
        foreach ($this->relationships[$pair] ?? [] as [$authority, $stream, $subject]) {
            $evidences[] = new AuthorityEvidence($authority, $stream, $subject, 1, 1, $now, $now->modify('+5 minutes'), $action, $outcome, $digest);
        }

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, $evidences);
    }

    private static function pair(AccessQuery $query): string
    {
        return CanonicalJson::encode([$query->space, $query->actor, $query->beneficiary]);
    }
}
