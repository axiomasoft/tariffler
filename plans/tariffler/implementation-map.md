# Каталоги, классы и точки вызова

Целевая раскладка первой линии. В дереве фигурные скобки перечисляют отдельные файлы или каталоги. Каждый перечисленный PHP-тип занимает одноимённый файл. Столбец «Вызовы и результат» ниже определяет, что команда должна поместить внутрь типа. Миграции и исходный код создаются на этапах E1–E7. Номера A и D соответствуют [архитектуре](architecture.md) и [схеме](data-model.md).

```text
composer.json                         project, path repositories только при разработке
packages/
  core/
    composer.json                     axiomasoft/tariffler, PSR-4 Tariffler\Core\
    config/tariffler.php              connection и настройки проверки authority
    database/migrations/              space, command, authority head, catalog, assignment, override (D2)
    src/
      TarifflerServiceProvider.php
      CorePlugin.php
      Contracts/{AuthorityVerifier,CoverageContributor,FeatureEvaluator}.php
      Data/{Ref,AccessQuery,AuthorityProof,AuthorityEvidence,CoverageCandidate,CoverageDecision,CommandIdentity,CommandReceipt}.php
      Catalog/{PublishPlanVersion,RetirePlanVersion,AssignPlan,SetOverride,CompileTerms,BuiltinFeatureEvaluator}.php
      Access/{DecideAccess,ResolveCoverage,ExplainAccess,ApplyAuthorityChange}.php
      Storage/{CatalogStore,CommandJournal,HandlerRegistry}.php
    tests/{Catalog,Access,Consumer}/
  sponsorship/
    composer.json                     axiomasoft/tariffler-sponsorship, Tariffler\Sponsorship\
    database/migrations/              coverage revisions (D3)
    src/{SponsorshipServiceProvider,SponsorshipPlugin}.php
    src/Coverage/{SetCoverage,DelegatedCoverage,CoverageStore}.php
    tests/Coverage/
  quotas/
    composer.json                     axiomasoft/tariffler-quotas, Tariffler\Quotas\
    database/migrations/              meters, grants, projections, usage, stream windows (D3–D5)
    src/{QuotasServiceProvider,QuotasPlugin}.php
    src/Contracts/{MeterDefinition,BillableFeed,BillingRouteSupport,DeliveryEvidence}.php
    src/Data/{UsageFact,Allocation,ReservationReceipt,BillableLine,WindowManifest}.php
    src/Funding/{ConfigureFunding,GrantSchedule,GrantLedger}.php
    src/Usage/{ReserveUsage,DispatchReservation,SettleUsage,CorrectUsage,ResolveAllocation,ReadUsage,AllocateUsage}.php
    src/Meters/{SeatOccupancy,StorageGauge}.php
    src/Delivery/{RecordSourceInput,SealWindow,DatabaseBillableFeed}.php
    src/Console/SweepReservations.php
    src/Storage/{QuotaStore,UsageStore,StreamStore,VerifyProjections}.php
    tests/{Concurrency,Revisions,Meters,Delivery}/
  testkit/
    composer.json                     axiomasoft/tariffler-testkit, Tariffler\Testkit\
    src/{FrozenClock,Barrier,FakeAuthority,ScenarioFixtures}.php
    tests/Contracts/
tests/{Arch,Consumer}/                 graph и внешние приложения только из релизных артефактов
examples/external-meter/              сторонний провайдер, своя версия MeterDefinition
resources/distribution/packages.json  версия feed с одного тега
```

### Ядро

| Каталог и типы | Вызовы и результат |
|---|---|
| `TarifflerServiceProvider`, `CorePlugin` | Каждый provider загружает ресурсы своего пакета по путям от `__DIR__`. TarifflerServiceProvider регистрирует конфигурацию, миграции и привязки на именованном соединении. Регистрирует плагин через `ExtensionRegistrar::builtInFor`. `CorePlugin::manifest/register` объявляет слоты `FeatureEvaluator` и `CoverageContributor`, реализацию BuiltinFeatureEvaluator для штатных состояний терма. Порт полномочий привязывает хост. Отсутствие реализации закрывает защищённый запрос. |
| `Data/Ref, AccessQuery, AuthorityProof, AuthorityEvidence` | Ref содержит namespace/type/id. В запросе space, actor, beneficiary, feature, context, effectiveAt/knownAt. Proof привязывает действие, actor/beneficiary, контекст и operationKey к списку обязательных AuthorityEvidence. Элемент содержит authorityRef, streamScopeRef, subjectScopeRef, expectedEpoch, minimumSourceSeq, checkedAt, validUntil, scope и outcome. DTO неизменяемы. `verify` собирает независимые доказательства, D6 проверяет их все под lock. |
| `Data/CoverageCandidate, CoverageDecision` | Candidate хранит правило, договорный приоритет, длину и условия пути, режим, `includedFunding` и `overageFunding` как типизированные внешние ссылки. Решение содержит outcome/reason, выбранную версию/терм, проверенные доказательства и оба основания. Финансовые ссылки опциональны. |
| `Data/CommandIdentity, CommandReceipt`, `Storage/CommandJournal` | Identity формирует область, kind, key и canonical digest. `CommandJournal::run(identity, callback)` владеет одной локальной TX и передаёт connection в обработчик. Callback возвращает типизированный результат/отказ. Journal сохраняет его в D2. `lookup` читает подтверждённый исход с primary. Повторные участники в одной TX используют переданное соединение. |
| `Contracts/AuthorityVerifier` | `verify(query, action, operationKey?) → AuthorityProof`. Реализация проверяет пользовательское право в хосте до экономической TX и возвращает allow/deny/unavailable с версией и сроком. Сервисная идентичность коллектора при закрытии и текущий зритель исторических данных имеют отдельные действия. |
| `Contracts/CoverageContributor, FeatureEvaluator` | `candidates(query,proof,policyView) → list<CoverageCandidate>` читает согласованный срез локальной политики. `FeatureEvaluator::id/version`, `validate(params,schemaVersion)`, `evaluate(term,overrides,context)` реализуют новый тип терма. Зарегистрированные evaluators чистые, без списаний и внешних вызовов. |
| `Storage/HandlerRegistry, CatalogStore` | `HandlerRegistry::resolve(slotContract,handlerId,version)` использует `Extensions::handler(slotContract, id@version)` для зарегистрированного ключа. Контракты дополнительных слотов передаёт вызывающий пакет. Core импортирует только собственные контракты и Packman. Store читает/публикует версии и термы, выбирает временные строки по двум осям, оформляет policy fence и позицию по D1/D6. В него передаётся пространство и соединение на каждом write/read. |
| `Catalog/CompileTerms, PublishPlanVersion, RetirePlanVersion` | Первому передаются черновик, база и реестр. Он проверяет совместимость/циклы и возвращает материализованные термы с происхождением/digest. Второй принимает admin proof и ожидаемую версию, вызывает компилятор под lock, пишет через CatalogStore в CommandJournal и возвращает version ID. `RetirePlanVersion::retire` по ожидаемой версии и admin proof под тем же fence однократно закрывает новые назначения и возвращает квитанцию. |
| `Catalog/AssignPlan, SetOverride`, `Access/ApplyAuthorityChange` | `assign` создаёт или находит стабильный заголовок, под fence записывает новые сегменты его редакции со сроками, priority и direct/self_pay/none и основаниями. AssignPlan принимает только доступную к назначению версию. `override` принимает субъект/контекст/функцию, для правила конкретного договора также assignmentId. `ApplyAuthorityChange` проверяет источник и последовательность, сохраняет позицию потока, обновляет epoch/отзыв конкретной связи по каноническому ключу A2. При разрыве блокирует зависимое основание до доказанного replay. |
| `Access/ResolveCoverage, DecideAccess, ExplainAccess` | ResolveCoverage сначала проверяет запрет по субъекту. Сам строит прямой кандидат из текущего сегмента назначения, при self_pay завершает внешний поиск, иначе объединяет с вкладами CoverageContributor и применяет приоритеты/правило неоднозначности A2. DecideAccess вызывает AuthorityVerifier, CatalogStore и evaluator. Для reserve доступна форма решения на уже проверенном proof и под policy fence в переданной TX. ExplainAccess воспроизводит каталожное решение на (effectiveAt,knownAt) и фильтрует вывод для текущего зрителя. Объяснение расхода вызывает ReadUsage из quotas. |

### Спонсорство

| Каталог и типы | Вызовы и результат |
|---|---|
| `SponsorshipServiceProvider, SponsorshipPlugin` | Регистрируют миграции D3 и один `CoverageContributor`. Пакет получает core по Composer. |
| `Coverage/SetCoverage, CoverageStore` | `setCoverage(key,expectedRevision,edge,valid,evidence)` проверяет право распоряжаться покрытием и передавать его дальше. Store под policy fence читает граф в space, проверяет пересечения/циклы и записывает версию. Возвращается ID редакции или причина отказа. |
| `Coverage/DelegatedCoverage` | Реализует `CoverageContributor`, читает путь по подтверждённым связям и условиям, остановку по self-pay и защищённый запрет. Возвращает candidate с отдельными основным и платным договорами. ID пула и месячные счётчики разрешает quotas на своей стороне. |

### Квоты и доставка

| Каталог и типы | Вызовы и результат |
|---|---|
| `QuotasServiceProvider, QuotasPlugin`, `Contracts/MeterDefinition` | Provider привязывает один QuotaStore/UsageStore/StreamStore на connection из core, миграции D3–D5 и BillableFeed. Plugin публикует слот измерителей. `MeterDefinition::id/version/describe` задают единицу, scale, семантику, dimensions и схему параметров. `validate(fact)` проверяет совместимость. Для измеряемой операции `estimate(upperBounds,params) → Quantity` даёт максимум в единице пула, `measure(confirmedBreakdown,params) → Quantity` даёт точное подтверждение в той же единице. Это чистые методы зарегистрированного типа. ReserveUsage выбирает его по версии терма, SettleUsage и CorrectUsage достают ту же пару ID/версия из snapshot. Например, внешний метр времени обработки берёт подтверждённые миллисекунды от коллектора и переводит их по версии политики в секунды с заданным scale. Testkit проверяет 1 250 ms → 1,250 s при scale 3, запись v1 до обновления и повтор v1 после регистрации v2. Физические счётчики и рассчитанные коммерческие единицы хранятся отдельно. Журнал, лимиты, блокировки и отправку выполняет движок. Для мест и storage gauge соответствующие команды используют режим из describe. |
| `Contracts/BillingRouteSupport, DeliveryEvidence` | Хост реализует `qualify(basis,meter,unit,priceRef) → capabilityProof` и `acknowledged(window,through) → counts,digests,conflicts`. Проверку совместимости получает ReserveUsage до TX, внутри сверяет версию/срок локального допуска. Без положительного результата новый платный резерв закрыт. SealWindow читает подтверждения через DeliveryEvidence на центральном соединении под замком окна. В хосте BillingRouteSupport реализует QualifiedBillingRoute, DeliveryEvidence — DeliveryStore. |
| `Data/UsageFact, Allocation, ReservationReceipt` | Факт несёт source/factId/revision/predecessor, work/attempt, метрику и единицу, quantity, интервал/время, финальность и доказательство. Allocation перечисляет включённые, платные и спорные части с их ссылками. Квитанция содержит operationKey, резерв и fence, сроки, удержанные части и допускаемый максимум. |
| `Funding/ConfigureFunding` | Регистрирует версии метрик и пулы, выполняет `bindPool` и `setConsent` из A3. Создаёт строку pool_balances при создании пула. Привязку выбирает по assignment, basis, coverage selector, scope и метрике D3. Открывает независимые месячные строки подлимита и согласия. Несовместимость метрики и отсутствие привязки возвращают явную причину. |
| `Funding/GrantSchedule, GrantLedger` | `GrantSchedule::occurrences` — чистое разбиение подтверждённого срока по версии календаря на устойчивые ключи и UTC-границы. Расписание хранит Commerce. При открытии каждого из 12 месяцев его worker обращается к `GrantLedger::issueGrant` с исходным funding/period key. GrantLedger выполняет `issueGrant/voidGrant/expireGrant/transferGrant` через CommandJournal, меняет партии и общий pool_balances через QuotaStore, записывает причину, движения и квитанцию. При отмене закрывается свободная доля уже выпущенных партий. |
| `Usage/ReserveUsage` | `reserve(identity,query,meter,maximum)` получает proof, входит в CommandJournal, вызывает DecideAccess, разрешает funding и под замками QuotaStore вычисляет grant parts и согласованный избыток. В одной TX сохраняет snapshot, резерв/части, window_work и удержания. Наружу возвращается ReservationReceipt. |
| `Usage/DispatchReservation`, `Console/SweepReservations` | `authorizeDispatch/renew/release/escalateExpiredDispatch` применяют таблицу A3 через state_version и dispatch fence. `SweepReservations` запускается планировщиком хоста, сканирует индекс lease у held/dispatching. Для каждого кандидата вызывает команду с ключом из ID, fence и вида перехода, повторно проверяет lease под lock. Зависший dispatch переходит в pending_reconciliation с тем же attempt/удержаниями, просроченный held — в expired. Для неподтверждённого внешнего результата доступен status и запрос к источнику по attempt. |
| `Usage/AllocateUsage` | Чистый расчёт по исходным Imax/Bmax, прежнему split и доступным добавочным ёмкостям A3. Возвращает полную аллокацию, дельты и причину разбора. Порог оплаты исходного снимка сохраняется при утрате освобождённого покрытия. Возврат в истёкшую партию адресуется в expired. |
| `Usage/SettleUsage, CorrectUsage` | `settle(reservation,fact)` или `record(preapprovedBasis,fact)` проверяет доказательство/метрику и вызывает AllocateUsage. CorrectUsage принимает полную замену, сверяет предшественника и использует исходный snapshot. Обе операции записывают через UsageStore первичный факт/аллокацию, через QuotaStore движения и проекции, через StreamStore вход и выход в той же TX. |
| `Usage/ResolveAllocation` | `resolveAllocation(key,allocationId,expectedDigest,disposition,evidence)` проверяет полномочие экономического контролёра, актуальную ревизию и весь объём спорной части. Под lock исходного окна/факта сохраняет одно resolution и запускает повторную проверку поколения. Для platform_absorbed платная строка прежняя. Возвращает квитанцию либо stale/conflict. |
| `Usage/ReadUsage` | `remaining(query,meter,at)` даёт доступный остаток на позиции. `status(identity)` возвращает долговечный исход. `explain(fact,revision,viewer)` читает snapshot и историю в разрешённом объёме. |
| `Meters/SeatOccupancy, StorageGauge` | `acquireSeat/releaseSeat` открывают/закрывают активное владение при сериализованной ёмкости. `recordGauge/aggregate` принимают уровень байтов с позицией и интегрируют до следующего события/конца окна, проверяя начальный уровень. Версионирует sample_key по predecessor/source_seq. Для каждого затронутого окна под series → window locks выполняет record/correct через переданную TX, снимает dirty и сохраняет исходную атрибуцию и платную ревизию при изменении количества. |
| `Storage/QuotaStore, UsageStore, StreamStore, VerifyProjections` | QuotaStore блокирует проекции только в порядке D6 и применяет эффект по уникальному ключу. UsageStore закрепляет snapshot и цепочку ревизий, переносит резерв между состояниями по state_version. StreamStore блокирует окна, регистрирует входные позиции, назначает out_seq и экспортную ревизию, пишет неизменяемые строки. VerifyProjections воспроизводит остатки на одной позиции и выдаёт разницу по каждому пулу/гранту/лимиту. |
| `Delivery/RecordSourceInput, SealWindow` | Первому доверенный коллектор передаёт источник/позицию/итог и закрывающий диапазон с digest. Запись входа при settle участвует в её TX. SealWindow проверяет ожидаемые источники, unknown, спорные части, подтверждения выходов и атомарно фиксирует поколение манифеста под тем же lock окна. |
| `Contracts/BillableFeed`, `Delivery/DatabaseBillableFeed`, `Data/BillableLine, WindowManifest` | `listWindows(space,afterId?,limit)` возвращает страницу ID по стабильному ключу, состояния, последнюю запечатанную generation и позицию выхода, включая пустые и старые окна. Полный обход периодически начинается заново, строки хранятся до подтверждения всеми назначениями и срока исправлений. `readAfter(window,position,limit)`, `readLine(id)`, `manifest(window,generation)` возвращают неизменяемые данные. BillableLine содержит space, outboxId, windowId, outSeq, lineKey, source/factId, exportRevision, первоначальную привязку, полное платное количество и digest. WindowManifest содержит входные и выходные доказательства D5. |

### Приложение Edufy и финансовый адаптер

Размещение ниже предложено для существующих модулей. Корни — `modules/commerce/Billing/src` и `modules/ai/AiCore/src`. Модули-владельцы представляют данные через свои действующие публичные контракты. Имена в следующей таблице обозначают планируемые классы хоста.

| Каталог / класс | Вызовы и результат |
|---|---|
| `Billing/Infrastructure/Tariffler/EdufyAuthorityVerifier`, `EdufyCoverageEvidence` | Первый реализует AuthorityVerifier, проверяет actor/beneficiary/service и получает доказательства из Identity, School и Government через второй. Commerce подтверждает согласие/договор. Адаптер собирает список отдельных голов и связанных с действием доказательств A2 либо возвращает deny/unavailable. Отзыв у одного взрослого сохраняет права другого. Порт текущего родства требует сохранения доказательства в момент допуска. |
| `AiCore/Infrastructure/Metering/ProviderUsageNormalizer`, `InvocationSettlement` | Нормализатор выбирает профиль provider/API/модели и различает финальную квитанцию и оценку. InvocationSettlement перед внешним вызовом связывает work/attempt с dispatch fence в долговечном журнале источника. После вызова читает квитанцию, публикует UsageFact, unknown либо доказанный no-effect. Идентичный retry транспорта сохраняет attempt и digest. |
| `Billing/Application/Tariffler/EntitlementBridge, OperationOwnerRouter, ShadowComparison` | EntitlementBridge воспроизводит отдельные доменный и wire-пути. OperationOwnerRouter закрепляет владельца при первом намерении и по сохранённой записи маршрутизирует status/capture/release/correct/refund. ShadowComparison сопоставляет обе квитанции на одном watermark и записывает причину расхождения. |
| `Billing/Application/Tariffler/FundedGrantSchedule` | Принимает подтверждение funding с ключом, сохраняет расписание/работы D7 по GrantSchedule. В срок выбирает версию условий, посылает issueGrant, сохраняет квитанцию. При отмене сохраняет дату, останавливает будущие работы, планирует voidGrant для уже выданных партий и повторяет недоставленные команды. |
| `Billing/Application/Tariffler/AcceptedWork` | По авторизованному заказу и акту создаёт идемпотентное основание для `tutor.seconds@v1` либо для fixed-компонента. Возвращает ID основания. Использует outbox заказа Commerce с той же дисциплиной повтора, независимо от наличия quotas. |
| `Billing/Infrastructure/Billium/QualifiedBillingRoute, BillableRelay, DeliveryStore` | QualifiedBillingRoute возвращает подтверждённую комбинацию версии спецификации, метрики, единицы и цены по договору. Relay регулярно обходит все страницы listWindows с начала. В каждом окне дочитывает readAfter от собственного курсора. DeliveryStore в одной TX сохраняет заготовки на все позиции и курсор. Перед сетью Relay проверяет ACK предшественника той же lineKey, у DeliveryStore берёт lease на destination/line/revision, сохраняет wire bytes/digest и вызывает внешний API после commit. Store сравнивает идентичность/исход квитанции, делает ack, backoff или quarantine, даёт SealWindow состояние доставки. |
| `Billing/Infrastructure/Billium/OriginalMappingStore, V1UsageAttribution, V2UsageAttribution` | Store загружает неизменяемую привязку по sourceRef и сверяет её с первой ревизией, caller, metric и периодом. Раздельные PHP-адаптеры используют это же чтение. V1UsageAttribution реализует `UsageFactV1Attribution::resolve(Caller,UsageFact) → ?UsageFactV1Inputs` с полным value/grouping/billableStream/sourceDigest/correctionRef. V2UsageAttribution реализует `UsageAttribution::resolve(Caller,UsageFactV2) → ?AttributionSnapshot` для embedded v2. При недоступном доказательстве оба возвращают отказ через свой порт. [SPI v1](../../../billium/packages/core/modules/usage/src/Contracts/UsageFactV1Attribution.php) · [SPI v2](../../../billium/packages/core/modules/usage/src/Contracts/UsageAttribution.php) |
| `Billing/Infrastructure/Billium/WindowPublisher, PeriodBilling` | WindowPublisher при обходе получает недостающие поколения от последнего ACK до опубликованного, по порядку и с проверкой prior_digest. Назначает каждому неизменяемый evidenceSeq. WindowPublisher превращает манифест в проверяемое свидетельство полноты и через доверенный сервер вызывает SourceCompletenessIntake. PeriodBilling получает receipt, заказывает freeze/rating/booking либо prepare/apply денежной коррекции Billium. Ключи привязаны к исходному периоду и frontier. Возвращает ID агрегата, rated basis и денежной квитанции хосту. |
| `Billing/Infrastructure/Tariffler/CutoverJournal` | Держит cutover_epoch, позицию backfill, сопоставление ID, журнал команд и привязку к владельцу, проверяет, куда уже ушла операция. Восстановление воспроизводит команды с последней подтверждённой позиции и сверяет результаты перед сменой маршрута. |

**Контекст тестов.** FrozenClock управляет границами календаря и lease, Barrier сводит два процесса на разных PG-соединениях перед попыткой удержания, FakeAuthority позволяет отозвать одно полномочие между решением и dispatch. ScenarioFixtures поставляет обычные массивы/DTO ядра, ожидаемые факты и ссылки на исходный договор. Фикстуры расширений подключает профильный consumer через установленный provider. В testkit отсутствуют безусловные импорты типов quotas и sponsorship. Профильный consumer подключает только установленные дополнения. Внешний измеритель проходит тот же SPI и повтор старого резерва при обновлении.

### Три пути вызова

```mermaid
sequenceDiagram
    participant H as Edufy
    participant C as DecideAccess
    participant S as DelegatedCoverage
    participant Q as ReserveUsage / SettleUsage
    participant P as AiCore
    participant B as Billium
    H->>C: S1 · actor, subject, context, feature, effectiveAt
    C-->>H: Версия назначения и решение
    H->>Q: S6 · ключ, доказательство, предел
    Q->>C: Проверить условия под policy fence
    C->>S: Кандидаты договоров в этом контексте
    S-->>C: includedFunding и overageFunding
    C-->>Q: Выбранный маршрут
    Q-->>H: Резерв и удержанные части после commit
    H->>P: Одна разрешённая попытка после authorizeDispatch
    P->>Q: Подтверждённый факт B на 500
    Q-->>H: Аллокация 200/300 и BillableLine в одной TX
    H->>B: Релей · исходная строка, rev1, 300
    B-->>H: Квитанция приёма
    H->>B: Полнота, freeze и booking исходного периода
    P->>Q: S7 · замена B на 450 с предшественником
    H->>B: Та же строка, rev2, 250 и новый frontier
    B-->>H: Коррекция исходного основания M1
```

Для S1 composition root использует только core. Для S6 школьный клиент видит свой результат, а relay, WindowPublisher и PeriodBilling исполняются доверенными сервисами продавца. Для S7 путь начинает коллектор с прежним ключом операции. Договоры нынешнего спонсора нужны для новых допусков.
