# Пошаговая спецификация срезов Tariffler (`E1.1`–`E7.3`)

Документ фиксирует ABI ядра и границы каждого пункта исполнения из [execution.md](execution.md) на основании [README.md](README.md), [architecture.md](architecture.md), [data-model.md](data-model.md), [implementation-map.md](implementation-map.md) и [ci.md](ci.md). Заголовки `## E<phase>.<item>` совпадают с ID строк таблицы в `execution.md` для машинного извлечения в [launch.py](workflows/launch.py).

Для запуска отдельного задания открыть его [рабочую карточку](specs/README.md) и [примеры с ожидаемыми ответами](examples/README.md). Лаунчер передаёт исполнителю срез ABI, карточку и конкретные данные его пункта.

---

# Зафиксированный ABI ядра (PHP-сигнатуры, Enum, DTO, конфиг)

Минимальный runtime: PHP `>=8.4 <8.6`, Laravel / Illuminate `^13.0`, PostgreSQL 16+ (`btree_gist`), `axiomasoft/packman-plugins:^0.1.2`, `axiomasoft/packman:^0.1.2`. Корневой PSR-4 namespace ядра (`packages/core`, пакет `axiomasoft/tariffler`) — `Tariffler\Core\`.

## Ключевые Enum (`Tariffler\Core\Enums\*` и статусы ресурсов `Tariffler\Quotas\Enums\*`)

| Enum (backed `string`) | Значения (`case => 'value'`) | Где фиксируется |
|---|---|---|
| `DecisionOutcome` | `Allow = 'allow'`, `Deny = 'deny'`, `Unresolved = 'unresolved'` | A2, `CoverageDecision` |
| `EvidenceOutcome` | `Allow = 'allow'`, `Deny = 'deny'`, `Unavailable = 'unavailable'` | A2, `AuthorityEvidence`, `AuthorityVerifier` |
| `DecisionReason` | `Allowed = 'allowed'`, `SelfPay = 'self_pay'`, `Delegated = 'delegated'`, `ContextRequired = 'context_required'`, `AuthorityRevoked = 'authority_revoked'`, `AuthorityUnavailable = 'authority_unavailable'`, `NoRule = 'no_rule'`, `LocalBlock = 'local_block'`, `RuleDenied = 'rule_denied'`, `AmbiguousCoverage = 'ambiguous_coverage'`, `MissingPoolBinding = 'missing_pool_binding'`, `HistoryUnavailable = 'history_unavailable'`, `UnresolvedChain = 'unresolved_chain'` | A2, D6, S1–S5 |
| `RuleState` (`rule_state`) | `Denied = 'denied'`, `Enabled = 'enabled'`, `Limited = 'limited'`, `Unlimited = 'unlimited'` | A2, D2 (`trf_plan_terms`) |
| `FundingMode` (`funding_mode`) | `None = 'none'`, `Direct = 'direct'`, `SelfPay = 'self_pay'`, `Delegated = 'delegated'` | Кандидаты D3 допускают delegated. D2 ограничивает прямые назначения none/direct/self_pay. |
| `PlanVersionState` | `Draft = 'draft'`, `Published = 'published'`, `Retired = 'retired'` | D2 (`trf_plan_versions`) |
| `FeatureKind` | `Boolean = 'boolean'`, `Metered = 'metered'` | A2, D2 (`trf_features.kind`) |
| `OverridePolicy` (`override_policy`) | `Forbidden = 'forbidden'`, `NarrowOnly = 'narrow_only'`, `Allowed = 'allowed'` | A2, D2 (`trf_plan_terms`) |
| `OverrideAction` | `LocalBlock = 'local_block'`, `NarrowLimit = 'narrow_limit'`, `ReplaceRule = 'replace_rule'` | A2, D2 (`trf_overrides.action`) |
| `AuthorityHeadKind` (`head_kind`) | `Stream = 'stream'`, `Subject = 'subject'` | D2 (`trf_authority_heads`) |
| `CommandResultCode` (`result_code`) | `Succeeded = 'succeeded'`, `Rejected = 'rejected'`, `IdempotencyConflict = 'idempotency_conflict'`, `Busy = 'busy'` | A3, D2 (`trf_commands`), D6 |
| `ReservationState` (`Tariffler\Quotas\Enums`) | `Held = 'held'`, `Dispatching = 'dispatching'`, `PendingReconciliation = 'pending_reconciliation'`, `Settled = 'settled'`, `Released = 'released'`, `Expired = 'expired'` | A3, D4 (`trf_reservations.state`) |
| `AllocationKind` (`Tariffler\Quotas\Enums`) | `Included = 'included'`, `Billable = 'billable'`, `Unresolved = 'unresolved'` | D5 (`trf_usage_allocations`) |
| `ResolutionDisposition` (`Tariffler\Quotas\Enums`) | `PlatformAbsorbed = 'platform_absorbed'` | A3, D5 (`trf_resolutions`) |
| `MeterAggregation` (`Tariffler\Quotas\Enums`) | `Additive = 'additive'`, `SeatOccupancy = 'seat_occupancy'`, `StorageGauge = 'storage_gauge'` | D3 (`trf_meters`) |
| `PoolMode` (`Tariffler\Quotas\Enums`) | `FiniteGrants = 'finite_grants'`, `Unlimited = 'unlimited'`, `Seats = 'seats'` | D4 (`trf_pool_balances`) |
| `GaugeSampleState` (`Tariffler\Quotas\Enums`) | `Active = 'active'`, `Retracted = 'retracted'` | D4 (`trf_gauge_samples`) |

## Публичные контракты (`Tariffler\Core\Contracts\*`)

Слоты `CoverageContributor` и `FeatureEvaluator` объявляются через `CorePlugin` (`Packman\Plugins\Contracts\Registry\ExtensionPlugin`) с использованием `PluginRegistrar::defineSlot(...)`; `HandlerRegistry::resolve(string $slotContract, string $handlerId, string $version)` обращается к `Packman\Plugins\Contracts\Contributions\Extensions::handler($slotContract, $key)`.

```php
<?php

declare(strict_types=1);

namespace Tariffler\Core\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AuthorityVerifier
{
    /** Проверяет права актора до экономической TX. Отсутствие привязки закрывает защищённый запрос. */
    public function verify(
        AccessQuery $query,
        string $action,
        ?string $operationKey = null,
    ): AuthorityProof;
}

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CoverageContributor
{
    /**
     * Читает согласованный срез локальной политики без побочных эффектов.
     *
     * @return list<CoverageCandidate>
     */
    public function candidates(
        AccessQuery $query,
        AuthorityProof $proof,
        PolicyView $policyView,
    ): array;
}

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface FeatureEvaluator
{
    public function id(): string;

    public function version(): string;

    /** @param array<string, mixed> $params */
    public function validate(array $params, string $schemaVersion): void;

    /**
     * Чистая оценка терма с учётом активных overrides и контекста (без списаний и внешнего I/O).
     *
     * @param  list<array<string, mixed>>  $overrides
     * @param  array<string, mixed>  $context
     */
    public function evaluate(
        PlanTermView $term,
        array $overrides,
        array $context,
    ): FeatureEvaluation;
}
```

## Ключевые DTO ядра (`Tariffler\Core\Data\*`)

Все DTO `readonly`, неизменяемы, без ссылок на пакеты `quotas`, `sponsorship`, `Billium`, `AiCore`. Отображаемые имена и PHP FQCN исключены из персистентных ключей и дайджестов (D1).

```php
<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;

final readonly class Ref
{
    public function __construct(
        public string $namespace,
        public string $type,
        public string $externalId,
    ) {}
}

final readonly class AccessQuery
{
    public function __construct(
        public Ref $space,
        public Ref $actor,
        public Ref $beneficiary,
        public string $featureKey,
        public ?string $serviceContext = null,
        public ?DateTimeImmutable $effectiveAt = null,
        public ?DateTimeImmutable $knownAt = null,
        public ?int $knownEpoch = null,
        public ?Ref $viewer = null,
        public ?Ref $seller = null,
        public ?string $environment = null,
    ) {}
}

final readonly class AuthorityEvidence
{
    public function __construct(
        public Ref $authorityRef,
        public Ref $streamScopeRef,
        public Ref $subjectScopeRef,
        public int $expectedEpoch,
        public int $minimumSourceSeq,
        public DateTimeImmutable $checkedAt,
        public DateTimeImmutable $validUntil,
        public string $scope,
        public EvidenceOutcome $outcome,
        public ?string $digest = null,
    ) {}
}

final readonly class AuthorityProof
{
    /** @param list<AuthorityEvidence> $evidences */
    public function __construct(
        public string $action,
        public Ref $actor,
        public Ref $beneficiary,
        public ?string $context,
        public ?string $operationKey,
        public array $evidences,
    ) {}
}

final readonly class CoverageCandidate
{
    /**
     * @param  array<string, mixed>  $conditions
     * @param  list<AuthorityEvidence>  $evidences
     */
    public function __construct(
        public string $ruleRef,
        public string $assignmentId,
        public string $assignmentRevisionId,
        public string $planVersionId,
        public string $coverageSelector,
        public Ref $scopeRef,
        public int $priority,
        public int $pathLength,
        public int $specificity,
        public FundingMode $fundingMode,
        public ?Ref $includedFunding = null,
        public ?Ref $overageFunding = null,
        public ?Ref $payerRef = null,
        public array $conditions = [],
        public array $evidences = [],
    ) {}
}

final readonly class CoverageDecision
{
    /**
     * @param  list<AuthorityEvidence>  $verifiedEvidences
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public DecisionOutcome $outcome,
        public DecisionReason $reason,
        public ?string $planVersionId = null,
        public ?string $assignmentId = null,
        public ?string $assignmentRevisionId = null,
        public ?string $termId = null,
        public ?RuleState $ruleState = null,
        public ?string $limitMinor = null,
        public ?int $policyEpoch = null,
        public ?string $originVersionId = null,
        public ?FundingMode $fundingMode = null,
        public ?string $coverageSelector = null,
        public ?Ref $scopeRef = null,
        public ?Ref $includedFunding = null,
        public ?Ref $overageFunding = null,
        public ?Ref $payerRef = null,
        public array $verifiedEvidences = [],
        public array $metadata = [],
    ) {}
}

final readonly class CommandIdentity
{
    public function __construct(
        public Ref $space,
        public Ref $source,
        public string $kind,
        public string $operationKey,
        public string $inputDigest,
        public int $digestVersion = 1,
    ) {}
}

final readonly class CommandReceipt
{
    /** @param array<string, mixed> $resultBody */
    public function __construct(
        public string $spaceId,
        public Ref $source,
        public string $kind,
        public string $operationKey,
        public string $inputDigest,
        public CommandResultCode $resultCode,
        public bool $replayed,
        public ?string $resultRef,
        public array $resultBody,
        public DateTimeImmutable $recordedAt,
        public ?int $policyEpoch = null,
    ) {}
}
```

## Конфигурация `packages/core/config/tariffler.php` и политика ошибок

- **`packages/core/config/tariffler.php`:**
  - `connection` принимает имя центрального Laravel-соединения или `null`. Приоритет при загрузке конфигурации — `TARIFFLER_CONNECTION`, совместимое имя кандидата `TARIFFLER_DB_CONNECTION`, затем `pgsql`. Если приложение явно задало `tariffler.connection = null`, единый resolver выбирает именованное `pgsql` вне зависимости от текущего tenant. Миграции и хранилища используют один resolver. [Проверки двух соединений и nullable-конфига](examples/E1.1.json)
  - `lock_timeout_ms`: `int` — таймаут ожидания блокировок на TX (`SET LOCAL lock_timeout`, например `2000`).
  - `retry`: `['max_attempts' => int, 'backoff_ms' => int]` — число ограниченных повторов целой TX при `40P01` (deadlock) / `55P03` (lock_timeout) с тем же `CommandIdentity`.
  - `digest_version`: `int` (`1` — RFC 8785 canonical JSON + SHA-256).
  - `authority`:
    - `verifier`: `?class-string<AuthorityVerifier>` — класс реализации в хосте (`null` закрывает защищённые запросы).
    - `max_staleness_seconds`: `int` — допустимый лаг `checkedAt`/`validUntil` доказательств.
    - `require_proof_for_read`: `bool` (`true` по умолчанию для `decide`/`explain`).
- **Что возвращает result DTO (без исключения):**
  - Все доменные исходы `CoverageDecision` (`allow`, `deny/no_rule`, `deny/local_block`, `deny/authority_revoked`, `deny/rule_denied`, `unresolved/context_required`, `unresolved/authority_unavailable`, `unresolved/ambiguous_coverage`, `unresolved/missing_pool_binding`, `unresolved/history_unavailable`).
  - В транзакции команды сохраняются успех и окончательный бизнес-отказ. При другом digest по занятому ключу вернуть `idempotency_conflict`, сохранив исходную квитанцию. Исчерпание повторов блокировки даёт временный `busy`. Если TX откатилась, статус проверяется на primary и ключ допускает повтор. Преждевременная rev3 ожидает rev2 и допускает последующую обработку той же rev3.
  - Исходы квот/доставки (`ReservationReceipt`, `AllocationResult`, `ResolutionReceipt`: `stale`, `conflict`).
- **Что бросает исключение (fail-closed):**
  - Ошибка сборки контейнера с некорректной конфигурацией видна на проверке запуска. На публичном входе отсутствие необходимого подтверждения полномочия даёт `unresolved/authority_unavailable`, а отсутствие квалифицированного платного маршрута отклоняет весь резерв с положительной платной частью до dispatch. Исторический просмотр проверяет текущего зрителя.
  - Отсутствующий/конфликтующий обработчик слота в Packman (`MissingExtensionException`, цикл плагинов, дубль `(handlerId, version)`).
  - Нарушение инвариантов входных DTO до SQL: пустой `Ref`, неканоническое/отрицательное количество или переполнение `numeric(38,0)`, некорректный UTC-интервал `from >= until`, несовпадение версии схемы параметров.
  - Отсутствие соединения PostgreSQL / `btree_gist` / системный сбой БД (переход на SQLite запрещён).

---

## E1.1

Репозиторий Tariffler. Создать или довести имеющийся установочный каркас core с именованным центральным соединением, собственной миграцией trf_spaces, регистрацией ExtensionPlugin, Composer feed и пятью ci:* командами. Артефакт проверяет чистый внешний consumer. Основа для следующего пункта — установленные provider/миграция, проверенная совместимость зависимостей и изоляция tenant. Сверить содержимое итогового ZIP с прямыми зависимостями A1. [Карточка, конкретные файлы и замечания по кандидату](specs/E1/E1.1.md) · [Проверочные входы](examples/E1.1.json) · [Контракт пяти команд](ci.md)

## E1.2

- **Репозиторий и область:** `Tariffler` · `packages/core/ tests/ phpunit.xml` (зависит от `E1.1`)
- **Создать / изменить (файлы и классы):**
  - `packages/core/src/Contracts/FeatureEvaluator.php`
  - `packages/core/src/Data/Ref.php` (+ внутренние DTO `PlanTermView`, `FeatureEvaluation`, helper канонического JSON RFC 8785 / digest v1)
  - `packages/core/src/Enums/{RuleState,FundingMode,PlanVersionState,FeatureKind,OverridePolicy,OverrideAction}.php`
  - `packages/core/src/Storage/{HandlerRegistry,CatalogStore}.php`
  - `packages/core/src/Catalog/{CompileTerms,BuiltinFeatureEvaluator,PublishPlanVersion,RetirePlanVersion,AssignPlan,SetOverride}.php`
  - `packages/core/src/CorePlugin.php` (объявить слот `FeatureEvaluator` и вклад `BuiltinFeatureEvaluator`)
  - `packages/core/tests/Catalog/*` (PG-тесты публикации, снятия с продажи, наследования, сегментов, `local_block`, триггеров неизменяемости, `policy_epoch` и составных FK)
- **Таблицы и миграции:**
  - Дополнить D2 в `packages/core/database/migrations/`: `trf_spaces` (`policy_epoch`, `last_policy_recorded_at`, если в `E1.1` был только корень), `trf_commands`, `trf_authority_heads` (DDL схемы D2), `trf_plans`, `trf_features`, `trf_plan_versions`, `trf_plan_terms`, `trf_assignments`, `trf_assignment_revisions`, `trf_overrides`.
  - Ключи, ограничения, индексы D1/D2:
    - Везде `space_id UUID NOT NULL` и составные FK `(space_id, ...)` между дочерними и родительскими таблицами (`ON DELETE RESTRICT` на исторических/версионных связях).
    - `trf_commands`: `UNIQUE(space_id, source_ref, command_kind, operation_key)`, частичный `UNIQUE(space_id, policy_epoch) WHERE policy_epoch IS NOT NULL`, индекс `(space_id, recorded_at, policy_epoch)`.
    - `trf_authority_heads`: `UNIQUE(space_id, authority_ref, stream_scope_ref, head_kind, scope_key)` (`NOT NULL` поля).
    - `trf_plans`: `UNIQUE(space_id, plan_key)`, индекс `(space_id, family_key, plan_key)`.
    - `trf_features`: `UNIQUE(space_id, feature_key, definition_version)`, `UNIQUE(space_id, id, feature_key)`.
    - `trf_plan_versions`: `UNIQUE(space_id, plan_id, version)`, FK `base_version_id` на опубликованную версию, триггер разрешает после `published` только однократный переход `published -> retired` с `retired_at`.
    - `trf_plan_terms`: `UNIQUE(space_id, version_id, feature_key)`, составной FK `(space_id, feature_id, feature_key)`, FK `version_id` и `origin_version_id`, `CHECK` (`limited` -> число `>= 0`; `denied`/`enabled`/`unlimited` -> `NULL`), триггер запрещает `INSERT/UPDATE/DELETE` после публикации родительской версии (роль приложения без `TRUNCATE`), индекс `(space_id, feature_id, version_id)`.
    - `trf_assignments`: стабильный заголовок `UNIQUE(space_id, assignment_key)`.
    - `trf_assignment_revisions`: `UNIQUE(space_id, assignment_id, revision, segment)`, `CHECK` (`none` -> финансовые поля `NULL`; пара `overage_basis_ref`/`payer_ref` заполняется совместно), `EXCLUDE USING gist (space_id WITH =, subject_key WITH =, context_key WITH =, slot WITH =, valid WITH &&, known WITH &&)`.
    - `trf_overrides`: `UNIQUE(space_id, override_key, revision, segment)`, FK на `trf_assignments` (при наличии) и `trf_features`, `EXCLUDE USING gist (space_id WITH =, target_key WITH =, context_key WITH =, feature_id WITH =, slot WITH =, priority WITH =, valid WITH &&, known WITH &&)`.
- **Контракты и поведение:**
  - `CompileTerms`: проверяет отсутствие цикла наследования `base_version`, валидность пар `kind`/`rule_state` и схем через `HandlerRegistry` + `FeatureEvaluator::validate`, материализует унаследованные термы с `origin_version_id` и вычисляет `terms_digest` (RFC 8785).
  - `PublishPlanVersion` / `RetirePlanVersion` / `AssignPlan` / `SetOverride`: под эксклюзивным policy lock `trf_spaces` проверяют `expectedRevision`/`adminProof`, назначают монотонные `epoch + 1` и `greatest(clock_timestamp(), last_policy_recorded_at + interval '1 microsecond')` (D2), закрывают предыдущий диапазон `known=[from_seq, to_seq)` и вставляют полное разбиение `valid`/`known` сегментов без дыр и перекрытий. `AssignPlan` принимает только `published` (не `retired`) версию; `RetirePlanVersion` запрещает новые назначения и сохраняет действующие.
  - Приёмка `composer ci:postgres`: два конкурентных TX до policy lock сохраняют монотонный порядок `(epoch, recorded_at)`; изменение опубликованного терма режется триггером; межпространственный или несогласованный `(feature_id, feature_key)` FK отклоняется PG.
- **Не трогать (Out of scope):** `CommandJournal::run` (идемпотентность ключей и ретраи `E1.3`), `DecideAccess`, `ResolveCoverage`, `ExplainAccess`, `ApplyAuthorityChange`, `AuthorityVerifier`, `packages/sponsorship`, `packages/quotas`, `packages/testkit`.

---

## E1.3

- **Репозиторий и область:** `Tariffler` · `packages/core/ tests/` (зависит от `E1.2`)
- **Создать / изменить (файлы и классы):**
  - `packages/core/src/Contracts/{AuthorityVerifier,CoverageContributor}.php`
  - `packages/core/src/Data/{AccessQuery,AuthorityProof,AuthorityEvidence,CoverageCandidate,CoverageDecision,CommandIdentity,CommandReceipt}.php`
  - `packages/core/src/Enums/{DecisionOutcome,EvidenceOutcome,DecisionReason,AuthorityHeadKind,CommandResultCode}.php`
  - `packages/core/src/Storage/CommandJournal.php`
  - `packages/core/src/Access/{PolicyView,DecideAccess,ResolveCoverage,ExplainAccess,ApplyAuthorityChange}.php`
  - `packages/core/src/{TarifflerServiceProvider,CorePlugin}.php` (слот `CoverageContributor`, fail-closed привязка `AuthorityVerifier`, подключение `PublishPlanVersion`/`RetirePlanVersion`/`AssignPlan`/`SetOverride` к `CommandJournal::run`)
  - `packages/core/tests/Access/*`, `tests/Arch/PackageGraphTest.php` (и обновление `tests/Consumer/` для core-only проверки)
- **Таблицы и миграции:** `нет` (использует D2-таблицы из `E1.2`, включая `trf_commands` и `trf_authority_heads`).
- **Контракты и поведение:**
  - `CommandJournal::run(CommandIdentity $identity, callable $callback): CommandReceipt`: владеет одной локальной TX, выставляет `SET LOCAL lock_timeout`, занимает `(space_id, source_ref, command_kind, operation_key)` через `INSERT ... ON CONFLICT`, при совпадении `input_digest` возвращает сохранённый `CommandReceipt`, при расхождении — `CommandResultCode::IdempotencyConflict`; `lookup()` читает с `primary`. Повторные участники в одной TX переиспользуют переданное соединение.
  - `ApplyAuthorityChange`: аутентифицированный импорт обновляет `trf_authority_heads` раздельно для `head_kind='stream'` и `head_kind='subject'`; разрыв последовательности ставит `stream_gap=true` и блокирует зависимые операции до доказанного replay, сохраняя персональные отзывы `subject`.
  - `ResolveCoverage` и `DecideAccess`: до экономической TX получает `AuthorityProof`; под `FOR SHARE` на `trf_spaces` и `trf_authority_heads` в порядке `(authority_ref, stream_scope_ref, head_kind, scope_key)` проверяет все `evidences[]` (`stream_gap`, `blocked`, `observed_through < minimumSourceSeq`, несовпадение `expectedEpoch`, просроченный `validUntil`, `outcome=unavailable/deny`); проверяет `requires_context` (`unresolved/context_required`); проверяет `local_block` по `(subject, context, feature)` раньше спонсора; строит прямой кандидат (`none`/`direct`/`self_pay`), не вызывает `CoverageContributor` при `self_pay`, иначе объединяет вклады, выбирает по уровню (direct > delegated), точности контекста/функции и `priority ASC`, при равенстве разных условий даёт `unresolved/ambiguous_coverage`; оценивает терм через `BuiltinFeatureEvaluator` (`no_rule`, `denied`, `enabled`, `limited(n)`, `unlimited`). Существует форма решения в переданной TX по готовому `AuthorityProof` под policy fence (для `ReserveUsage` в `E3.2`).
  - `ExplainAccess`: воспроизводит решение на `(effectiveAt, knownAt|knownEpoch)` по монотонной шкале `policy_epoch` (без writes в SQL), фильтрует вывод по правам текущего `viewer`.
  - Приёмка `composer ci:test && composer ci:postgres`: S1 (назначение на v1, чтение до/после публикации v2 сохраняет v1, ноль записей при чтении, в контейнере не резолвятся `quotas`/`sponsorship`/`Billium`/`Filament`), конфликт ключа, ничья приоритетов, `local_block`, `context_required`, `authority_revoked`/`unavailable`.
- **Не трогать (Out of scope):** Делегированные рёбра `packages/sponsorship`, квоты/пулы/гранты `packages/quotas`, реальные адаптеры Edufy, `packages/testkit`.

---

## E2.1

- **Репозиторий и область:** `Tariffler` · `packages/sponsorship/ tests/ composer.json composer.lock phpunit.xml phpstan.neon scripts/ resources/distribution/` (зависит от `E1.3`)
- **Создать / изменить (файлы и классы):**
  - `packages/sponsorship/composer.json` (`axiomasoft/tariffler-sponsorship`, PSR-4 `Tariffler\Sponsorship\`, зависит только от `axiomasoft/tariffler`, Illuminate `^13.0`, `packman-plugins:^0.1.2`)
  - `packages/sponsorship/src/{SponsorshipServiceProvider,SponsorshipPlugin}.php`
  - `packages/sponsorship/src/Coverage/{SetCoverage,DelegatedCoverage,CoverageStore}.php`
  - `packages/sponsorship/tests/Coverage/*` и `tests/Consumer/` (профиль `core + sponsorship` без `quotas`)
- **Таблицы и миграции:**
  - `packages/sponsorship/database/migrations/*_create_trf_coverages_table.php` (D3): `trf_coverages` (`id, space_id, coverage_key, revision, segment, sponsor_assignment_id, from_ref, beneficiary_ref, service_context, feature_selector, mode, priority, delegable, included_basis_ref?, overage_basis_ref?, payer_ref?, relationship_evidence, valid, known, recorded_at`).
  - Ограничения/индексы: составной FK `(space_id, sponsor_assignment_id)` на `trf_assignments` в `core`, `UNIQUE(space_id, coverage_key, revision, segment)`, `EXCLUDE USING gist (space_id WITH =, coverage_key WITH =, valid WITH &&, known WITH &&)`, индексы `(space_id, beneficiary_ref, service_context, feature_selector)` и `(space_id, from_ref, valid)`.
- **Контракты и поведение:**
  - `SponsorshipPlugin` объявляет зависимость от `core`-плагина и вносит `DelegatedCoverage` в слот `Tariffler\Core\Contracts\CoverageContributor`.
  - `SetCoverage::setCoverage(key, expectedRevision, edge, valid, evidence)`: проверяет полномочие распоряжения покрытием и `delegable`, под `policy fence` через `CoverageStore` и `CommandJournal` проверяет отсутствие циклов в графе и пересечений сегментов, записывает редакцию `(valid, known)` и возвращает ID редакции либо причину отказа.
  - `DelegatedCoverage::candidates(query, proof, policyView)`: читает активные рёбра и активный на `(effectiveAt, known)` сегмент `sponsor_assignment_id`, проверяет цепочку доказательств и `delegable` на каждом промежуточном шаге, возвращает `CoverageCandidate` с раздельными `includedFunding` (`included_basis_ref`) и `overageFunding` + `payerRef`, корректным `priority` и `pathLength`. Цикл или обрыв дают явный `unresolved` с причиной, несовместимые равные договоры — `ambiguous_coverage`, одинаковые пути одного основания сворачиваются с перечнем доказательств. ID пулов и месячные счётчики в этот пакет не входят.
  - Приёмка `composer ci:test && composer ci:postgres && composer ci:consumer`: чистый consumer `core + sponsorship` (без `quotas`) успешно решает boolean-доступ по спонсорству, отвергает циклы и ничьи.
- **Не трогать (Out of scope):** Любой код и зависимости на `packages/quotas` (`trf_pools`, `trf_pool_bindings`, `trf_consents`), адаптеры Edufy (`E2.2`), S2/S4/S5 сквозной интеграционный прогон с квитанцией Edufy (`E2.3`).

---

## E2.2

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/ modules/identity/ modules/school/ modules/government/` (зависит от `E1.3`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Infrastructure/Tariffler/EdufyAuthorityVerifier.php` (реализует `Tariffler\Core\Contracts\AuthorityVerifier`)
  - `modules/commerce/Billing/src/Infrastructure/Tariffler/EdufyCoverageEvidence.php`
  - `modules/commerce/Billing/src/BillingServiceProvider.php` (привязка `AuthorityVerifier`, обработка `gov.school.jurisdiction_changed` v1 -> `ApplyAuthorityChange`, маршрутизация Tenant)
  - Порты/адаптеры и слушатели в `modules/identity/` (`ParentRelationshipReader` + датированное/версионное доказательство), `modules/school/` (`SchoolOrg`/`Contingent` — `SchoolMembershipReader`, `SchoolPermissionReader`), `modules/government/` (`MinistryJurisdiction`, история/checkpoint юрисдикций)
  - Тесты в `modules/commerce/Billing/tests/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Таблицы/миграции хоста для датированных доказательств родства/членства/отзыва и контрольных позиций потоков (D7: хранение снимка связи в момент допуска, `epoch`, `observed_through`, разрыв потока и точечный отзыв; центральная БД PostgreSQL с `trf_authority_heads`).
- **Контракты и поведение:**
  - `EdufyAuthorityVerifier` проверяет `actor`/`beneficiary`/`service` (в т.ч. отдельные действия чтения истории и допуска расхода), при немедленном отзыве сначала фиксирует запрет в центральной `trf_authority_heads`, затем подтверждает отзыв вызывающему (A2).
  - `EdufyCoverageEvidence` собирает независимые `AuthorityEvidence`: для `Identity` `subjectScopeRef` кодирует конкретную пару `(actor, beneficiary)` и действие (отзыв одного взрослого сохраняет право второго в S2), для `Government` — школу/юрисдикцию (разрыв потока конкретной партиции `stream_scope_ref` не блокирует школы в независимой партиции в S3), для `Commerce` — договор/согласие.
  - Видимость A2 для текущего `viewer`: семья не видит школьные/соседние бюджеты и чужих детей; школа не видит домашний расход и соседние школы; министерство видит агрегаты финансируемых школ без имён детей и тел запросов.
  - Приёмка `make test-module MODULE=Billing`: разные адреса отзыва взрослого и разрыва партиции S2/S3, фильтрация чтений, изоляция Tenant.
- **Не трогать (Out of scope):** Изменения пакетов Tariffler (`packages/*`), `AiCore` (`E4.1`), `AcceptedWork` (`E4.3`), `Billium` адаптеры (`E5.*`), волны переключения (`E6.*`).

---

## E2.3

- **Репозиторий и область:** `Tariffler` · `packages/core/ packages/sponsorship/ tests/` (зависит от `E2.1`, `E2.2`)
- **Создать / изменить (файлы и классы):**
  - Сквозные интеграционные тесты в `packages/core/tests/Access/` и `packages/sponsorship/tests/Coverage/` (по публичным SPI и квитанции интеграции `E2.2`), а также обновление `tests/Consumer/` для `core + sponsorship` на PG16.
- **Таблицы и миграции:** `нет` (проверяет D2 + D3 `trf_coverages` на реальном PostgreSQL 16 с `btree_gist`).
- **Контракты и поведение:**
  - Прогон и подтверждение **S2** (два ребёнка на одном домашнем пуле, отзыв одного взрослого -> `deny/authority_revoked` включая `explain` истории, второй взрослый продолжает работу), **S4** (прямой `self_pay` останавливает делегацию; смешанный договор возвращает раздельные `includedFunding` и `overageFunding` + `payerRef`; `local_block` без собственного назначения действует до и после смены спонсора; ничья приоритетов при равном ранге -> `unresolved/ambiguous_coverage`; ретроактивная поправка сегмента назначения сохраняет FK из `trf_coverages`), **S5** (`requires_context` без контекста -> `unresolved/context_required` независимо от 0/1/2 найденных назначений).
  - Приёмка `composer ci:postgres && composer ci:consumer`: чистые PG-миграции и установка `core + sponsorship` из dist без `quotas`.
- **Не трогать (Out of scope):** Любые классы и миграции `packages/quotas`, `packages/testkit` (добавляется в `E3.5`), код в репозиториях Edufy/Billium.

---

## E3.1

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ tests/ composer.json composer.lock phpunit.xml phpstan.neon scripts/ resources/distribution/` (зависит от `E1.3`)
- **Создать / изменить (файлы и классы):**
  - `packages/quotas/composer.json` (`axiomasoft/tariffler-quotas`, PSR-4 `Tariffler\Quotas\`, зависит от `axiomasoft/tariffler`, `ext-bcmath`, Illuminate `^13.0`, `packman-plugins:^0.1.2`; без зависимости на `sponsorship`)
  - `packages/quotas/src/{QuotasServiceProvider,QuotasPlugin}.php`
  - `packages/quotas/src/Contracts/MeterDefinition.php`
  - `packages/quotas/src/Enums/{MeterAggregation,PoolMode}.php`
  - `packages/quotas/src/Funding/{ConfigureFunding,GrantSchedule,GrantLedger}.php`
  - `packages/quotas/src/Storage/QuotaStore.php`
  - `packages/quotas/tests/` (unit + PG тесты расписаний, подлимитов, траншей, `voidGrant`, замещающей партии и сроков ноябрь/декабрь)
- **Таблицы и миграции:**
  - `packages/quotas/database/migrations/*` (D3 quotas + D4 фонды/балансы/гранты/окна + append-only `trf_movements` для движений грантов):
    - `trf_meters` (`UNIQUE(space_id, meter_key, version)`).
    - `trf_pools` (`UNIQUE(space_id, pool_key)`, FK на `trf_meters`).
    - `trf_pool_bindings` (`UNIQUE(space_id, binding_key, revision, segment)`, FK `(space_id, assignment_id)` -> `trf_assignments`, составной FK `(space_id, pool_id, meter_id)` -> `trf_pools`, `EXCLUDE USING gist (space_id WITH =, assignment_id WITH =, included_basis_ref WITH =, coverage_selector WITH =, scope_ref WITH =, meter_id WITH =, valid WITH &&, known WITH &&)` — `NOT NULL` селекторы).
    - `trf_consents` (`UNIQUE(space_id, consent_key, revision, segment)`, `EXCLUDE USING gist (space_id WITH =, consent_key WITH =, valid WITH &&, known WITH &&)`).
    - `trf_pool_balances` (`PK(space_id, pool_id)`, создаётся атомарно с пулом, `numeric(38,0)`).
    - `trf_grants` (`UNIQUE(space_id, occurrence_key)`, `UNIQUE(space_id, pool_id, id)`, CHECK совместной заполненности/NULL `(replaced_grant_id, amendment_ref)`, составной FK `(space_id, pool_id, replaced_grant_id)` -> `(space_id, pool_id, id)`, `UNIQUE(space_id, replaced_grant_id, amendment_ref) WHERE replaced_grant_id IS NOT NULL`, CHECK `expires_at IS NULL OR starts_at < expires_at`, CHECK `granted >= held + used + expired`, индекс очереди `(space_id, pool_id, priority, expires_at, created_at, id)`).
    - `trf_binding_windows` (`UNIQUE(space_id, pool_id, sublimit_key, period_key)`, `EXCLUDE USING gist` по `(space_id, pool_id, sublimit_key)` и пересечению периода, CHECK `held + used <= limit_minor`).
    - `trf_consent_windows` (`UNIQUE(space_id, bucket_key, payer_ref, meter_id, period_key)`, CHECK `held + used <= cap_minor`).
    - `trf_movements` (`UNIQUE(space_id, effect_key)`, CHECK обязательности хотя бы одного ресурса, append-only триггер запрета `UPDATE/DELETE`, отложенный constraint trigger баланса пары `transfer_out`/`transfer_in`, индексы `(space_id, pool_id, grant_id, posted_at)` и `(space_id, consent_window_id, posted_at)`).
- **Контракты и поведение:**
  - `QuotasPlugin` объявляет слот `MeterDefinition` (`id`, `version`, `describe`, `validate`, `estimate`, `measure`).
  - `ConfigureFunding`: регистрирует метрики/пулы (+ строку `trf_pool_balances`), выполняет `bindPool` (точный `scope_ref` выше разрешённого общего, `coverage_selector` = ключ покрытия или `'direct'`) и `setConsent` (единица, `bucket_key`, подписант; снижение cap ниже `held+used` закрывает новые допуски без поломки старых обязательств).
  - `GrantSchedule::occurrences`: чистое разбиение срока по IANA timezone/DST/якорю без `agreement_revision` в `occurrence_key`.
  - `GrantLedger`: `issueGrant`, `voidGrant` (запрет новых удержаний с `effectiveAt`, списание только свободной доли движением `grant_void`), `expireGrant` (списание свободной доли), `transferGrant` (атомарные `transfer_out`/`transfer_in` с сохранением сроков исходных партий, без изменения `granted` при просмотре свободного остатка донора).
  - Доступный остаток на момент `t` считается **только** по активным на `t` не отозванным грантам, даже при пропущенном фоновом `expireGrant` (вектор ноябрь/декабрь: 100 грант до 1 дек + 40 бессрочно + 60 с 1 дек, подлимит 120 -> 15 ноя: `eligible=140`, доступно `120`; 2 дек: `eligible=100`, доступно `100`).
  - Приёмка `composer ci:postgres && composer ci:consumer`: S3-подлимит и транш, S9-расписание, замена гранта и запрет дубля `(replaced_grant_id, amendment_ref)`, запрет межпространственного FK.
- **Не трогать (Out of scope):** `ReserveUsage`, `DispatchReservation`, `SweepReservations`, `SettleUsage`, `CorrectUsage`, `ResolveAllocation`, `BillableFeed`, `SeatOccupancy`, `StorageGauge`.

---

## E3.2

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ tests/` (зависит от `E3.1`)
- **Создать / изменить (файлы и классы):**
  - `packages/quotas/src/Contracts/BillingRouteSupport.php`
  - `packages/quotas/src/Data/{UsageFact,Allocation,ReservationReceipt}.php`
  - `packages/quotas/src/Enums/ReservationState.php`
  - `packages/quotas/src/Usage/{ReserveUsage,DispatchReservation,ReadUsage}.php` (`ReadUsage::remaining` и `ReadUsage::status`)
  - `packages/quotas/src/Console/SweepReservations.php`
  - `packages/quotas/src/Storage/UsageStore.php` (снимки, резервы, переходы состояний)
  - `packages/quotas/tests/Concurrency/*` (2 живых PG-соединения на остаток и общий cap, падение отправителя, истечение без отмены)
- **Таблицы и миграции:**
  - `packages/quotas/database/migrations/*`:
    - D4: `trf_decision_snapshots` (индекс по исходному основанию/периоду), `trf_reservations` (`UNIQUE(space_id, source_ref, operation_key)`, CHECK `state IN (held, dispatching, pending_reconciliation, settled, released, expired)`, частичный индекс `(lease_until, id)` для `held`/`dispatching`, индекс `(space_id, source_ref, state, id)` для `pending_reconciliation`), `trf_reservation_parts` (`UNIQUE(space_id, reservation_id, ordinal)`, составные FK `(space_id, pool_id, grant_id)` -> `trf_grants`, `(space_id, binding_window_id)` -> `trf_binding_windows`, `(space_id, consent_window_id)` -> `trf_consent_windows`).
    - D5 (необходимая часть для D6-блокировки и учёта открытых резервов окна): `trf_stream_windows` (`UNIQUE(space_id, export_partition, period_ref)`), `trf_window_work` (`UNIQUE(space_id, stream_window_id, reservation_id)`, обратный индекс).
- **Контракты и поведение:**
  - `BillingRouteSupport::qualify(basis, meter, unit, priceRef)`: при отсутствии привязки или несовместимой единице/версии платный резерв (`billable_max > 0`) закрывается до dispatch (в тестах E3 маршрут задаётся фикстурой).
  - `ReserveUsage::reserve(identity, query, meter, maximum)`: проверяет `AuthorityProof` до TX; под `CommandJournal` и строгим порядком блокировок D6 (`trf_spaces` FOR SHARE -> `trf_authority_heads` FOR SHARE -> `trf_stream_windows` FOR SHARE -> `trf_pool_balances` -> `trf_binding_windows` -> `trf_grants` -> `trf_consent_windows`, все `id ASC FOR NO KEY UPDATE`) вызывает `DecideAccess` внутри TX, ищет `trf_pool_bindings` (`unresolved/missing_pool_binding` при отсутствии), резервирует включённые гранты по `priority ASC, expires_at ASC NULLS LAST, created_at, id` в пределах подлимита, остаток — только если `consent` и `BillingRouteSupport` допускают весь остаток (при запрете постоплаты или превышении cap отклоняет запрос целиком — S6!), сохраняет snapshot, reservation/parts, `window_work` и движения удержаний, возвращает `ReservationReceipt`.
  - `DispatchReservation`: CAS по `(state, fence, state_version)` — `authorizeDispatch` (проверяет свежее `AuthorityProof` под D6, переводит `held -> dispatching`), `renew` (только живой `held`), `release` (возвращает удержания; если грант истёк/отозван, разница уходит в `expired`), `escalateExpiredDispatch` (`dispatching -> pending_reconciliation` с сохранением `attempt` и удержаний; просроченный `held -> expired`).
  - `SweepReservations`: сканирует индекс `lease` без удержания блокировок, вызывает команду по детерминированному ключу `(reservation_id, fence, transition)` и перепроверяет срок под D6.
  - Приёмка `composer ci:postgres`: два параллельных PG-соединения проверяют S6 (`800` + `500` на пуле `1000`, `cap=300` и `cap=0`) и единый `trf_consent_windows` lock; падение процесса после `authorizeDispatch` сохраняет удержания в `pending_reconciliation`.
- **Не трогать (Out of scope):** `SettleUsage`, `CorrectUsage`, `AllocateUsage`, `ResolveAllocation`, `VerifyProjections`, `trf_outbox`, `BillableFeed`, `SealWindow`, `SeatOccupancy`, `StorageGauge`.

---

## E3.3

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ tests/` (зависит от `E3.2`)
- **Создать / изменить (файлы и классы):**
  - `packages/quotas/src/Enums/{AllocationKind,ResolutionDisposition}.php`
  - `packages/quotas/src/Usage/{AllocateUsage,SettleUsage,CorrectUsage,ResolveAllocation}.php`
  - `packages/quotas/src/Usage/ReadUsage.php` (дополнить методом `explain(fact, revision, viewer)`)
  - `packages/quotas/src/Storage/{UsageStore,VerifyProjections}.php`
  - `packages/quotas/tests/Revisions/*` (тесты S6/S7: `200/300`, `200/250`, `150/0/0`, `200/300/40`, `100/0/50`, `platform_absorbed`, исходный payer и replay 4 проекций)
- **Таблицы и миграции:**
  - `packages/quotas/database/migrations/*` (D5):
    - `trf_usage_revisions` (`UNIQUE(space_id, source_ref, fact_id, revision)`, self-FK `(space_id, predecessor_id)` -> `(space_id, id)`, `UNIQUE(space_id, predecessor_id) WHERE predecessor_id IS NOT NULL`, неизменяемая).
    - `trf_usage_allocations` (`UNIQUE(space_id, usage_revision_id, slice_key, kind)`, отложенный `CONSTRAINT TRIGGER` в commit проверяет `quantity >= 0` и точное равенство `included + billable + unresolved = fact.quantity`, индекс `(space_id, basis_ref, payer_ref, usage_revision_id)`).
    - `trf_resolutions` (`UNIQUE(space_id, resolution_ref)`, `UNIQUE(space_id, allocation_id)`, составные FK на `trf_usage_allocations` и `trf_usage_revisions`).
- **Контракты и поведение:**
  - `AllocateUsage` (чистый расчёт A3):
    `i = min(x, Imax, i_prev + free_i)`, `b = min(max(0, x - Imax), Bmax, b_prev + free_b)`, `u = x - i - b`.
    Сохраняет порог `Imax` исходного снимка при утрате освобождённого покрытия (`100 -> 150` при `Imax=200, Bmax=300` и занятых другой школой `100` даёт `100/0/50`). Уменьшение ниже старой суммы возвращает включённое в исходный грант, а после его срока/отзыва — в `expired`.
  - `SettleUsage`: `settle(reservation, fact)` (из `dispatching` / `pending_reconciliation` того же `attempt`) и `record(preapprovedBasis, fact)` (postpaid без резерва только при явном разрешении договора; при требовании жёсткого лимита — отказ). Записывает rev 1 факта, аллокацию, разностные движения в `trf_movements` и синхронно обновляет все 4 проекции под замками D6 (с точкой расширения в той же TX для записи входа/выхода `StreamStore` из `E3.4`).
  - `CorrectUsage`: под lock цепочки факта (`pg_advisory_xact_lock` или head) и исходного окна сверяет `n -> n+1`, `predecessorDigest` и исходный `snapshot_id` (исходный `payer`, договор, период), пишет новую полную ревизию и дельта-движения.
  - `ResolveAllocation::resolveAllocation(key, allocationId, expectedDigest, disposition, evidence)`: проверяет полномочие контролёра, актуальную ревизию, весь объём `unresolved`-части; под замком окна/факта сохраняет одно `platform_absorbed`-решение, не меняя исходную платную строку; повтор возвращает ту же квитанцию либо `stale`/`conflict`.
  - `VerifyProjections`: под `REPEATABLE READ` воспроизводит все 4 проекции (`pool_balances`, `grants`, `binding_windows`, `consent_windows`) из `trf_movements` (включая начальный `grant_issue`) и выдаёт расхождения.
  - Приёмка `composer ci:test && composer ci:postgres`.
- **Не трогать (Out of scope):** `trf_outbox`, `trf_source_inputs`, `trf_source_attestations`, `trf_window_manifests`, `BillableFeed`, `SealWindow` (`E3.4`), `SeatOccupancy`/`StorageGauge` (`E4.2`), Edufy/Billium (`E5`).

---

## E3.4

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ tests/` (зависит от `E3.3`)
- **Создать / изменить (файлы и классы):**
  - `packages/quotas/src/Contracts/{BillableFeed,DeliveryEvidence}.php`
  - `packages/quotas/src/Data/{BillableLine,WindowManifest}.php`
  - `packages/quotas/src/Delivery/{RecordSourceInput,SealWindow,DatabaseBillableFeed}.php`
  - `packages/quotas/src/Storage/StreamStore.php`
  - Интеграция `StreamStore` внутрь TX `SettleUsage` и `CorrectUsage`
  - `packages/quotas/tests/Delivery/*` (S12: потеря ответа после commit, конфликт ключа, пробел входов, нулевое закрытие, переоткрытие старого окна)
- **Таблицы и миграции:**
  - `packages/quotas/database/migrations/*` (D5):
    - `trf_source_inputs` (`UNIQUE(space_id, input_partition, source_seq)`, FK `(space_id, window_id)` и `(space_id, fact_revision_id?)`; колонка `gauge_sample_id?` добавляется как nullable UUID без FK до `E4.2`).
    - `trf_source_attestations` (`UNIQUE(space_id, window_id, input_partition, generation)`).
    - `trf_outbox` (`UNIQUE(space_id, window_id, out_seq)`, `UNIQUE(space_id, source_ref, fact_id, export_revision)`).
    - `trf_outbox_sequences` (`PK(space_id, window_id)` — выделение `out_seq` последним в TX без дыр при rollback).
    - `trf_window_manifests` (`UNIQUE(space_id, window_id, generation)` с `prior_digest`, `zero_billable`, `bills_count`, `out_through`, `effective_revisions_digest`, `digest`).
- **Контракты и поведение:**
  - Детерминированный `factId` вычисляется из канонических полей `(space, source, операция/работа, метрика, категория, commercial_basis)` **без** номера ревизии. Первая положительная платная строка создаёт `export_revision = 1`; полностью покрытая операция пишет только `trf_source_inputs` и аллокацию без строки outbox; уменьшение ранее отправленной строки до нуля создаёт `export_revision = n + 1` с `quantity = "0"`.
  - `RecordSourceInput`: фиксирует входы поставщика и закрывающие аттестации диапазона `[first_seq, last_seq]`, `count`, `digest`, `watermark`, `repair_ref?`, включая явное `count = 0` для пустого окна.
  - `SealWindow`: под `FOR NO KEY UPDATE` окна проверяет все `required_inputs`, терминальность всех записей `trf_window_work`, отсутствие неразрешённых `unresolved` в `trf_resolutions`, непрерывность и дайджесты выходов `1..out_through` через `DeliveryEvidence::acknowledged(window, through)` (либо пустой выход для `zero_billable=true`), атомарно выпускает неизменяемый `trf_window_manifests` нового поколения `g+1` со ссылкой `prior_digest` (поддерживает переоткрытие и новое поколение после поздней коррекции).
  - `DatabaseBillableFeed` (`BillableFeed`): `listWindows(space, afterId?, limit)` (обходит с начала включая пустые и переоткрытые окна), `readAfter(window, position, limit)`, `readLine(id)`, `manifest(window, generation)`.
  - Приёмка `composer ci:postgres`: S12 (потеря ответа -> `CommandJournal` возвращает ту же квитанцию, иное содержимое -> `idempotency_conflict`; разрыв входа при непрерывном `out_seq` блокирует seal до `repair`; пустое окно выпускает манифест `N=0`; поздняя правка старого окна выпускает `rev2` и `g+1`).
- **Не трогать (Out of scope):** `packages/testkit` (`E3.5`), `SeatOccupancy`/`StorageGauge` (`E4.2`), хост-релей `BillableRelay`/`DeliveryStore`/`WindowPublisher` (`E5.1`/`E5.2`).

---

## E3.5

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ packages/testkit/ tests/ composer.json composer.lock phpunit.xml scripts/ resources/distribution/` (зависит от `E2.3`, `E3.4`)
- **Создать / изменить (файлы и классы):**
  - `packages/testkit/composer.json` (`axiomasoft/tariffler-testkit`, PSR-4 `Tariffler\Testkit\`, зависит **только** от `axiomasoft/tariffler` + тестовые утилиты; безусловные импорты `Quotas`/`Sponsorship` в `testkit` запрещены!)
  - `packages/testkit/src/{FrozenClock,Barrier,FakeAuthority,ScenarioFixtures}.php`
  - `packages/testkit/tests/Contracts/*`
  - `tests/Consumer/*` (профили `core + quotas` без `sponsorship` и `core + sponsorship + quotas`)
  - Интеграционные PG-тесты в `packages/quotas/tests/` и `tests/` для **S3/S4/S6/S7/S9/S12**
- **Таблицы и миграции:** `нет`
- **Контракты и поведение:**
  - `FrozenClock`: детерминированное управление UTC-временем, истечением грантов и `lease_until`.
  - `Barrier`: синхронизация двух независимых процессов/PG-соединений перед конкурентной попыткой резерва/занятия ресурса.
  - `FakeAuthority`: отзыв полномочия конкретного `(actor, beneficiary)` между `decide` и `authorizeDispatch`.
  - `ScenarioFixtures`: базовые массивы/DTO ядра, ожидаемые факты и ссылки оснований (фикстуры расширений подключает сам профильный consumer).
  - Приёмка `composer ci:postgres && composer ci:consumer`:
    - Независимый consumer `core + quotas` (без `sponsorship`) проходит `self_pay`, приоритеты прямых назначений, `ambiguous_coverage`, S6/S7/S9/S12.
    - Профиль `core + sponsorship + quotas` проходит S3 (общий пул двух школ с разными `sublimit_key` и траншевый пул `transferGrant`), S4 (ministry included + school overage cap), S6/S7 (`200/300/0`, `200/250/0`, `150/0/0`, `200/300/40 + platform_absorbed`, `100/0/50`), S9 (12 месячных occurrence + смена на границе), S12 (repair + re-seal).
    - `VerifyProjections` подтверждает равенство всех 4 проекций журналу `trf_movements`; попытка межпространственного FK отвергается PostgreSQL.
- **Не трогать (Out of scope):** `AiCore` (`E4.1`), `SeatOccupancy`/`StorageGauge` (`E4.2`), `AcceptedWork` (`E4.3`), `Billium` (`E5.*`).

---

## E4.1

- **Репозиторий и область:** `Edufy` · `modules/ai/AiCore/ modules/commerce/Billing/` (зависит от `E3.2`)
- **Создать / изменить (файлы и классы):**
  - `modules/ai/AiCore/src/Infrastructure/Metering/ProviderUsageNormalizer.php`
  - `modules/ai/AiCore/src/Infrastructure/Metering/InvocationSettlement.php`
  - Доработки коллектора/источника в `modules/ai/AiCore/` и моста к `SettleUsage`/`DispatchReservation`/`RecordSourceInput` в `modules/commerce/Billing/`
  - Тесты в `modules/ai/AiCore/tests/` (`make test-module MODULE=AiCore`)
- **Таблицы и миграции:** Таблицы/поля коллектора в `AiCore`/`Billing` (D7): сырая квитанция ограниченного доступа, `work_id`, `invocation_id`, `attempt`, `provider_request_id`, `dispatch_fence`, нормализованные счётчики, COGS, `finality`/`certainty`, `raw_digest`, `source_seq` партиции входов.
- **Контракты и поведение:**
  - `ProviderUsageNormalizer`: выбирает версионированный профиль `(provider, API, model)` (OpenAI / Anthropic / Gemini по A4), из `DeploymentInvocationUsageReceipt` строит непересекающиеся категории (в S8: `600` входных при `100` cached и `200` выходных -> `500` обычных + `100` cached + `200` выходных = `800`), выделяет cache write/read и reasoning только при известной политике включения, неполную разбивку сохраняет как неизвестную, различает финальную квитанцию и промежуточную оценку.
  - `InvocationSettlement`: до вызова провайдера связывает `(work, attempt)` с `dispatch_fence` (`authorizeDispatch`) в долговечном журнале источника и ограничивает выход (`max_output_tokens` / эквивалент) по оставшимся удержанным единицам; для модели без гарантируемого предела жёсткая квота отклоняется **до** сетевого вызова (A4).
  - После вызова: повтор той же квитанции дедуплицируется по `(invocation, attempt, digest)` (ноль лишних списаний), реально выполненный второй вызов получает собственный `attempt` и учитывается в COGS (клиентский счёт — только при договорном условии и новом допуске), незавершённый/прерванный стрим без финала оставляет резерв удержанным до сверки, подтверждённый не-отправленный вызов передаёт доказательство `no-effect` для `release`, источник подписывает закрывающие аттестации диапазонов (включая пустой).
  - Приёмка `make test-module MODULE=AiCore`.
- **Не трогать (Out of scope):** Пакеты Tariffler (`packages/*`), `SeatOccupancy`/`StorageGauge` (`E4.2`), `AcceptedWork` (`E4.3`), `Billium` (`E5.*`).

---

## E4.2

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ tests/` (зависит от `E3.4`)
- **Создать / изменить (файлы и классы):**
  - `packages/quotas/src/Enums/GaugeSampleState.php`
  - `packages/quotas/src/Meters/{SeatOccupancy,StorageGauge}.php`
  - Доработки `packages/quotas/src/Delivery/SealWindow.php` и `packages/quotas/src/Storage/StreamStore.php` (порядок блокировок D6 `series -> stream_windows`, флаг `dirty` и `series_revision_digest`)
  - `packages/quotas/tests/Meters/*` (S11: два PG-процесса на 50-е место, release + повторное занятие, интеграл байтов с ревизиями/ретракцией и переносом начального уровня)
- **Таблицы и миграции:**
  - `packages/quotas/database/migrations/*`:
    - D4: `trf_seat_allocations` (`UNIQUE(space_id, pool_id, member_ref) WHERE released_at IS NULL`, `acquire_key`, `release_key?`).
    - D4: `trf_gauge_samples` (`UNIQUE(space_id, series_ref, sample_key, revision)`, self-FK `predecessor_id` + `UNIQUE(space_id, predecessor_id) WHERE predecessor_id IS NOT NULL`, CHECK active `byte_level >= 0` vs retracted `byte_level IS NULL`, индекс `(space_id, series_ref, event_at, source_seq)`).
    - Отложенные (`DEFERRABLE INITIALLY DEFERRED`) FK в одной TX между `trf_gauge_samples(space_id, input_partition, source_seq) -> trf_source_inputs` и `trf_source_inputs(space_id, gauge_sample_id) -> trf_gauge_samples(space_id, id)`.
    - D5: `trf_window_series` (`UNIQUE(space_id, window_id, series_ref)`, индекс `(space_id, series_ref, window_id)`).
- **Контракты и поведение:**
  - `SeatOccupancy`: под блокировкой `trf_pool_balances` (`PoolMode::Seats`, `0 <= used <= granted`) атомарно создаёт/закрывает активное владение и записывает `trf_movements` (`pool_id` без `grant_id`); место переживает границу календарного периода при действующем договоре; повтор `releaseSeat` возвращает прежний исход.
  - `StorageGauge`: `recordGauge` под транзакционным advisory lock `(space_id, series_ref)` -> `stream_windows` проверяет `predecessor` и `source_seq`, исправление метки времени оформляется атомарно через `retracted` старого `sample_key` + новый `sample_key` с общим `correction_ref`, помечает затронутые до следующего эффективного уровня окна `dirty` + `series_revision_digest`. `aggregate`/пересчёт под теми же `series -> stream_windows` замками переносит начальный уровень (только по `active`-образцам), интегрирует точным расширенным расчётом в `byte * seconds / window_seconds` (`time_weighted_avg` в byte, `peak`, `latest`; для 3 равных отрезков `10/30/5 GiB` -> среднее `15 GiB`, пик `30`, конец `5`), при полном входе вызывает `record`/`correct` по исходному основанию/`factId`, пишет ревизию/аллокацию/outbox и снимает `dirty`. `SealWindow` ждёт снятия `dirty` и полноты входов.
  - Приёмка `composer ci:postgres`: гонка 49/50 мест двумя PG-процессами через `Barrier`, `releaseSeat` + новое занятие, поздняя/исправленная выборка gauge, перенос начального уровня, гонка с `SealWindow`.
- **Не трогать (Out of scope):** `AiCore` (`E4.1`), `AcceptedWork` (`E4.3`), интеграционная сборка `E4.4`, `Billium` (`E5.*`).

---

## E4.3

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E3.3`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Application/Tariffler/FundedGrantSchedule.php`
  - `modules/commerce/Billing/src/Application/Tariffler/AcceptedWork.php`
  - Слушатели/команды расписания финансирования и актов заказов в `modules/commerce/Billing/` + тесты (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Таблицы хоста Commerce (D7): расписание финансирования (`schedule_ref`, `funding_occurrence`, `calendar_version`, `beneficiary`, `pool_ref`, `start/end`, `agreement_revision`, `status`, `cancel_effective_at?`), таблица месячных задач (`UNIQUE(schedule_ref, beneficiary, pool_ref, local_period_key)` **без** `agreement_revision`, хранит `start/end` UTC, `due_at`, `evidence`, `state`, квитанции `issue`/`void`), durable outbox оснований `AcceptedWork`.
- **Контракты и поведение:**
  - `FundedGrantSchedule` (S9): по подтверждению финансирования сохраняет 12 месячных работ через `GrantSchedule::occurrences`, в срок выбирает редакцию соглашения на начало интервала и вызывает `GrantLedger::issueGrant` (повтор подтверждения финансирования или смена условий на границе не дублируют occurrence); при отмене сохраняет `cancel_effective_at`, останавливает будущие работы, вызывает `voidGrant` только на свободную долю выданных партий и повторяет недоставленные команды, поздний `release` погашается единожды.
  - `AcceptedWork` (S10): по авторизованному заказу и акту приёмки идемпотентно через outbox заказа создаёт независимые основания: (1) одобренная консультация `45 * 60 = 2700` `second` по `tutor.seconds@v1` (`additive_sum`, `normalized_net_billable`, postpaid без списания из школьного пула); (2) отчёт за фиксированную цену — отдельный `fixed`-компонент и один occurrence (без дополнительного `1 event`). Независимо от наличия `quotas` для `fixed`; при отсутствующем акте выпуск соответствующего основания ждёт.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Пакеты Tariffler (`packages/*`), `AiCore` (`E4.1`), адаптеры доставки Billium (`E5.1`/`E5.2`).

---

## E4.4

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ packages/testkit/ tests/` (зависит от `E3.5`, `E4.1`, `E4.2`, `E4.3`)
- **Создать / изменить (файлы и классы):**
  - Интеграционные тесты коллектора/мест/gauge и контрактные фикстуры S8–S12 в `packages/quotas/tests/` и `tests/` (при необходимости дополнительные общие test-хелперы в `packages/testkit/src/` без импортов `quotas`/`sponsorship`)
  - Протокол и сверка evidence от хостовых пунктов `E4.1` (`AiCore`) и `E4.3` (`AcceptedWork` / `FundedGrantSchedule`)
- **Таблицы и миграции:** `нет`
- **Контракты и поведение:**
  - Сквозная проверка публичного входа коллектора (`RecordSourceInput`, дедупликация, пустые и покрытые потоки, repair дыр до `SealWindow`), мест (`SeatOccupancy`), байтов (`StorageGauge`, интеграл и позднее исправление) и расписания/актов (S8–S12 до границы отправки в Billium).
  - Приёмка `composer ci:postgres && composer ci:consumer`.
- **Не трогать (Out of scope):** Код репозиториев `Edufy` и `Billium`, релей/адаптер Billium (`E5.*`).

---

## E5.1

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E3.4`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Infrastructure/Billium/DeliveryStore.php` (также реализует `Tariffler\Quotas\Contracts\DeliveryEvidence`)
  - `modules/commerce/Billing/src/Infrastructure/Billium/BillableRelay.php`
  - `modules/commerce/Billing/src/Infrastructure/Billium/OriginalMappingStore.php`
  - `modules/commerce/Billing/src/Infrastructure/Billium/V1UsageAttribution.php` (реализует `Billium\Usage\Contracts\UsageFactV1Attribution`)
  - `modules/commerce/Billing/src/Infrastructure/Billium/V2UsageAttribution.php` (реализует `Billium\Usage\Contracts\UsageAttribution`)
  - `modules/commerce/Billing/tests/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:**
  - `modules/commerce/Billing/database/migrations/*` (D5 адаптер хоста + D7 mapping):
    - `trf_delivery_receipts` (`UNIQUE(space_id, destination, outbox_id)`, `UNIQUE(space_id, destination, line_key, export_revision)`, `UNIQUE(space_id, destination, window_id, out_seq)`, индекс `(destination, retry_at, id)` для незавершённых).
    - `trf_feed_cursors` (`UNIQUE(space_id, destination, window_id)`).
    - Таблица неизменяемой привязки `OriginalMappingStore` (D7: `source_ref` -> `customerRef`, `billingAccountRef`, `subjectRef`, `componentRef`, `agreementRef`, `agreementRevision`, `mappingRef`, `validFrom/Until`, `periodRef`, UTC-границы, версии цены/налога/округления).
- **Контракты и поведение:**
  - `BillableRelay`: обходит `BillableFeed::listWindows` от начала (включая пустые и переоткрытые окна), в одной TX с `trf_feed_cursors` вставляет заготовки `trf_delivery_receipts` из `readAfter`; выбирает готовые строки через `FOR UPDATE SKIP LOCKED`, проверяет `acked` статус предыдущей `export_revision` той же `line_key`, захватывает lease (`claim_version`), до сети сохраняет канонические `wire_bytes`/`digest`, после commit вызывает HTTP `usage.fact.v1` или embedded `Usage::acceptUsageFact` / `Usage::submitUsageFact`, в новой TX проверяет `claim_version` и разбирает `accepted`/`duplicate` -> `acked`, `conflict` -> карантин (блокирует seal окна), потерянный ACK -> повтор теми же байтами и ключом.
  - `OriginalMappingStore` + `V1UsageAttribution::resolve(Caller, UsageFact) -> ?UsageFactV1Inputs` + `V2UsageAttribution::resolve(Caller, UsageFactV2) -> ?AttributionSnapshot`: проверяют доверие источника, `sourceRef`, `sourceDigest`, исходную атрибуцию, период и `correctionRef`; при отсутствии доказательства возвращают `null` (отказ).
  - `DeliveryStore` реализует `DeliveryEvidence::acknowledged(window, through)` на центральном соединении.
  - Приёмка `make test-module MODULE=Billing`: потеря ACK, конфликт, строгий порядок `rev1 -> rev2`, нулевая замена `"0"` в S7/S12.
- **Не трогать (Out of scope):** `QualifiedBillingRoute`, `WindowPublisher`, `PeriodBilling` (`E5.2`), изменения в репозитории `Billium` (`E5.3`), живой токенный S6/S7 (`E5.4`).

---

## E5.2

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E5.1`, `E4.3`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Infrastructure/Billium/QualifiedBillingRoute.php` (реализует `Tariffler\Quotas\Contracts\BillingRouteSupport`)
  - `modules/commerce/Billing/src/Infrastructure/Billium/WindowPublisher.php`
  - `modules/commerce/Billing/src/Infrastructure/Billium/PeriodBilling.php`
  - `modules/commerce/Billing/src/BillingServiceProvider.php` (привязка `BillingRouteSupport`)
  - `modules/commerce/Billing/tests/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:**
  - `modules/commerce/Billing/database/migrations/*` (D5/D7):
    - `trf_manifest_deliveries` (`UNIQUE(space_id, destination, window_id, generation)`, `UNIQUE(space_id, destination, manifest_id)`, `UNIQUE(destination, seller_ref, environment, billium_source_ref, evidence_seq)`).
    - `trf_evidence_heads` (`PK(destination, seller_ref, environment, billium_source_ref)` для монотонного выделения `evidenceSeq`).
    - Журнал квитанций `PeriodBilling` (aggregate ID, rated basis ID, booking/invoice/correction квитанции).
- **Контракты и поведение:**
  - `QualifiedBillingRoute::qualify`: проверяет совместимость спецификации, метрики, единицы и цены у Billium; до выпуска `token` в `E5.3`/`E5.4` отклоняет платный `token` до dispatch, пропуская поддержанные `second` и `fixed`-компоненты.
  - `WindowPublisher`: последовательно забирает недостающие поколения `g` манифестов из `BillableFeed::manifest`, проверяет `prior_digest`, в одной TX под lock `trf_evidence_heads` выделяет `evidenceSeq` и создаёт запись доставки, собирает все локальные группы одного `billium_source_ref`, формирует `SourceCompleteness` (включая нулевые окна) и вызывает `SourceCompletenessIntake::record(RecordSourceCompleteness)`; `g+1` отправляется после ACK `g`.
  - `PeriodBilling`: по квитанции полноты вызывает Billium `AggregationService::freeze(FreezeAggregate)` -> `RatingPreparer::prepare` -> `RatingBooking::book` / `prepareObligation`, а для позднего переоткрытого поколения — `RatingCorrection::prepare` / `apply` по исходному rated basis и `postFinalPolicy` (`accept_adjust`, `reopenAllowed=true`).
  - Приёмка `make test-module MODULE=Billing`: положительный сквозной контроль на `second` (S10 `2700 second`) и отдельном `fixed`-компоненте: приём -> полнота -> freeze -> rating/booking -> документ -> коррекция по исходному основанию.
- **Не трогать (Out of scope):** Модификации репозитория `Billium` (`E5.3`), включение `token` в `E5.4`, волны `E6.*`.

---

## E5.3

- **Репозиторий и область:** `Billium` · `spec/ fixtures/ packages/ tests/ conformance/` (зависит от `E3.3`)
- **Создать / изменить (файлы и классы):**
  - Новая согласованная ревизия `spec/revisions/<rev>/` (`p4Unit`, `metric`, `fact`, `aggregate`, `price`, `rated_basis`, `capabilities.v2`, `upgrade-map.json`) с поддержкой единицы `token` и точной ставки за 1 000 / 1 000 000 токенов
  - `fixtures/vectors/` (положительные, ошибочные и граничные векторы `token` для PHP и Dart, а также неизменные векторы `2026-10`)
  - `packages/` (`contracts`, `usage`, `rating`, `server` — согласование версий и `CapabilitiesV2` для embedded и remote)
  - `tests/` и `conformance/` (PG-тесты S6/S7 и регрессия `2026-10`)
- **Таблицы и миграции:** Миграции/схемы самого Billium при необходимости в `packages/`; таблиц `trf_*` и зависимостей на Tariffler/Edufy/AI SDK нет.
- **Контракты и поведение:**
  - В новой согласованной ревизии единица `token` поддерживается по всей цепи `MetricVersion` -> `UsageFactV1/V2` -> `Aggregate` -> `PriceVersion` -> `RatedBasis` -> `RatingCorrection`, с сохранением точных исходов и отказов (`billium.validation.invalid`) на ревизии `2026-10`.
  - Векторы: `1000` покрыто + `300` платных токенов при `200 коп. / 1000` -> `60 коп.`; замена `300 -> 250` -> `50 коп.` и кредит-нота `−10 коп.` на исходного плательщика M1 при переходе к M2; `253` токена -> `50.6 коп.` -> `51 коп.` (`HALF_EVEN`); нулевая коррекция `"0"`; конфликт ревизии.
  - Приёмка: `composer test && composer test:pg && docker compose run --rm toolchain bash scripts/ci.sh --layer conformance`.
- **Не трогать (Out of scope):** Репозитории `Tariffler` и `Edufy`.

---

## E5.4

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/ modules/ai/AiCore/` (зависит от `E5.2`, `E5.3`, `E3.5`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Infrastructure/Billium/{QualifiedBillingRoute,BillableRelay,WindowPublisher,PeriodBilling}.php` (активация согласованной новой ревизии спецификации с `token`)
  - Интеграционные тесты S6/S7 в `modules/commerce/Billing/tests/` и `modules/ai/AiCore/tests/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** `нет` (использует таблицы `E5.1`/`E5.2` и `E3.1`–`E3.4`).
- **Контракты и поведение:**
  - Сквозной прогон S6/S7 с квалифицированной новой версией Billium:
    - S6: A резервирует `800`, B запрашивает `500` из пула M1 (`1000`) с согласием `300` M1 -> `1 billable line`, `quantity="300", rev1` -> `60 коп.` на M1.
    - S7: переход B к M2, новая цена, повтор `rev1` без изменений, замена `500 -> 450` -> тот же `factId`, `quantity="250", rev2`, исходные период/цена/аккаунт M1, исходный invoice неизменен + одна кредит-нота `−10 коп.` M1, M2 — `0`.
  - При неподтверждённой версии или несовместимой конфигурации `QualifiedBillingRoute` даёт отказ до `authorizeDispatch`.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Переключение владельцев и перенос legacy-кредитов Edufy (`E6.*`), релизные профили Tariffler (`E7.*`).

---

## E6.1

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E1.3`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Infrastructure/Tariffler/CutoverJournal.php` (срез инвентаризации, водяной знак, диагностика расхождений)
  - Инструмент/команда инвентаризации волны 1 в `modules/commerce/Billing/src/Application/Tariffler/` + тесты (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Таблицы журнала cutover в Commerce DB (D7): инвентаризационный срез на единой позиции БД и журнала событий (`bil_entitlements`, agent defaults, legacy morph/ID, `bil_credit_accounts`, купленные и грантовые партии, `bil_credit_entries`, сроки истечения, открытые и `unknown`-резервы, корректировки, счета/возвраты, инспекция фактических таблиц наследия Subscriptionify, пометка потерянных связей и отсутствующих согласий статусом разбора).
- **Контракты и поведение:**
  - Волна 1: снимает воспроизводимый согласованный срез с точными количествами и суммами (до `1/10 000` кредита и `0.01 RUB`) без изменения действующего writer.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Запись в Tariffler (`E6.2`), переключение маршрута (`E6.3`), перенос балансов (`E6.4`), деньги (`E6.5`).

---

## E6.2

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E6.1`, `E2.3`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Application/Tariffler/{EntitlementBridge,ShadowComparison}.php`
  - Backfill-импортер в изолированное теневое хранилище Tariffler + тесты (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Таблица/схема теневого сравнения в Commerce DB (D7: изолированное теневое хранилище/namespace с позициями watermark, old/new квитанциями, причиной расхождения; у теневого Billium отключена реальная отправка счетов и платежей).
- **Контракты и поведение:**
  - Волна 2: догоняет изменения от среза `E6.1` до общего `watermark`, пока Commerce остаётся единственным боевым владельцем.
  - `EntitlementBridge` раздельно воспроизводит доменное чтение (agent default при отсутствии строки в `bil_entitlements`) и wire `commerce.entitlements.check` (`not found` / `commerce.entitlement_not_set`), а также отдельно проверяет явный запрет и недоступность источника.
  - `ShadowComparison` построчно сверяет `outcome/reason`, `source`, `payer/account`, `unit`, `budget`, `held/used`, порядок событий, `version` и `digest` — строгий 0%-допуск на ошибки прав/плательщика/баланса.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Переключение боевого трафика (`E6.3`), перенос старых кредитов (`E6.4`), денежная волна (`E6.5`).

---

## E6.3

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E6.2`, `E3.5`, `E4.1`)
- **Создать / изменить (файлы и классы):**
  - `modules/commerce/Billing/src/Application/Tariffler/OperationOwnerRouter.php`
  - Обновление `CutoverJournal` и интеграция маршрутизации в `BillingServiceProvider` / wire-хендлеры + тесты (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Таблица маршрута операций в Commerce DB (D7): `(scope, kind, business_key) -> owner_engine, owner_ref, cutover_epoch, input_digest` с `UNIQUE(scope, kind, business_key)`, FK/ссылкой продолжений, refund и status на исходное намерение; запись версии маршрута `T_cutover`.
- **Контракты и поведение:**
  - Волна 3 (обратимый паритет прав и новых пулов): определяет множество изменений, представимых в `bil_entitlements` + agent defaults, и доказывает обратную проекцию на `watermark`.
  - Закрывает прежнему владельцу запись переключаемой функции, дожидается позиции, переключает новые назначения/чтения на Tariffler и фиксирует `T_cutover`; каталожные правки идут через журнал Commerce для возможности отката.
  - Прежние `ai_credits` остаются строго за Commerce; новые независимые квоты в токенах ведутся в Tariffler со своей единицей/источником/согласием. `OperationOwnerRouter` закрепляет `owner_engine` **до** первой отправки: повтор со старым ключом или продолжение старой операции не списывает из другого кошелька.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Передача старых `ai_credits` (`E6.4`), денежное переключение (`E6.5`), непредставимые расширения прав (`E6.7`).

---

## E6.4

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E6.3`, `E4.3`)
- **Создать / изменить (файлы и классы):**
  - Инструмент поштучного переноса и сверки старых `ai_credits` + репетиционные тесты в `modules/commerce/Billing/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Поля/записи изоляции партий и удержаний в `CutoverJournal` (D7: per-grant/per-hold owner, доступная часть, изолированное обязательство, парные квитанции дельт).
- **Контракты и поведение:**
  - Волна 4 (подготовка/репетиция; боевое включение требует отдельного утверждения владельцем продукта и версионированной конверсии при смене единицы): останавливает новые credit-намерения пула, доводит открытые/unknown резервы и возвраты старого владельца до финала или изолирует их обязательства с доказанным свободным остатком; переносит отдельно каждую партию покупки/гранта с её сроком, происхождением и порядком расходования; сверяет с `bil_credit_entries` до `1/10 000` кредита.
  - При недоказанной изоляции ждёт завершения или оставляет пул в Commerce. Позднюю коррекцию старой операции проводит её владелец; изменение переданного остатка проводится одной связанной дельтой с устойчивым ключом и квитанцией, а при неизвестном исходе дельты затронутый остаток блокируется до сверки.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Самостоятельный боевой перенос без решения владельца, денежное переключение (`E6.5`), обратный перенос (`E6.8`).

---

## E6.5

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E6.2`, `E5.2`, а для токенного профиля также `E5.4`)
- **Создать / изменить (файлы и классы):**
  - Квалифицированный адаптер `BilliumCutoverQualificationPort` (взамен `UnavailableBilliumCutoverQualification`), привязка в `BillingServiceProvider`, обновление/тесты рядом с `QualifyBilliumMoneyCutover` и `BilliumCutoverConformanceTest` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Таблицы сопоставления ID/периодов и финансовой тени в Commerce/адаптере Billium.
- **Контракты и поведение:**
  - Волна 5: теневое сравнение минимум за 1 полный расчётный период на общей позиции по каждому основанию/плательщику; допуск — точное совпадение до `1/10 000` кредита и до `1 коп. RUB` (`scale 2`), включая коррекции.
  - Заполнение mapping ID, квалификация через `QualifyBilliumMoneyCutover`; после границы `T_cutover` новые денежные намерения принимает Billium, а повторы, возвраты и коррекции направляются владельцу исходного документа (`OperationOwnerRouter`); сбой выдачи права после оплаты повторяет только выдачу.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Испытания остановки/отката (`E6.6`–`E6.8`).

---

## E6.6

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E6.3`, `E6.5`)
- **Создать / изменить (файлы и классы):**
  - Стоп-триггеры волны, инструмент дренирования и отката представимых изменений + тесты в `modules/commerce/Billing/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Поля SLA-порогов, водяных знаков и журнала остановок/отката в `CutoverJournal`.
- **Контракты и поведение:**
  - Волна 6: оператор до волны фиксирует допуски давности входа/outbox, срока разбора `unknown` и `p99`; ошибочное право/разглашение, списание без согласия, неверный payer, второе применение эффекта, отрицательный остаток, необъяснённая построчная разница, невосстановимый gap или превышение срока разбора/`p99` немедленно останавливают открытие новых намерений в затронутой области, сохраняя позиции и исходных владельцев продолжений.
  - Испытание обратимого отката: закрыть текущий writer, дренировать до контрольной позиции, воспроизвести представимые изменения в `bil_entitlements`/agent defaults, доказать построчный паритет, открыть прежний writer; неопределённый индивидуальный исход проверять по ключу у владельца.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Граница необратимости (`E6.7`), обратный перенос старых кредитов (`E6.8`).

---

## E6.7

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E6.6`)
- **Создать / изменить (файлы и классы):**
  - Контроль границы обратимости и правила заморозки в `CutoverJournal` / `OperationOwnerRouter` + тесты в `modules/commerce/Billing/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Поля границы активации расширенных прав и флага представимости в `CutoverJournal` (D7).
- **Контракты и поведение:**
  - Волна 7: расширенные возможности (первый override, многоконтекстное право или делегация, непредставимая в `bil_entitlements`) активируются отдельным решением с записью границы в `CutoverJournal`.
  - Испытание двух откатов: представимый сегмент проходит обратную проекцию и откатывается при доказанном паритете, а для затронутой непредставимой возможности новые операции выключаются/замораживаются у текущего владельца (Tariffler) для исправления на месте.
  - Приёмка `make test-module MODULE=Billing`.
- **Не трогать (Out of scope):** Обратная передача старых кредитов (`E6.8`).

---

## E6.8

- **Репозиторий и область:** `Edufy` · `modules/commerce/Billing/` (зависит от `E6.4`, `E6.6`)
- **Создать / изменить (файлы и классы):**
  - Процедура обратной передачи Tariffler -> Commerce по партиям и проверки `Inv50` + тесты в `modules/commerce/Billing/` (`make test-module MODULE=Billing`)
- **Таблицы и миграции:** Использование таблиц изоляции `CutoverJournal` (D7: per-grant/per-hold owner, доступная часть, парные квитанции дельт).
- **Контракты и поведение:**
  - Волна 8: останавливает новые резервы, фиксирует свободные купленные/грантовые партии, сроки, каждое `held`/`unknown` и исходного `owner`; передаёт обратно в Commerce **только** доказанный свободный остаток через проверенный публичный путь, соответствующий `Inv50_NoAutoOverageTest` и реальному основанию (фиктивные покупки/выдачи запрещены!).
  - Дельта окончательного исхода удержания проводится единожды с парой квитанций и ссылкой на старую операцию; при отсутствии допустимого пути записи сохраняется текущий владелец до урегулирования.
  - Приёмка `make test-module MODULE=Billing`: воспроизведение `pending_reconciliation`, позднего `release`/`refund`, потерянного ACK дельты и сверка обоих журналов до `1/10 000` кредита.
- **Не трогать (Out of scope):** Репозитории `Tariffler` и `Billium`, выпуск релизных профилей (`E7.*`).

---

## E7.1

- **Репозиторий и область:** `Tariffler` · `packages/testkit/ tests/ examples/ resources/distribution/ scripts/ .github/ composer.json composer.lock phpunit.xml` (зависит от `E4.4`, `E5.2`)
- **Создать / изменить (файлы и классы):**
  - `examples/external-meter/` (самостоятельный пакет-пример внешнего провайдера `MeterDefinition`, например время обработки `1250 ms -> 1.250 s` со `scale=3`, эволюция `v1 -> v2`)
  - `resources/distribution/packages.json` и скрипты сборки архива/feed в `scripts/` + `.github/` (все URL разрешаются после переноса каталога `TARIFFLER_DIST` в изолированное окружение, без `path`/`symlink` репозиториев)
  - `tests/Consumer/` и `packages/testkit/tests/` (матрица всех 6 профилей установки на PHP 8.4 и 8.5 + PG16)
- **Таблицы и миграции:** `нет` (проверяет чистые установки миграций D2–D5 по профилям).
- **Контракты и поведение:**
  - Проверяет 6 независимых consumer-приложений вне монорепозитория из одного versioned Composer feed:
    1. `core` only
    2. `core + sponsorship`
    3. `core + quotas`
    4. `core + sponsorship + quotas`
    5. профиль со сторонним `examples/external-meter`
    6. профиль с `dev-testkit` (`require-dev: axiomasoft/tariffler-testkit`)
  - Проверяет обновление расширения `v1 -> v2`: открыть резерв/снимок на `v1`, обновить расширение до `v2`, выполнить `settle`/`release`/`correct` по сохранённому старому снимку и версии обработчика `v1`.
  - Приёмка `composer ci:build-dist && composer ci:consumer`.
- **Не трогать (Out of scope):** Замеры горячего пула/restore (`E7.2`), финальный релиз-кандидат (`E7.3`).

---

## E7.2

- **Репозиторий и область:** `Tariffler` · `packages/quotas/ packages/testkit/ tests/ scripts/` (зависит от `E3.5`, `E4.2`)
- **Создать / изменить (файлы и классы):**
  - Тесты и бенчмарк-скрипты восстановления БД и нагрузки горячего пула в `packages/quotas/tests/`, `tests/`, `scripts/` (при необходимости helper-утилиты в `packages/testkit/src/`)
- **Таблицы и миграции:** `нет` (анализ фактических планов запросов, ожиданий lock и необходимости индексов/секционирования/траншей по данным измерений без преждевременного изменения D2–D5).
- **Контракты и поведение:**
  - Восстановление после бэкапа и повтор доставки: восстановить PG-базу, сначала сверить принятые удалённые квитанции, исходящие ключи и позиции, затем включить writer и повторить доставку — итог должен дать ровно то же число `trf_movements` и денежных/выходных строк.
  - Нагрузочный прогон горячего общего пула: замерить `lock wait`, `throughput`, число `retry`/`timeout`, задержки `p95`/`p99` на заданном профиле нагрузки пилота; зафиксировать эмпирические пороги `lock_timeout` и критерий выбора «общий пул vs выделенный транш vs будущее секционирование».
  - Приёмка `composer ci:postgres`.
- **Не трогать (Out of scope):** Внедрение PG18 или секционирования без отдельного решения, публикация тега (`E7.3`).

---

## E7.3

- **Репозиторий и область:** `Tariffler` · `tests/ scripts/ resources/distribution/ .github/` (зависит от `E7.1`, `E7.2`)
- **Создать / изменить (файлы и классы):**
  - Сводная матрица приёмки **S1–S12** по профилям, воспроизводимая проверка дистрибутива/восстановления и финальные регрессионные проверки в `tests/`, `scripts/`, `resources/distribution/`, `.github/`
- **Таблицы и миграции:** `нет`
- **Контракты и поведение:**
  - Собирает доказательства прохождения S1–S12 по применимым профилям, воспроизводит чистую установку из `TARIFFLER_DIST` и restore/replay; разделяет готовность выпуска: доступные профили (`second`/`fixed` по `E5.2`), токенный платный пилот (требует `E5.4`) и ввод в Edufy (требует соответствующей волны `E6`).
  - Полная приёмка: `composer ci:test && composer ci:postgres && composer ci:build-dist && composer ci:consumer`.
  - До `accept` доступно разовое независимое ревью всей серии через Grok (`--extra-grok`), основная квитанция остаётся за Astra; готовит релизного кандидата, публикация тега и живые переключения остаются за владельцем.
- **Не трогать (Out of scope):** Публикация Git-тегов/релизов, изменение видимости репозитория, запуск боевых платежей или боевого cutover Edufy.
