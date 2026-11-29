<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\DelegatedCoverage;
use Tariffler\Tests\Consumer\SponsorshipApplication;

require __DIR__.'/SponsorshipApplication.php';

return static function (Application $app): array {
    $contributors = $app->make(Extensions::class)->resolve(CoverageContributor::class);
    ArchiveApplication::check(count($contributors) === 1 && $contributors[0] instanceof DelegatedCoverage,
        'Packman must discover the sponsorship contributor.');
    $fixture = new SponsorshipApplication($app);
    $sponsor = new Ref('test', 'school', 'sponsor');
    $school = new Ref('test', 'school', 'beneficiary');
    $assignment = $fixture->assignment($sponsor);
    $fixture->requireResult($fixture->set('journal', new CoverageEdge(
        $assignment, $sponsor, $school, $fixture->grantRelationship('journal'), SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
    )));
    $decision = $app->make(ExplainAccess::class)->explain($fixture->query($school));
    ArchiveApplication::check($decision->outcome === DecisionOutcome::Allow && $decision->reason === DecisionReason::Delegated
        && $decision->assignmentId === $assignment && $decision->includedFunding === null && $decision->overageFunding === null
        && $decision->coverageSelector === 'journal' && $decision->payerRef === null,
        'Sponsored boolean access must resolve without a financial binding.');

    return ['call' => ExplainAccess::class.'::explain', 'decision' => $decision];
};
