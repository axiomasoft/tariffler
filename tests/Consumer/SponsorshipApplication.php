<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use RuntimeException;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoveragePeriod;
use Tariffler\Sponsorship\Coverage\CoverageRelationship;
use Tariffler\Sponsorship\Coverage\SetCoverage;

final class SponsorshipApplication implements AuthorityVerifier
{
    public const string FEATURE = 'journal';

    public const string CONTEXT = 'school';

    public const string START = '2026-10-01T00:00:00Z';

    public readonly Ref $space;

    public readonly Ref $actor;

    public readonly Ref $viewer;

    public readonly Ref $source;

    public readonly string $featureId;

    private readonly string $plan;

    private readonly string $version;

    /** @var list<string> Relationship scopes returned for decide. */
    public array $relations = [];

    /** @var list<string> Viewer actions denied by the fixture host. */
    public array $denyActions = [];

    public ?DateTimeImmutable $historicalCheckedAt = null;

    /** @var array<string, true> Identity grants keyed by actor, beneficiary and action. */
    private array $accessGrants = [];

    private int $identitySequence = 1;

    public function __construct(private readonly Container $app, bool $requiresContext = false)
    {
        $this->space = new Ref('test', 'space', (string) Str::uuid());
        $this->actor = new Ref('test', 'user', 'actor');
        $this->viewer = new Ref('test', 'user', 'viewer');
        $this->source = new Ref('test', 'source', 'coverage-host');
        $this->featureId = (string) Str::uuid();
        $space = $this->space->externalId;
        $this->plan = (string) Str::uuid();
        $catalog = $app->make(CatalogStore::class);
        $database = $catalog->connection();
        $database->table('trf_spaces')->insert([
            'id' => $space, 'seller_namespace' => 'test', 'seller_type' => 'seller',
            'seller_external_id' => $space, 'environment' => 'test', 'namespace' => 'test', 'space_key' => $space,
        ]);
        $database->table('trf_plans')->insert([
            'space_id' => $space, 'id' => $this->plan, 'plan_key' => 'journal', 'family_key' => 'school', 'title' => 'Journal',
        ]);
        $this->version = $this->publishDefinition($this->featureId, 1, $requiresContext);

        $this->import($this->relationship('coverage'), stream: true);
        $this->import($this->relationship($this->actor->externalId));
        $this->import($this->relationship($this->viewer->externalId));
        $this->import($this->accessRelationship($this->actor, $this->viewer, DecideAccess::ACTION), stream: true);
        $app->instance(AuthorityVerifier::class, $this);
    }

    public function publishDefinition(string $featureId, int $revision, bool $requiresContext): string
    {
        $space = $this->space->externalId;
        $catalog = $this->app->make(CatalogStore::class);
        $database = $catalog->connection();
        $database->table('trf_features')->insert([
            'space_id' => $space, 'id' => $featureId, 'feature_key' => self::FEATURE, 'definition_version' => $revision,
            'kind' => 'boolean', 'requires_context' => $requiresContext, 'handler_id' => BuiltinFeatureEvaluator::ID, 'handler_version' => '1',
            'config_schema_ref' => (new Ref('test', 'schema', 'builtin'))->key(), 'config_schema_version' => '1',
        ]);
        $draft = $catalog->createDraft($space, $this->plan, $revision, terms: [
            self::FEATURE => ['featureId' => $featureId, 'ruleState' => RuleState::Enabled],
        ]);
        $publish = $this->app->make(PublishPlanVersion::class);
        $input = $publish->input($space, $draft);
        $key = 'publish-'.$revision;

        return $this->requireResult($publish->publish(
            $space, $draft, 2, $key, $this->proof(PublishPlanVersion::ACTION, $draft, $key, 2, $input),
        ));
    }

    public function relationship(string $key): CoverageRelationship
    {
        return new CoverageRelationship(
            new Ref('test', 'authority', 'commerce'),
            new Ref('test', 'stream', 'coverage'),
            new Ref('test', 'relationship', $key),
        );
    }

    public function grantRelationship(string $key): CoverageRelationship
    {
        $relationship = $this->relationship($key);
        if (! in_array($key, $this->relations, true)) {
            $this->import($relationship);
            $this->relations[] = $key;
        }

        return $relationship;
    }

    public function grantAccess(Ref $actor, Ref $beneficiary, string ...$actions): void
    {
        foreach ($actions as $action) {
            $relationship = $this->accessRelationship($actor, $beneficiary, $action);
            $this->import($relationship);
            $this->accessGrants[$relationship->subject->key()] = true;
        }
    }

    public function revokeAccess(Ref $actor, Ref $beneficiary, string $action): void
    {
        $relationship = $this->accessRelationship($actor, $beneficiary, $action);
        $sequence = ++$this->identitySequence;
        $this->import($relationship, stream: true, sequence: $sequence);
        $this->import($relationship, sequence: $sequence, epoch: 2, blocked: true);
    }

    public function assignment(
        Ref $owner,
        FundingMode $mode = FundingMode::None,
        ?Ref $basis = null,
        ?Ref $payer = null,
        ?string $context = null,
        ?string $version = null,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $until = null,
        int $revision = 0,
        int $priority = 0,
    ): string {
        $from ??= new DateTimeImmutable(self::START);
        $version ??= $this->version;
        $evidence = new Ref('test', 'evidence', 'assignment');
        $key = 'assign-'.$owner->externalId.($context === null ? '' : '-'.$context);
        $operation = "$key-$revision";
        $input = AssignPlan::input($version, $owner, $from, $until, $evidence, $context, priority: $priority, fundingMode: $mode,
            includedBasis: $basis, overageBasis: $basis, payer: $payer);

        return $this->requireResult($this->app->make(AssignPlan::class)->assign(
            $this->space->externalId, $key, $version, $owner, $from, $until, $revision, $operation,
            $this->proof(AssignPlan::ACTION, $key, $operation, $revision, $input), $evidence, $context, priority: $priority, fundingMode: $mode,
            includedBasis: $basis, overageBasis: $basis, payer: $payer,
        ));
    }

    public function set(string $key, CoverageEdge $edge, int $revision = 0, ?CoveragePeriod $period = null, string $attempt = ''): CatalogResult
    {
        $period ??= new CoveragePeriod(new DateTimeImmutable(self::START));

        return $this->app->make(SetCoverage::class)->setCoverage($key, $revision, $edge, $period, $this->proof(
            SetCoverage::ACTION, $key, "set-$key-$revision$attempt", $revision, SetCoverage::input($edge, $period),
        ));
    }

    public function query(
        Ref $beneficiary,
        string $at = '2026-10-05T00:00:00Z',
        ?int $knownEpoch = null,
        ?string $context = self::CONTEXT,
        ?DateTimeImmutable $knownAt = null,
        ?Ref $actor = null,
        ?Ref $viewer = null,
    ): AccessQuery {
        return new AccessQuery($this->space, $actor ?? $this->actor, $beneficiary, self::FEATURE, $context,
            new DateTimeImmutable($at), knownAt: $knownAt, knownEpoch: $knownEpoch, viewer: $viewer ?? $this->viewer);
    }

    /** @param array<string, mixed> $input */
    public function proof(string $action, string $resource, string $key, int $revision, array $input): AdminProof
    {
        $space = $this->space->externalId;

        return new AdminProof(
            $this->actor, $this->source, $space, $action, $resource, $key,
            AdminProof::digest($this->actor, $this->source, $space, $action, $resource, $key, $revision, $input),
            new DateTimeImmutable('+5 minutes'),
        );
    }

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $historical = $query->knownEpoch !== null || $query->knownAt !== null;
        $checked = ($historical ? $this->historicalCheckedAt : null) ?? new DateTimeImmutable('-1 second');
        $relationship = $this->accessRelationship($query->actor, $query->beneficiary, $action);
        $relationships = [];
        if (isset($this->accessGrants[$relationship->subject->key()])) {
            $relationships[] = $relationship;
        } elseif (in_array($query->actor->key(), [$this->actor->key(), $this->viewer->key()], true)) {
            $relationships[] = $this->relationship($query->actor->externalId);
        }
        if ($relationships !== [] && $action === DecideAccess::ACTION) {
            array_push($relationships, ...array_map($this->relationship(...), $this->relations));
        }
        $evidence = [];
        foreach ($relationships as $relationship) {
            $evidence[] = new AuthorityEvidence(
                $relationship->authority, $relationship->stream, $relationship->subject, 1, 1,
                $checked, $checked->modify('+5 minutes'), $action,
                in_array($action, $this->denyActions, true) ? EvidenceOutcome::Deny : EvidenceOutcome::Allow,
            );
        }

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, $evidence);
    }

    public function requireResult(CatalogResult $result): string
    {
        return $result->resultRef ?? throw new RuntimeException('Fixture command failed: '.$result->rejection);
    }

    private function accessRelationship(Ref $actor, Ref $beneficiary, string $action): CoverageRelationship
    {
        return new CoverageRelationship(
            new Ref('test', 'authority', 'identity'),
            new Ref('test', 'stream', 'family-access'),
            new Ref('test', 'relationship', hash('sha256', CanonicalJson::encode([$actor, $beneficiary, $action]))),
        );
    }

    private function import(CoverageRelationship $relationship, bool $stream = false, int $sequence = 1, int $epoch = 1, bool $blocked = false): void
    {
        $authority = $relationship->authority;
        $streamRef = $relationship->stream;
        $subject = $stream ? null : $relationship->subject;
        $kind = $subject === null ? AuthorityHeadKind::Stream : AuthorityHeadKind::Subject;
        $resource = ApplyAuthorityChange::resource($authority, $streamRef, $subject);
        $key = 'authority-'.hash('sha256', $resource)."-$sequence";
        $input = ApplyAuthorityChange::input($authority, $streamRef, $kind, $subject, $sequence, $epoch, $blocked, '1');
        $receipt = $this->app->make(ApplyAuthorityChange::class)->apply(
            $this->space->externalId, $authority, $streamRef, $kind, $subject, $sequence, $epoch, $blocked, '1', $key,
            $this->proof(ApplyAuthorityChange::ACTION, $resource, $key, $sequence, $input),
        );
        if ($receipt->resultCode !== CommandResultCode::Succeeded) {
            throw new RuntimeException('Fixture authority import failed: '.$receipt->resultCode->value);
        }
    }
}
