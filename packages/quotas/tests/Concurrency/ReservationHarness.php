<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Concurrency;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\BillingRouteProof;

final class ReservationHarness implements AuthorityVerifier, BillingRouteSupport
{
    public const string SPACE = 'e3200000-0000-4000-8000-000000000001';

    public const string PREFIX = 'e32_';

    public ?string $digest = null;

    public string $routeVersion = 'v1';

    public bool $noEffect = false;

    /** @var list<string> */
    public array $unavailableActions = [];

    public static function configure(Application $app, string $schema): self
    {
        $postgres = Config::array('database.connections.pgsql');
        Config::set('database.connections.pgsql', array_replace($postgres, [
            'search_path' => [$schema, 'public'], 'prefix' => self::PREFIX, 'direct' => ['host' => $postgres['host']],
        ]));
        Config::set('tariffler.connection', null);
        Config::set('tariffler.lock_timeout_ms', 5000);
        Config::set('database.connections.tariffler_unused_default', [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '1',
            'database' => 'tariffler_unused_default',
            'username' => 'tariffler_unused',
            'password' => '',
        ]);
        Config::set('database.default', 'tariffler_unused_default');
        $fixture = new self;
        $app->instance(AuthorityVerifier::class, $fixture);
        $app->instance(BillingRouteSupport::class, $fixture);

        return $fixture;
    }

    public static function ref(string $type, string $id): Ref
    {
        return new Ref('fixture', $type, $id);
    }

    public static function query(string $school): AccessQuery
    {
        $subject = self::ref('school', $school);

        return new AccessQuery(self::ref('space', self::SPACE), $subject, $subject, 'tokens');
    }

    public function identity(AccessQuery $query, string $kind, string $key, array $input): CommandIdentity
    {
        $identity = CommandIdentity::fromPayload($query->space, self::ref('source', 'worker'), $kind, $key, $input);
        $this->digest = $identity->inputDigest;

        return $identity;
    }

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $now = CommandJournal::now(CentralConnection::database(direct: true));
        $unavailable = in_array($action, $this->unavailableActions, true) || ($action === 'release_no_effect' && ! $this->noEffect);
        $outcome = $unavailable ? EvidenceOutcome::Unavailable : EvidenceOutcome::Allow;

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [
            new AuthorityEvidence(self::ref('authority', 'identity'), self::ref('stream', 'schools'), $query->actor,
                1, 1, $now, $now->modify('+10 minutes'), $action, $outcome, $this->digest),
        ]);
    }

    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
    {
        $db = CentralConnection::database(direct: true);
        if ($db->transactionLevel() !== 0 || CentralConnection::database()->transactionLevel() !== 0) {
            throw new \LogicException('Billing qualification ran inside a transaction.');
        }
        if ($unit !== 'token' || $priceRef->externalId !== 'token-v1') {
            return null;
        }

        return new BillingRouteProof($this->routeVersion, CommandJournal::now($db)->modify('+10 minutes'), [
            'customerRef' => self::ref('customer', 'M1'), 'billingAccountRef' => self::ref('account', 'M1'),
            'mappingRef' => self::ref('mapping', 'M1-v1'), 'priceRef' => $priceRef,
        ]);
    }
}
