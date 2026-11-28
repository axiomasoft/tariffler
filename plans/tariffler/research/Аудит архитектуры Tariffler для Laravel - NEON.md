# **Технический аудит и спецификация доработки архитектуры Tariffler (для агента Codex)**

* **Назначение документа:** машиночитаемый технический аудит предварительного архитектурного плана Tariffler и нормативная спецификация поправок для доработки плана агентом Codex. Реализация кода, миграций и запуск тестов — отдельный последующий этап.  
* **Целевой стек:** PHP ^8.4 (совместимость с 8.5), Laravel ^13.0, PostgreSQL 16+ (оптимально 18+ для WITHOUT OVERLAPS)1.  
* **Монорепозиторий:** axiomasoft/tariffler-monorepo (packages/tariffler, packages/tariffler-sponsorship, packages/tariffler-quotas, packages/tariffler-testkit) — **данные владельца**.  
* **Маркировка достоверности:**  
  * \[OWNER\] — **данные владельца** (закрытые проекты CHATOM 90f17f453c8a, Edufy a2d9cf7440ce, а также описание недоступных при аудите файлов axiomasoft/\*).  
  * \[ASSUMPTION\] — **предположение**, которое Codex обязан проверить по локальным копиям репозиториев на шаге 0 (раздел 10).

## **0\. Главный вывод: кто считает токены и что получает Billium**

> 1. **AI Gateway / обёртка провайдера в приложении** (например, поверх официального Laravel AI SDK laravel/ai5) выполняет первичный подсчёт и нормализацию **непересекающихся** счётчиков токенов (input\_uncached, input\_cache\_read, input\_cache\_write, output\_text, output\_reasoning), сохраняет сырую квитанцию и provider\_request\_id, маркирует финализацию стрима (usage\_finality), ведёт внутреннюю себестоимость (COGS) и сверяется с Admin Usage/Cost API провайдеров5.  
> 2. **Tariffler** (axiomasoft/tariffler \+ tariffler-sponsorship \+ tariffler-quotas) не вызывает LLM, не хранит прайс-листы поставщиков и не выпускает денежные счета. Его зона ответственности в центральной (landlord) БД PostgreSQL:  
   * проверка коммерческого права на функцию в явном контексте (usage\_context) и делегирование проверки полномочий актора в приложение через SPI AuthorityVerifier;  
   * раздельное определение источника включённой квоты (included\_funding) и плательщика превышения (overage\_funding);  
   * атомарное двухфазное резервирование и списание единиц из пулов/сублимитов/грантов;  
   * раскладка подтверждённого факта на included, billable\_overage (строго \<= overage\_cap\_units) и disputed с заморозкой origin\_contract\_id, origin\_payer\_id и origin\_pricing\_version\_ref;  
   * запись платной части и корректировок в транзакционный Outbox с контролем последовательности и готовности окна9.  
> 3. **Billium** получает **единственный поток normalized\_net\_billable** — детализированные идемпотентные события чистого платного превышения (плюс pay-as-you-go и прямые внетарифные заказы уровня S10) и знаковые корректировки с привязкой к исходному плательщику, договору и версии цены, а также манифест готовности окна window\_ready11. Передача сырого gross\_usage в Billium для квотируемых и спонсируемых тарифов **запрещена**: она создаёт второй источник правды по остаткам и гарантирует рассинхронизацию счетов и лимитов14.

**Границы проверки (обязательно учесть Codex на шаге 0).** Все семь публичных ссылок на репозитории axiomasoft/packman, axiomasoft/azguard, axiomasoft/tenant и axiomasoft/billium (docs/requirements.md, defs.json, upgrade-map.json) возвращали ошибку недоступности во время аудита15. Описания их контрактов опираются на \[OWNER\] и \[ASSUMPTION\] и подлежат верификации по локальным checkout-копиям до финализации ADR.

Фрагмент кода  
flowchart LR  
  subgraph APP\["Приложение (Edufy / AI Gateway)"\]  
    REQ\["Входящий запрос\<br/\>(actor, beneficiary, context)"\]  
    AUTH\["AuthorityVerifier\<br/\>(Identity / School / Government / AzGuard)"\]  
    GW\["AI Gateway / laravel/ai\<br/\>(нормализация токенов, COGS, Admin API сверка)"\]  
    ORDER\["Off-plan Order Service\<br/\>(S10: консультации, отчёты)"\]  
    ADAPT\["Billium Adapter\<br/\>(Outbox Relay \+ Window Gate)"\]  
  end

  subgraph TARIFFLER\["Tariffler на центральной БД PostgreSQL (landlord)"\]  
    CORE\["axiomasoft/tariffler\<br/\>(Families, Features, PlanVersions, Assignments)"\]  
    SPON\["tariffler-sponsorship\<br/\>(CoverageLinks, Local Deny, Included/Overage Split)"\]  
    QUOTA\["tariffler-quotas\<br/\>(Pools, Sublimits, Grants, Reservations, Ledger)"\]  
    OUTBOX\["tariffler\_billing\_outbox\<br/\>(partition\_seq \+ idempotency\_key)"\]  
  end

  subgraph BILLING\["Billium"\]  
    INBOX\["Transactional Inbox\<br/\>(usage.fact.v2 / idempotency \+ fingerprint)"\]  
    RATING\["Rating & Invoicing\<br/\>(цены, налоги, округление на строке, корректировки)"\]  
  end

  REQ \--\> SPON  
  SPON \--\> AUTH  
  SPON \--\> CORE  
  SPON \--\>\|"CoverageDecision"\| QUOTA  
  QUOTA \--\>\|"1. Reserve (FOR UPDATE)"\| GW  
  GW \--\>\|"2. Commit (disjoint tokens \+ finality)"\| QUOTA  
  QUOTA \--\>\|"3. Atomic write: included / billable\_overage / disputed"\| OUTBOX  
  OUTBOX \--\>\|"FOR UPDATE SKIP LOCKED"\| ADAPT  
  ADAPT \--\>\|"normalized\_net\_billable \+ signed adjustments \+ window\_ready"\| INBOX  
  ORDER \--\>\|"direct off-plan facts (S10)"\| INBOX  
  INBOX \--\> RATING

## **1\. Реестр архитектурных решений (Decision Register для Codex)**

Каждая строка является обязательной директивой к изменению, уточнению или сохранению предварительного плана.

| ID | Направление | Решение | Конкретная поправка | Адресат | Основание | Критерий будущей проверки |
| :---- | :---- | :---- | :---- | :---- | :---- | :---- |
| ARC-01 | Границы системы | **уточнить** | Закрепить трёхзвенную границу: AI Gateway нормализует токены; Tariffler управляет правами, резервами, квотами и 3-сторонним сплитом; Billium тарифицирует только normalized\_net\_billable и ведёт денежные документы. | План Tariffler, Edufy Adapter | Единый источник правды по балансу предотвращает расхождение лимитов и счетов14; \[OWNER\] (Edufy, Billium). | В спецификации нет пересчёта остатков квот в Billium и денежной тарификации в Tariffler; тесты S6-S8 проходят сквозным контуром. |
| ARC-02 | Границы системы | **изменить** | Запретить динамическое наследование функций от шаблона в рантайме: наследование работает только при сборке draft, а при publish фиксируется неизменяемый снимок plan\_version с content\_hash. | axiomasoft/tariffler | Защита действующих подписок от скрытого изменения условий по модели снимков Laravel Subby22 и версионированных каталогов Kill Bill23. | Сценарий S1: публикация v2 не меняет условия действующего назначения на v1 при повторных чтениях и ретроспективном аудите. |
| ANA-01 | Аналоги и лицензии | **уточнить** | Исключить перенос кода из getlago/lago и lago-api из\-за лицензии AGPLv3; заимствовать только паттерны. Для MIT и Apache-2.0 (Kill Bill, OpenMeter, Subscriptionify, Subby, Pennant) применять чистую реализацию под PostgreSQL. | План Tariffler, монорепозиторий | Лицензии первоисточников: Lago core — AGPLv324; OpenMeter и Kill Bill core — Apache-2.026; Subscriptionify, Subby, Pennant, laravelcm, Kaui — MIT30. | В composer.json и кодовой базе 0 AGPL-зависимостей и 0 заимствованного кода Lago. |
| ANA-02 | Аналоги | **изменить** | Отказаться от кодирования безлимита значением 0 (Subscriptionify) и от хранения тарифов/квот в laravel/pennant. Ввести 4-значный enum rule\_state (denied, enabled, limited, unlimited) в таблицах Tariffler. | axiomasoft/tariffler | В Subscriptionify value: 0 означает безлимит32, что ломает нулевую квоту; Pennant «липко» кэширует флаги в таблице features без учёта сроков и остатков35. | Unit- и SQL-тесты различают отсутствие строки, denied, limited(0), limited(N \> 0\) и unlimited. |
| PKG-01 | Пакеты и стек | **сохранить** | Сохранить 4-пакетную структуру монорепозитория (tariffler, tariffler-sponsorship, tariffler-quotas, tariffler-testkit), адаптер Billium в приложении на старте и целевой стек PHP ^8.4 / Laravel ^13.0 при строгом DAG зависимостей в ядро. | Монорепозиторий | Политика релизов Laravel 13 (вышел 17.03.2026, PHP 8.3-8.5, безопасность до 17.03.2028)1; поддержка PHP 8.4/8.52; BcMath\\Number и асимметричная видимость в PHP 8.438. | composer validate подтверждает 0 ссылок из ядра на расширения, Filament и Billium; S1 проходит при установке одного ядра. |
| PKG-02 | Пакеты и релизы | **уточнить** | Закрепить lockstep-релизы монорепозитория на 0.x-1.x со split-зеркалами (splitsh-lite); самостоятельные релизы разрешить только для внешних адаптеров (tariffler-filament, tariffler-billium) после стабилизации SPI ядра (v1.0). | Монорепозиторий, CI/CD | Практика PHP-монорепозиториев (splitsh-lite)40; \[OWNER\] (Packman, CHATOM); \[ASSUMPTION\] — сверить с локальным axiomasoft/packman16. | Все пакеты tariffler\* тегируются синхронно с self.version; раздельная установка пакетов воспроизводится в CI. |
| PKG-03 | Обновление расширений | **изменить** | Фиксировать в каждой открытой резервации coverage\_snapshot, policy\_version и extension\_schema\_version; проводить миграции расширений строго по схеме Expand-Migrate-Contract без деструктивных правок журнала. | tariffler-quotas, tariffler-sponsorship | Дисциплина безопасной эволюции схем и API Expand-Migrate-Contract41; самодостаточные снимки для незакрытых резервов. | Интеграционный тест открывает резерв на схеме v1, накатывает миграцию v2 и корректно завершает commit/release. |
| COV-01 | Покрытие и контекст | **изменить** | Сделать usage\_context обязательным для контекстно-зависимых функций (requires\_context \= true) с fail-closed отказом DENIED: CONTEXT\_REQUIRED при его отсутствии, без эвристического выбора пула. | axiomasoft/tariffler, tariffler-sponsorship | Исключает списание бюджета министерства на домашние занятия и бюджета семьи на школьные уроки. | Сценарий S5: запрос без контекста возвращает CONTEXT\_REQUIRED и 0 списаний. |
| COV-02 | Покрытие и полномочия | **уточнить** | Отделить проверку полномочий актора (Identity/School/Government/AzGuard) через SPI AuthorityVerifier от коммерческого права. Локальный DENY всегда побеждает спонсорство; ничья приоритетов даёт fail-closed AMBIGUOUS\_COVERAGE. | tariffler-sponsorship, Edufy | Разграничение пользовательских разрешений и продуктовых прав42; \[OWNER\] (Edufy, AzGuard); \[ASSUMPTION\] — сверить с axiomasoft/azguard20. | Сценарий S2 (отозванный взрослый получает AUTHORITY\_REVOKED) и тест равных приоритетов (отказ вместо случайного ORDER BY id). |
| COV-03 | Покрытие (сплит) | **изменить** | Разделить в CoverageDecision два независимых слота: included\_funding (пул, сублимит, договор) и overage\_funding (плательщик превышения, согласие, потолок, договор). | tariffler-sponsorship, tariffler-quotas | Однородительское дерево счетов (Kill Bill HA)43 не выражает S4, где включённую квоту даёт министерство, а превышение оплачивает школа. | Сценарии S4 и S6: включённая часть списывается из пула министерства, превышение до потолка относится на согласованного плательщика. |
| COV-04 | Мультитенантность (multi-DB) | **изменить** | Разместить все таблицы каталога, спонсорства, пулов, резервов, журнала и outbox в центральной (landlord) БД PostgreSQL на явном соединении config('tariffler.connection'); передавать контекст в очереди через DTO \+ Laravel Context. | tariffler-quotas, tariffler-sponsorship, Edufy | В multi-DB SaaS глобальные планы, пулы и биллинг размещаются в landlord БД44; перенос контекста в очереди через Context::dehydrating/hydrated46; \[ASSUMPTION\] — сверить с axiomasoft/tenant19. | Конкурентный тест из контекстов двух изолированных БД школ A и B атомарно делит общий пул без утечки данных между школами. |
| STR-01 | Хранение и правила | **изменить** | Применить гибридную таблицу tariffler\_plan\_version\_rules: типизированные колонки (rule\_state, limit\_units, reset\_policy, overage\_policy) с SQL CHECK плюс версионированный jsonb (config\_schema\_version) только для параметров плагинов. | axiomasoft/tariffler | SQL CHECK защищает базовые инварианты на уровне БД, а компактный jsonb сохраняет расширяемость без раздувания блокировок47. | Миграция отвергает rule\_state='unlimited' с числом в limit\_units и rule\_state='limited' с NULL. |
| STR-02 | Хранение и журнал | **сохранить** | Сохранить двухфазный резерв и append-only журнал (tariffler\_ledger\_entries) в паре с транзакционной проекцией остатков в tariffler\_pools/sublimits/grants под SELECT ... FOR UPDATE в каноническом порядке pool \-\> sublimit \-\> grants(ORDER BY priority, expires\_at NULLS LAST, created\_at, id). | tariffler-quotas | Исключает дрейф баланса и гонку овердрафта9; канонический порядок блокировок предотвращает deadlock50. | Конкурентный тест (100+ параллельных резервов на PostgreSQL) и replay-сверка журнала дают 0 расхождений и 0 deadlock. |
| STR-03 | Хранение (PostgreSQL) | **уточнить** | Зафиксировать требования к PostgreSQL (16+, для WITHOUT OVERLAPS — 18+): tstzrange \+ btree\_gist \+ EXCLUDE USING GIST, UNIQUE NULLS NOT DISTINCT (нативно в Laravel 12/13), частичные уникальные индексы, SKIP LOCKED, pg\_advisory\_xact\_lock, триггеры неизменяемости журнала. | axiomasoft/tariffler, tariffler-quotas, tariffler-testkit | Возможности PostgreSQL: btree\_gist и EXCLUDE USING GIST51, WITHOUT OVERLAPS в PG 18+3, NULLS NOT DISTINCT47, SKIP LOCKED12, pg\_advisory\_xact\_lock50. | Контрактный набор tariffler-testkit на реальном PostgreSQL проверяет запрет пересекающихся интервалов и неизменяемость журнала на уровне SQL. |
| STR-04 | Хранение (пулы S3) | **уточнить** | Поддержать оба варианта S3 одним движком: tariffler\_pools (выделенный объём школы) \+ опциональная tariffler\_pool\_sublimits (подлимит школы внутри общего пула министерства). | tariffler-quotas | Единый порядок блокировок (pool \-\> sublimit \-\> grants) обслуживает оба режима без ветвления расчётного ядра. | Тесты S3 проверяют общий пул с сублимитом и выделенные пулы на одном коде tariffler-quotas. |
| MTR-01 | Учёт токенов | **изменить** | Ввести канонический DTO непересекающихся токенов (input\_uncached, input\_cache\_read, input\_cache\_write, output\_text, output\_reasoning) и usage\_finality (confirmed\_provider, estimated\_partial, pending\_reconciliation). | AI Gateway, tariffler-quotas | OpenAI и Gemini включают кеш в prompt\_tokens55, Anthropic — исключает58, laravel/ai v1.x включает кеш в inputTokens59; оборванный стрим не присылает usage6. | Сценарий S8: 600 входных (100 кеш) \+ 200 выходных сохраняются как 500 \+ 100 \+ 200 \= 800; повтор квитанции игнорируется. |
| MTR-02 | Слои оценки | **уточнить** | Строго разделить 4 слоя: физические единицы, себестоимость провайдера (FinOps/COGS), продуктовые кредиты Edufy (BIGINT, 1 кредит \= 10 000 мин. ед.) и клиентскую цену в Billium; версионировать conversion\_rule\_version с расчётом через BcMath\\Number. | Edufy, tariffler-quotas, Billium | Разные жизненные циклы слоёв7; BcMath\\Number в PHP 8.438; \[OWNER\] (Edufy ai\_credits). | Изменение прайса LLM-провайдера не изменяет исторически списанные кредиты и выставленные счета. |
| MTR-03 | Аварийный перерасход | **сохранить** | Сохранить 3-сторонний сплит (included, billable\_overage \<= cap, disputed) и запрет постоплаты без согласия; учитывать скрытые retry/failover попытки в COGS (platform\_absorbed\_cost) без повторного списания с клиента. | tariffler-quotas, AI Gateway | Правило согласия \[OWNER\] (Edufy) и поведение ретраев/failover SDK5. | Тест: факт сверх reserved \+ cap уводит избыток в disputed, не увеличивая сумму в Billium; failover-попытка не удваивает списание с клиента. |
| MTR-04 | Места, байты, работы | **изменить** | Для мест ввести limit\_slot (обратимые слоты без периодического сброса); для файлов — ступенчатую интеграцию byte-seconds с явным режимом (time\_weighted\_avg / peak\_max / period\_end\_latest) и базой (GiB vs GB); для S10 — внетарифный заказ напрямую в Billium. | tariffler-quotas, Edufy Order Service | Суммирование снимков хранилища искажает счёт64; места требуют возврата слотов66; S10 не является квотой тарифа. | Сценарии S10 (2 700 second \+ 1 event) и S11 (конкурентное 50-е место \+ точная интеграция 15 GiB-month). |
| BIL-01 | Интеграция Billium | **изменить** | Передавать в Billium детализированный поток normalized\_net\_billable через транзакционный Outbox в PostgreSQL плюс манифест готовности окна window\_ready, отказавшись от сводного месячного отчёта и от gross\_usage. | Edufy Billium Adapter, tariffler-quotas | Outbox устраняет потерю и дублирование состояния при сбоях11; единый поток предотвращает двойное начисление (\[OWNER\]: Billium). | Сценарии S6, S7, S12: сбой доставки не теряет факт, повтор идемпотентен, пробел partition\_seq блокирует выпуск счёта. |
| BIL-02 | Контракт Billium | **изменить** | Аддитивно добавить token (и при выставлении счетов в кредитах — credit) в defs.json Billium для нормализованных фактов, метрик и цен; открыть usage.fact.v2 по HTTP; поддержать знаковые корректировки с origin\_\* без 24ч лимита и округление на строке счёта. | axiomasoft/billium | \[OWNER\] о несовпадении единиц v1 (token) и v2/цен (call, seat, byte, member, second, event); дробный кейс 253 токена \= 50.6 коп.68; \[ASSUMPTION\] — сверить с defs.json и upgrade-map.json15. | Старые v1-клиенты работают без изменений; S7 выпускает корректировку \-10 коп. на исходного плательщика и цену. |
| BIL-03 | Идемпотентность S12 | **уточнить** | Ввести единый контракт идемпотентности на границах Tariffler и Billium: idempotency\_key \+ SHA-256 request\_fingerprint (200 replay \+ Idempotent-Replayed: true, 409 \+ Retry-After в полёте, 422 при конфликте тела) и гейт window\_ready. | tariffler-quotas, axiomasoft/billium | Семантика IETF Idempotency-Key и Stripe69; защита от тихого искажения биллинга при ошибке клиента. | Сценарий S12: повтор после потери ответа отдаёт исходный результат; иной payload с тем же ключом отвергается с 422\. |
| EDU-01 | Переход Edufy | **уточнить** | Провести переход в 4 фазы: backfill \+ сверка на watermark \-\> Фаза 1 теневой режим прав/квот \-\> Фаза 2 переключение прав/квот при legacy деньгах \-\> Фаза 3 теневой Billium (\>= 1 полный биллинговый месяц) \-\> Фаза 4 волновое переключение денег. | Edufy, Billium Adapter | Разделение рисков доступа и финансов; практика parallel run и сверки на общей отметке (watermark)41. | 100% исторических остатков и теневых прогонов сходятся по каждой записи без расхождений. |
| EDU-02 | Стоп-критерии и видимость | **уточнить** | Утвердить нулевой допуск по стоп-критериям (ошибочный доступ, несогласованная постоплата, неверный плательщик, расхождение \> 0 мин. ед. или \> 0 коп. по записям) и строгую матрицу видимости между семьёй, школой и министерством. | Edufy, tariffler-sponsorship | Сверка только по итогам скрывает взаимно гасящиеся ошибки72; требования приватности данных детей и бюджетов. | Тесты видимости подтверждают 0 утечек домашних занятий в школу и чужих школ в пул министерства. |

## **2\. Аудит аналогов, границы применимости и лицензионные ограничения**

Анализ шести промышленных ориентиров фиксирует ключевое ограничение рынка: готовые Laravel-пакеты обслуживают только модель «один субъект \- один план \- один счётчик», а внешние биллинговые движки (OpenMeter, Kill Bill, Stripe Billing, Lago) не закрывают одновременно синхронный жёсткий резерв в request-path и расщепление источника включённой квоты и плательщика превышения (S4, S6). В частности, документация Lago прямо фиксирует, что синхронная авторизация жёсткого лимита до начала работы обязана выполняться на стороне приложения или шлюза73.

| Аналог и лицензия | Связка планов, функций и учёта | Что гарантирует первоисточник | Граница применимости и сценарий отказа | Решение по переносу в Tariffler |
| :---- | :---- | :---- | :---- | :---- |
| **Subscriptionify** (revoltify/subscriptionify), **MIT**32 | 6 таблиц (plans, features, feature\_plan, subscriptions, feature\_usages, feature\_subscribable); 4 типа (Toggle, Consumable, Limit, Metered); прямые гранты аддитивны к квоте плана, но переопределяют unit\_price и reset\_period32. | Разведение Consumable (сброс по циклу) и Limit (возврат слотов release()); без HasFunds превышение бросает FeatureException (жёсткий потолок)32. | **Отказ на S1, S4, S6, S7:** value: 0 трактуется как безлимит (невозможно отличить от нулевой квоты)32; нет неизменяемых версий плана; один субъект \= плательщик; нет 2-фазного резерва и disputed. | **Перенести паттерн:** таксономию Toggle/Consumable/Limit/Metered с release(). **Отбросить:** перегрузку 0 \= unlimited. |
| **Laravel Subscriptions** (rinvex — заброшен76; laravelcm, **MIT**31; Crumbls77) и **Laravel Subby** (bpuig/laravel-subby, **MIT**22) | 4 модели (Plan, Feature, Subscription, Usage), строковое value и мутируемый счётчик recordFeatureUsage76. В Subby подписка копирует строки плана в PlanSubscriptionFeature и поддерживает отложенные смены плана22. | В Subby правка плана не меняет действующие подписки до явной синхронизации22; в Crumbls функции вынесены в отдельную сущность через pivot77. | **Отказ на S6-S9:** в laravelcm вызов renew() и смена цикла очищают историю расхода78; нет append-only журнала, конкурентного резерва и спонсорства; копирование всех правил на каждую подписку в Subby создаёт избыточность. | **Перенести паттерн:** неизменяемость условий действующего назначения — через FK на immutable plan\_version\_id, без дублирования строк. |
| **Laravel Pennant** (laravel/pennant), **MIT**33 | Резолвит флаг по scope при первом чтении и сохраняет в таблицу features (database driver); держит кэш на HTTP-запрос; поддерживает FeatureScopeable и Feature::useMorphMap()35. | Консистентность в пределах запроса; отвязка scope от FQCN через morph map; перехват before в памяти35. | **Отказ на S1, S5, S6:** «липкое» хранение значения не пересчитывает право при истечении срока договора, смене контекста или обнулении квоты без ручного forget()/pennant:purge35. | **Перенести паттерн:** Relation::enforceMorphMap() для полиморфных ссылок. **Запретить:** использование Pennant как хранилища тарифов или квот. |
| **OpenMeter** (openmeterio/openmeter), **Apache-2.0**26 | CloudEvents с дедупликацией (source, id) (окно 32 дня)81; Metered Entitlements \+ Grants (priority 0-255, expiresAt, void(), rollover, recurrence, burnDownHistory)82; 6 агрегаций (SUM, COUNT, UNIQUE\_COUNT, LATEST, MIN, MAX)83. | Детерминированный burn-down: priority ASC \-\> ближайший expiresAt \-\> ранний createdAt; формула rollover при сбросе82. | **Отказ на S6, S9, S11:** Edge Access (\~25 мс) **eventually consistent** с лагом в несколько секунд, поэтому всплеск параллельных запросов пробивает квоту14; округление меток до минуты (floor) запрещает два сброса или грант+сброс в одну минуту82; релизы в статусе beta, тяжёлая инфраструктура Kafka/ClickHouse27. | **Перенести паттерн:** детерминированный burn-down, void() и формулу rollover, но в синхронном PostgreSQL без минутного округления. |
| **Kill Bill** (killbill/killbill — **Apache-2.0**28; Kaui killbill-admin-ui — **MIT**34) | Версионированный каталог; раздельные даты entitlement и billing; Hierarchical Accounts (parentAccountId, isPaymentDelegatedToParent) со сводным дневным счётом родителя; неизменяемые счета с корректировками ITEM\_ADJ/CREDIT\_ADJ23. | При un-parenting/re-parenting ответственность за прошлые неоплаченные счета остаётся на исходном родителе43; COMMITTED счёт неизменяем23. | **Отказ на S4, S5, S6:** однородительское дерево не разделяет источник квоты и плательщика превышения; одна просрочка родителя переводит в dunning всех детей даже без их строк в счёте43; иерархия в статусе Beta23. | **Перенести паттерн:** заморозку исходного плательщика и цены для ретрокоррекций (S7) и неизменяемость закрытых финансовых документов. |
| **Stripe Billing** (Meters, Credit Grants, Entitlements), **проприетарный SaaS** | Meters (sum, count, last), identifier dedup \>= 24 ч, timestamp от \-35 дней до \+5 мин87; Credit Grants строго денежные (monetary, приоритет 0-100, только metered цены)90; булевы Entitlements91. | Строгая идемпотентность (Idempotency-Key \+ проверка параметров)69; отделение прав продукта от платёжных измерителей87. | **Отказ на S6, S7:** MeterEventAdjustment отменяет только 1 событие и строго в пределах **24 часов** (отмена диапазона не поддерживается)92; агрегация асинхронна93; Credit Grants не поддерживают натуральные токены90; webhook прав ограничен 10 элементами91. | **Перенести паттерн:** контракт Idempotency-Key \+ request\_fingerprint (409 в полёте, 422 при конфликте тела). **Отбросить:** 24-часовое окно корректировок. |
| **Lago** (getlago/lago, lago-api — **AGPLv3**; CLI/SDK/MCP — MIT)24 | События с transaction\_id \-\> 6 агрегаций (включая WEIGHTED SUM и COUNT UNIQUE с add/remove); Prepaid Wallets (приоритет 1-50, balance и ongoing\_balance, ограничение по метрикам)95. | Модель WEIGHTED SUM для повременного хранения95; разведение закрытого и оперативного баланса98; детерминированный transaction\_id96. | **Отказ на S6, S12:** ongoing\_balance **не является жёстким лимитом** — конкурентные запросы уводят кошелёк в минус73; на ClickHouse повтор без timestamp удваивает счёт, а суммы переполняются выше 1.70e1296; **AGPLv3 запрещает копирование кода**24. | **Перенести только концепции (clean-room):** WEIGHTED\_SUM для S11 и детерминированный шаблон transaction\_id. Перенос кода запрещён. |

### **Формула rollover, переносимая из OpenMeter в синхронный движок Tariffler**

При периодическом сбросе гранта с параметрами переноса остатка (rollover\_min, rollover\_max) новый остаток вычисляется детерминированно без минутного округления82:  
![][image1]  
где ![][image2] — остаток гранта перед сбросом, ![][image3] — гарантированный минимум после сброса (rollover\_min), ![][image4] — потолок переноса (rollover\_max). При ![][image5] грант автоматически пополняется ровно до уровня ![][image6] на границе каждого периода82.

## **3\. Архитектура пакетов, PHP 8.4/8.5 SPI-контракты и политика обновлений**

### **3.1. Структура монорепозитория, граф зависимостей и целевой стек**

Разбиение axiomasoft/tariffler-monorepo на четыре пакета (\[OWNER\]) соответствует проверенной модели CHATOM (90f17f453c8a, раздельная установка ядра и расширений вроде poll со своими миграциями, сервис-провайдером и вкладом в панель — \[OWNER\]). Монолитная альтернатива (один пакет со всеми таблицами квот и спонсорства) нарушает требование минимальности для S1 (электронный журнал) и привязывает простое приложение к таблицам грантов, outbox и PostgreSQL-расширениям.  
Целевой стек: **Laravel ^13.0** (вышел 17.03.2026, PHP 8.3-8.5, багфиксы до Q3 2027, безопасность до 17.03.20281) и **PHP ^8.4** (безопасность PHP 8.4 до 31.12.2028, PHP 8.5 до 31.12.2029; ожидаемый в Q1 2027 Laravel 14 потребует PHP 8.4+2). Минимальный порог PHP 8.4 даёт нативный BcMath\\Number с RoundingMode для точной арифметики без float38 и асимметричную видимость (public private(set)) для DTO39; на PHP 8.5 дополнительно доступны clone(\$dto, \[...\]) и \#\[\\NoDiscard\] на методах резервирования/проверки102.

Фрагмент кода  
graph TD  
  CORE\["axiomasoft/tariffler\<br/\>(Core: Catalog, PlanVersions, Assignments, SPI)"\]  
  SPON\["axiomasoft/tariffler-sponsorship\<br/\>(CoverageLinks, Local Deny, Split Funding)"\]  
  QUOTA\["axiomasoft/tariffler-quotas\<br/\>(Pools, Sublimits, Grants, Reservations, Ledger, Outbox)"\]  
  TEST\["axiomasoft/tariffler-testkit\<br/\>(require-dev: Clock, PG Concurrency Harness, S1-S12)"\]  
  FIL\["axiomasoft/tariffler-filament\<br/\>(будущий независимый пакет под Filament 5)"\]  
  APP\_ADAPT\["App::Edufy Billium Adapter\<br/\>(в приложении до стабилизации Billium v2)"\]

  SPON \--\> CORE  
  QUOTA \--\> CORE  
  TEST \--\> CORE  
  TEST \-.-\>\|"suggest"\| SPON  
  TEST \-.-\>\|"suggest"\| QUOTA  
  FIL \--\> CORE  
  FIL \-.-\>\|"optional panels"\| SPON  
  FIL \-.-\>\|"optional panels"\| QUOTA  
  APP\_ADAPT \--\> QUOTA  
  APP\_ADAPT \--\> SPON

| Пакет | Зависимости Composer | Ответственность и жёсткие границы |
| :---- | :---- | :---- |
| axiomasoft/tariffler | php: ^8.4, illuminate/support, database, contracts: ^13.0 | Семейства, каталог функций, неизменяемые plan\_versions, назначения (valid\_range, context), локальные оверрайды, реестр плагинов и SPI-контракты. **0 зависимостей** от квот, спонсорства, Billium и Filament. |
| axiomasoft/tariffler-sponsorship | axiomasoft/tariffler | Таблица tariffler\_coverage\_links, 5-шаговый CoverageResolver, раздельная сборка included\_funding и overage\_funding, интеграция с AuthorityVerifier. **Не зависит** от tariffler-quotas. |
| axiomasoft/tariffler-quotas | axiomasoft/tariffler | Пулы, сублимиты, гранты, 2-фазный резерв, append-only журнал, 3-сторонний сплит, limit\_slot, byte-seconds, outbox и гейт window\_ready. Работает с абстрактными ID из CoverageDecision, **не зависит** от tariffler-sponsorship. |
| axiomasoft/tariffler-testkit (require-dev) | axiomasoft/tariffler (suggest на sponsorship, quotas) | Управляемые часы, многопоточный PostgreSQL-харнес, контрактные тесты плагинов и исполняемый набор S1-S12. |
| App\\Billing\\BilliumAdapter (позже axiomasoft/tariffler-billium) | tariffler-quotas \+ Billium API | Маппинг outbox в normalized\_net\_billable, знаковые корректировки и window\_ready. Живёт в приложении до утверждения token и HTTP v2 в Billium. |
| Будущий axiomasoft/tariffler-filament | tariffler \+ Filament 5104 | Админ-экраны и регистрация вкладок расширений через единый \-\>plugin(...) по образцу CHATOM (poll, \[OWNER\]). |

### **3.2. Базовые SPI-контракты ядра (PHP 8.4/8.5)**

Ниже приведён минимальный набор контрактов ядра axiomasoft/tariffler, который исключает циклические зависимости между пакетами и позволяет подключать домены Edufy (Identity, School, Government, AzGuard) без проникновения прикладной логики в пакеты. Конкретное имя интерфейса реестра расширений (ExtensionPlugin) по \[ASSUMPTION\] требуется сверить с локальным axiomasoft/packman на шаге 017.

PHP  
\<?php

declare(strict\_types=1);

namespace AxiomaSoft\\Tariffler\\Contracts;

use BcMath\\Number;  
use DateTimeImmutable;

enum RuleState: string  
{  
    case Denied \= 'denied';  
    case Enabled \= 'enabled';  
    case Limited \= 'limited';  
    case Unlimited \= 'unlimited';  
}

enum MeteringMode: string  
{  
    case None \= 'none';  
    case Consumable \= 'consumable';  
    case LimitSlot \= 'limit\_slot';  
    case GaugeTimeWeighted \= 'gauge\_time\_weighted';  
    case MeteredPayg \= 'metered\_payg';  
}

enum UsageFinality: string  
{  
    case ConfirmedProvider \= 'confirmed\_provider';  
    case EstimatedPartial \= 'estimated\_partial';  
    case PendingReconciliation \= 'pending\_reconciliation';  
}

final readonly class SubjectRef  
{  
    public function \_\_construct(  
        public string \$type, // morph alias из Relation::enforceMorphMap()  
        public string \$id,  
    ) {}  
}

final readonly class RequestContext  
{  
    public function \_\_construct(  
        public SubjectRef \$beneficiary,  
        public SubjectRef \$actor,  
        public string \$featureKey,  
        public ?string \$usageContext, // например, 'school\_lesson' \| 'home\_study'  
        public DateTimeImmutable \$effectiveAt,  
        public ?string \$tenantId \= null,  
        public array \$attributes \= \[\],  
    ) {}  
}

final readonly class AuthorityResult  
{  
    public function \_\_construct(  
        public bool \$allowed,  
        public ?string \$denyCode \= null, // например, 'AUTHORITY\_REVOKED'  
        public array \$verifiedScopes \= \[\], // подтверждённые школы/семьи/юрисдикции на effectiveAt  
    ) {}  
}

interface AuthorityVerifier  
{  
    public function verify(RequestContext \$context): AuthorityResult;  
}

final readonly class IncludedFunding  
{  
    public function \_\_construct(  
        public string \$poolId,  
        public ?string \$sublimitId,  
        public SubjectRef \$sponsor,  
        public string \$contractRef,  
        public ?string \$planVersionId,  
    ) {}  
}

final readonly class OverageFunding  
{  
    public function \_\_construct(  
        public SubjectRef \$payer,  
        public string \$contractRef,  
        public string \$consentId,  
        public int \$capUnits, // 0 \=\> постоплата запрещена  
        public string \$pricingVersionRef,  
    ) {}  
}

final readonly class CoverageDecision  
{  
    public function \_\_construct(  
        public bool \$allowed,  
        public string \$reasonCode, // ALLOWED \| CONTEXT\_REQUIRED \| AUTHORITY\_REVOKED \| LOCAL\_BLOCK \| AMBIGUOUS\_COVERAGE \| NO\_RULE  
        public string \$policyVersion,  
        public ?RuleState \$ruleState \= null,  
        public ?int \$ruleLimitUnits \= null,  
        public ?IncludedFunding \$includedFunding \= null,  
        public ?OverageFunding \$overageFunding \= null,  
        public array \$explanationTrace \= \[\],  
    ) {}  
}

interface CoverageContributor  
{  
    public function priority(): int;  
    public function resolve(RequestContext \$context, AuthorityResult \$authority): ?CoverageDecision;  
}

final readonly class CanonicalTokenUsage  
{  
    public function \_\_construct(  
        public int \$inputUncached,  
        public int \$inputCacheRead,  
        public int \$inputCacheWrite,  
        public int \$outputText,  
        public int \$outputReasoning,  
        public UsageFinality \$finality,  
        public string \$provider,  
        public string \$model,  
        public ?string \$providerRequestId \= null,  
    ) {}

    public function totalDisjointTokens(): int  
    {  
        return \$this\-\>inputUncached  
            \+ \$this\-\>inputCacheRead  
            \+ \$this\-\>inputCacheWrite  
            \+ \$this\-\>outputText  
            \+ \$this\-\>outputReasoning;  
    }

    public function toMinimalCreditUnits(  
        Number \$uncachedWeight,  
        Number \$cacheReadWeight,  
        Number \$cacheWriteWeight,  
        Number \$outputWeight,  
        Number \$reasoningWeight,  
    ): int {  
        // Расчёт точной суммы через PHP 8.4 BcMath\\Number с явным правилом округления на уровне конвертера  
        \$sum \= \$uncachedWeight\-\>mul(\$this\-\>inputUncached)  
            \-\>add(\$cacheReadWeight\-\>mul(\$this\-\>inputCacheRead))  
            \-\>add(\$cacheWriteWeight\-\>mul(\$this\-\>inputCacheWrite))  
            \-\>add(\$outputWeight\-\>mul(\$this\-\>outputText))  
            \-\>add(\$reasoningWeight\-\>mul(\$this\-\>outputReasoning));

        return (int) \$sum\-\>round(0)-\>value;  
    }  
}

interface BillingSink  
{  
    /\*\* @return array{accepted: bool, replayed: bool, external\_ref: ?string} \*/  
    public function dispatchOutboxEvent(string \$idempotencyKey, string \$requestFingerprint, array \$payload): array;

    public function notifyWindowReady(string \$streamPartition, string \$periodKey, array \$manifest): void;  
}

### **3.3. Политика релизов, граница «данные / плагин / панель» и выживание открытых резервов**

> 1. **Релизы (lockstep vs независимые):** на версиях 0.x-1.x монорепозиторий выпускает tariffler, tariffler-sponsorship, tariffler-quotas и tariffler-testkit **единым lockstep-тегом** с автоматическим зеркалированием в read-only пакетные репозитории через splitsh-lite40 по образцу Packman (\[OWNER\]; \[ASSUMPTION\] — сверить workflow с axiomasoft/packman/docs/reference/installation.md16). Независимый цикл релизов оправдан только для внешних адаптеров (tariffler-filament, tariffler-billium), зависящих от графиков Filament и Billium, и только после заморозки SPI v1.0.  
> 2. **Разделение изменений:**  
   * **Данными:** новые семейства из известных типов функций, черновики и публикации версий тарифов, значения usage\_context, связи спонсорства, лимиты, сублимиты, потолки перелимита, расписания грантов, локальные блокировки.  
   * **Плагином (ServiceProvider \+ реестр расширений):** новый MeteringMode, адаптер AuthorityVerifier, новый BillingSink, вклад экранов в админ-панель.  
   * **Административной панелью:** только аудируемые операционные команды — публикация черновика, ручная выдача/аннулирование (void) гранта с reason, разбор disputed, просмотр ретроспективного объяснения explain(context, atDate, asOf), мониторинг shadow-diff и dead outbox-записей.  
> 3. **Сохранность старых назначений и открытых резервов при обновлении расширений:**  
   * Назначения всегда указывают на неизменяемую plan\_version\_id; JSON-конфигурации плагинов обязаны нести config\_schema\_version, а код обязан поддерживать чтение всех прошлых версий схемы, на которые есть активные назначения.  
   * Каждый открытый резерв при reserve() записывает самодостаточный неизменяемый coverage\_snapshot (included\_funding, overage\_funding, policy\_version, extension\_schema\_version). Методы commit(), release() и expire() используют данные снимка и не вызывают заново CoverageResolver.  
   * Эволюция БД идёт строго по **Expand-Migrate-Contract**41: релиз N+1 добавляет новые колонки (nullable или с default) и умеет закрывать резервы версии N; удаление устаревших колонок и обработчиков версии N разрешено не ранее релиза N+2 при COUNT(\*) \= 0 открытых резервов с extension\_schema\_version \<= N.

## **4\. Модель покрытия, конфликты приоритетов и multi-DB тенантность**

### **4.1. Детерминированный 5-шаговый алгоритм CoverageResolver**

Простая альтернатива — одно поле payer\_id на назначении или дерево аккаунтов в стиле Kill Bill HA43 — достаточна для S1, но структурно ломается на S4 (включённую квоту даёт министерство, превышение до потолка оплачивает школа) и S5 (два непересекающихся контекста одного ребёнка: школа и дом). Предварительный план верно разделяет право получателя, источник квоты и плательщика превышения, но требует формализованного fail-closed алгоритма разрешения конфликтов.

Фрагмент кода  
flowchart TD  
  START\["RequestContext\<br/\>(beneficiary, actor, feature, usage\_context, effective\_at)"\]  
  S1{"1. Feature requires\_context\<br/\>AND usage\_context IS NULL?"}  
  E1\["DENIED: CONTEXT\_REQUIRED\<br/\>(S5 fail-closed, 0 списаний)"\]  
  S2{"2. AuthorityVerifier::verify()\<br/\>(Identity / School / Government / AzGuard)"}  
  E2\["DENIED: AUTHORITY\_REVOKED\<br/\>(S2 отозванный взрослый)"\]  
  S3{"3. Active DENY override in\<br/\>tariffler\_subject\_overrides?"}  
  E3\["DENIED: LOCAL\_BLOCK\<br/\>(перекрывает любое спонсорство)"\]  
  S4\["4. Выбор активных связей на effective\_at\<br/\>из verifiedScopes \+ personal/direct\<br/\>раздельно для included и overage"\]  
  TIE{"Ничья по\<br/\>(scope\_specificity DESC, priority ASC)?"}  
  E4\["DENIED: AMBIGUOUS\_COVERAGE\<br/\>(+ операционный алерт)"\]  
  RULE{"Найдено правило в\<br/\>plan\_version\_rules / coverage\_link?"}  
  E5\["DENIED: NO\_RULE"\]  
  OK\["ALLOWED: CoverageDecision\<br/\>(included\_funding \+ overage\_funding \+ explanationTrace)"\]

  START \--\> S1  
  S1 \--\>\|"Да"\| E1  
  S1 \--\>\|"Нет"\| S2  
  S2 \--\>\|"Нет"\| E2  
  S2 \--\>\|"Да (verifiedScopes)"\| S3  
  S3 \--\>\|"Да"\| E3  
  S3 \--\>\|"Нет"\| S4  
  S4 \--\> TIE  
  TIE \--\>\|"Да"\| E4  
  TIE \--\>\|"Нет"\| RULE  
  RULE \--\>\|"Нет"\| E5  
  RULE \--\>\|"Да"\| OK

Нормативные правила разрешения конфликтов:

> 1. **Обязательность контекста (S5):** при tariffler\_features.requires\_context \= true и usage\_context \=== null немедленно возвращается DENIED: CONTEXT\_REQUIRED. Автоматический выбор «единственного» или «первого» пула запрещён.  
> 2. **Граница полномочий (S2, AzGuard / Edufy):** Tariffler не хранит родство, членство в школах и юрисдикции на дату — в Edufy это ответственность Identity, School и Government (\[OWNER\]). Разграничение с AzGuard (\[OWNER\]; \[ASSUMPTION\] — сверить с axiomasoft/azguard/docs/guides/tenants-and-scopes.md20): AzGuard проверяет *«может ли пользователь U выполнить действие A внутри tenant T»*, а Tariffler — *«есть ли коммерческое право на функцию F в контексте C и какой договор её финансирует»*42. При отзыве прав второго взрослого в Identity порт AuthorityVerifier отклоняет вызов этого актора (AUTHORITY\_REVOKED), не затрагивая ребёнка и первого родителя.  
> 3. **Абсолютный локальный запрет:** активная на effective\_at запись effect \= 'deny' в tariffler\_subject\_overrides на уровне получателя, школы или тенанта всегда побеждает любые назначения и договоры спонсорства (LOCAL\_BLOCK).  
> 4. **Шкала scope\_specificity и независимость двух слотов (S4, два договора, самооплата частной школы):**

| Значение scope\_specificity | Уровень охвата связи | Пример применения |
| :---- | :---- | :---- |
| 400 | beneficiary\_direct (персональная связь получателя) | Индивидуальный договор или персональный грант ученика |
| 300 | family\_scope (семейный пул в home\_study) | Семейный пул родителя для двух детей (S2) |
| 200 | school\_self\_paid (договор самой школы) | Частная школа на самооплате (S4); школьная доплата за перелимит до потолка (S4) |
| 100 | government\_jurisdiction (региональный договор министерства) | Общий пул министерства на школы юрисдикции (S3, S4, S6) |

Слот included\_funding и слот overage\_funding резолвятся **независимо** по сортировке (scope\_specificity DESC, priority ASC) среди связей, чей beneficiary\_scope подтверждён в AuthorityResult::\$verifiedScopes на дату effective\_at.

* В **S4 (частная школа)**: Government не возвращает госпрограмму для этой школы, а связь school\_self\_paid (200) побеждает и по специфичности — оба слота привязываются к договору частной школы.  
* В **S4 (госшкола со школьной доплатой)**: included\_funding закрывается связью министерства (100, договор D1), а overage\_funding — связью школы (200, договор D2, активный overage\_consent\_id, overage\_cap\_units \> 0).  
* При равенстве (scope\_specificity, priority) между двумя конкурирующими активными связями для одного слота возвращается DENIED: AMBIGUOUS\_COVERAGE (и дополнительно блокируется EXCLUDE USING GIST на уровне PostgreSQL).  
> 5. **Смена спонсора без искажения истории (S7):** закрытие прежней связи выставляет верхнюю границу valid\_range \= \[T0, T\_switch), новая связь открывается \[T\_switch, infinity). Старые факты и открытые резервы хранят замороженный coverage\_snapshot со старым договором и плательщиком (принцип исторической ответственности Kill Bill43).

### **4.2. Общий пул при database-per-tenant и сравнение режимов S3**

В multi-DB архитектуре (отдельная БД у каждой школы) хранение общего пула министерства внутри тенантных БД и попытки распределённой синхронизации остатков запрещены: глобальные планы, спонсорство, пулы, сублимиты, резервы, журнал и outbox должны жить в **центральной (landlord) БД PostgreSQL** и всегда открываться через фиксированное соединение config('tariffler.connection')44.

* **Право распоряжения общим пулом:** менять параметры пула, выдавать/аннулировать гранты и задавать школьные сублимиты вправе только владелец пула (Government / Министерство). Школа-тенант может лишь запрашивать резерв и подтверждение в рамках собственного сублимита и видеть собственные операции, но не остаток или расход других школ.  
* **Перенос контекста изоляции в очереди (Laravel 13 \+ axiomasoft/tenant):** каждое фоновое задание (коммит, сверка стрима, релей outbox) обязано принимать явный сериализуемый ExecutionScopeDto(tenantId, beneficiaryRef, actorRef, usageContext, reservationId) в конструкторе; дополнительно метаданные трассировки и изоляции пробрасываются через Context::dehydrating / Context::hydrated (важно: внутри этих хуков изменять только переданный Repository, не вызывая фасад Context46). \[ASSUMPTION\] — согласовать с профилем очередей в локальном axiomasoft/tenant/docs/architecture/laravel-profiles.md19.

Сравнение двух режимов **S3**, обслуживаемых единой схемой (tariffler\_pools \+ опциональная tariffler\_pool\_sublimits):

| Критерий сравнения (S3) | Вариант A: общий пул министерства \+ подлимит школы | Вариант B: заранее выделенный школе отдельный пул |
| :---- | :---- | :---- |
| **Утилизация бюджета** | Высокая: неизрасходованный объём школы A доступен школе B автоматически. | Ниже: неиспользованный остаток малоактивной школы заблокирован до ручного перераспределения. |
| **Гарантии школе** | Есть потолок школы (sublimit), но минимум не защищён от исчерпания общего пула другими школами (как в S6). | Полная гарантия: весь выделенный объём принадлежит только этой школе до конца периода. |
| **Конкуренция в PostgreSQL** | Все школы программы сериализуются на строке одного общего пула под FOR UPDATE9. | Строки пулов независимы — нулевая межшкольная конкуренция блокировок. |
| **Изоляция видимости** | Школа видит только свой sublimit (used, limit) и свои операции; общий остаток пула скрыт. | Школа видит полный остаток своего выделенного пула без риска утечки. |

## **5\. Хранение данных, PostgreSQL DDL, конкурентность и аудит на прошлую дату**

### **5.1. Выбор решений по четырём дилеммам проектирования БД**

| Проектная дилемма | Отклонённая крайность | Выбранное решение | Основание |
| :---- | :---- | :---- | :---- |
| **Типизированные правила vs JSON** | Только jsonb (нет FK и SQL CHECK) либо только колонки (каждый плагин требует миграции ядра). | **Гибрид:** типизированные колонки (rule\_state, limit\_units, reset\_policy, overage\_policy) \+ config\_schema\_version \+ config jsonb для параметров плагинов. | SQL CHECK гарантирует базовые инварианты, а компактный jsonb снижает конкуренцию строковых блокировок47. |
| **Явные связи покрытия vs дерево** | Однородительское дерево (Kill Bill HA43). | **Явные контекстные связи** (tariffler\_coverage\_links) с отдельными слотами included и overage. | Дерево не выражает S4 (разные источники квоты и перелимита) и S5 (несколько контекстов ученика). |
| **Журнал движений vs счётчик** | Одиночный счётчик (Rinvex / Subscriptionify32) либо SUM() по журналу на каждый запрос. | **Append-only журнал \+ транзакционная проекция** (pools/sublimits/grants), обновляемые атомарно под FOR UPDATE. | Исключает дрейф баланса и гонку овердрафта; доказуемость через Replay Verification9. |
| **Ноль, безлимит и отсутствие правила** | 0 \= unlimited (Subscriptionify32) или строковое value (laravelcm79). | **4-значный rule\_state** (denied, enabled, limited, unlimited) \+ limit\_units BIGINT NULL \+ SQL CHECK. | Отсутствие строки \= нет права; denied \= запрет; limited \+ 0 \= нулевой лимит; limited \+ N \= квота; unlimited \+ NULL \= безлимит. |

### **5.2. Эталонная схема PostgreSQL 16+ / 18+ (ядро, спонсорство, квоты)**

В Laravel 12/13 ограничение UNIQUE NULLS NOT DISTINCT поддерживается нативно методом \$table-\>unique(\[...\])-\>nullsNotDistinct() на PostgreSQL 15+53. Для btree\_gist, tstzrange, EXCLUDE USING GIST (в PG 18+ можно заменить на UNIQUE (... WITHOUT OVERLAPS)3) и триггеров неизменяемости в миграциях пакетов следует использовать явный DB::statement(...) вместо принудительной зависимости на внешние пакеты вроде tpetry/laravel-postgresql-enhanced109. Все CHECK-выражения на nullable-полях обязаны учитывать, что в PostgreSQL CHECK пропускает NULL, поэтому критичные колонки дополнительно защищаются NOT NULL47.

SQL  
\-- Требуется доверенное расширение PostgreSQL для сочетания '=' и '&&' в GiST  
CREATE EXTENSION IF NOT EXISTS btree\_gist;

\-- \=====================================================================  
\-- КОНТУР 1: ЯДРО (axiomasoft/tariffler)  
\-- \=====================================================================

CREATE TABLE tariffler\_families (  
    id          UUID PRIMARY KEY,  
    slug        TEXT NOT NULL UNIQUE,  
    name        TEXT NOT NULL,  
    meta        JSONB NOT NULL DEFAULT '{}'::jsonb,  
    created\_at  TIMESTAMPTZ NOT NULL DEFAULT now()  
);

CREATE TABLE tariffler\_features (  
    id               UUID PRIMARY KEY,  
    key              TEXT NOT NULL UNIQUE,  
    metering\_mode    TEXT NOT NULL CHECK (metering\_mode IN ('none', 'consumable', 'limit\_slot', 'gauge\_time\_weighted', 'metered\_payg')),  
    unit             TEXT NOT NULL, \-- например: 'none', 'token', 'credit\_min', 'seat', 'byte', 'second', 'event'  
    requires\_context BOOLEAN NOT NULL DEFAULT FALSE,  
    meta             JSONB NOT NULL DEFAULT '{}'::jsonb,  
    created\_at       TIMESTAMPTZ NOT NULL DEFAULT now()  
);

CREATE TABLE tariffler\_plan\_versions (  
    id           UUID PRIMARY KEY,  
    family\_id    UUID NOT NULL REFERENCES tariffler\_families(id),  
    version\_no   INTEGER NOT NULL CHECK (version\_no \> 0),  
    status       TEXT NOT NULL CHECK (status IN ('draft', 'published', 'retired')),  
    published\_at TIMESTAMPTZ NULL,  
    content\_hash CHAR(64) NULL,  
    created\_at   TIMESTAMPTZ NOT NULL DEFAULT now(),  
    UNIQUE (family\_id, version\_no),  
    CHECK (  
        (status \= 'draft' AND published\_at IS NULL)  
        OR (status IN ('published', 'retired') AND published\_at IS NOT NULL AND content\_hash IS NOT NULL)  
    )  
);

CREATE TABLE tariffler\_plan\_version\_rules (  
    id                    UUID PRIMARY KEY,  
    plan\_version\_id       UUID NOT NULL REFERENCES tariffler\_plan\_versions(id),  
    feature\_key           TEXT NOT NULL REFERENCES tariffler\_features(key),  
    rule\_state            TEXT NOT NULL CHECK (rule\_state IN ('denied', 'enabled', 'limited', 'unlimited')),  
    limit\_units           BIGINT NULL,  
    reset\_policy          JSONB NULL,  
    overage\_policy        TEXT NOT NULL DEFAULT 'forbid' CHECK (overage\_policy IN ('forbid', 'require\_consent', 'allow\_payg')),  
    config\_schema\_version SMALLINT NOT NULL DEFAULT 1 CHECK (config\_schema\_version \> 0),  
    config                JSONB NOT NULL DEFAULT '{}'::jsonb,  
    UNIQUE (plan\_version\_id, feature\_key),  
    CHECK (  
        (rule\_state \= 'limited' AND limit\_units IS NOT NULL AND limit\_units \>= 0)  
        OR (rule\_state \<\> 'limited' AND limit\_units IS NULL)  
    )  
);

CREATE TABLE tariffler\_assignments (  
    id                    UUID PRIMARY KEY,  
    subject\_type          TEXT NOT NULL, \-- morph alias  
    subject\_id            TEXT NOT NULL,  
    plan\_version\_id       UUID NOT NULL REFERENCES tariffler\_plan\_versions(id),  
    context\_key           TEXT NULL,  
    status                TEXT NOT NULL CHECK (status IN ('active', 'ended', 'voided')),  
    valid\_range           TSTZRANGE NOT NULL CHECK (NOT isempty(valid\_range)),  
    external\_contract\_ref TEXT NULL,  
    recorded\_at           TIMESTAMPTZ NOT NULL DEFAULT now(),  
    \-- PG 16/17: EXCLUDE USING GIST; в PG 18+ допустим UNIQUE (..., valid\_range WITHOUT OVERLAPS)  
    EXCLUDE USING GIST (  
        subject\_type WITH \=,  
        subject\_id WITH \=,  
        COALESCE(context\_key, '') WITH \=,  
        valid\_range WITH &&  
    ) WHERE (status \= 'active')  
);

CREATE TABLE tariffler\_subject\_overrides (  
    id            UUID PRIMARY KEY,  
    subject\_type  TEXT NOT NULL,  
    subject\_id    TEXT NOT NULL,  
    feature\_key   TEXT NOT NULL REFERENCES tariffler\_features(key),  
    context\_key   TEXT NULL,  
    effect        TEXT NOT NULL CHECK (effect IN ('deny', 'allow')),  
    override\_rule JSONB NULL,  
    valid\_range   TSTZRANGE NOT NULL CHECK (NOT isempty(valid\_range)),  
    reason        TEXT NOT NULL,  
    recorded\_at   TIMESTAMPTZ NOT NULL DEFAULT now()  
);  
CREATE INDEX idx\_tariffler\_overrides\_lookup  
    ON tariffler\_subject\_overrides USING GIST (subject\_type, subject\_id, feature\_key, valid\_range);

\-- \=====================================================================  
\-- КОНТУР 2: СПОНСОРСТВО (axiomasoft/tariffler-sponsorship)  
\-- \=====================================================================

CREATE TABLE tariffler\_coverage\_links (  
    id                        UUID PRIMARY KEY,  
    beneficiary\_scope\_type    TEXT NOT NULL,  
    beneficiary\_scope\_id      TEXT NOT NULL,  
    context\_key               TEXT NOT NULL,  
    feature\_key               TEXT NULL REFERENCES tariffler\_features(key),  
    funding\_role              TEXT NOT NULL CHECK (funding\_role IN ('included', 'overage', 'both')),  
    scope\_specificity         SMALLINT NOT NULL CHECK (scope\_specificity \> 0),  
    priority                  SMALLINT NOT NULL CHECK (priority BETWEEN 0 AND 1000),  
    included\_pool\_id          UUID NULL,  
    sublimit\_id               UUID NULL,  
    included\_contract\_ref     TEXT NULL,  
    overage\_payer\_type        TEXT NULL,  
    overage\_payer\_id          TEXT NULL,  
    overage\_contract\_ref      TEXT NULL,  
    overage\_consent\_id        TEXT NULL,  
    overage\_cap\_units         BIGINT NULL CHECK (overage\_cap\_units IS NULL OR overage\_cap\_units \>= 0),  
    overage\_pricing\_ver\_ref   TEXT NULL,  
    valid\_range               TSTZRANGE NOT NULL CHECK (NOT isempty(valid\_range)),  
    status                    TEXT NOT NULL CHECK (status IN ('active', 'ended', 'voided')),  
    recorded\_at               TIMESTAMPTZ NOT NULL DEFAULT now(),  
    \-- Запрет конфликта равных (specificity, priority) для одного слота и времени  
    EXCLUDE USING GIST (  
        beneficiary\_scope\_type WITH \=,  
        beneficiary\_scope\_id WITH \=,  
        context\_key WITH \=,  
        COALESCE(feature\_key, '\*') WITH \=,  
        funding\_role WITH \=,  
        scope\_specificity WITH \=,  
        priority WITH \=,  
        valid\_range WITH &&  
    ) WHERE (status \= 'active')  
);

\-- \=====================================================================  
\-- КОНТУР 3: КВОТЫ, РЕЗЕРВЫ, ЖУРНАЛ И OUTBOX (axiomasoft/tariffler-quotas)  
\-- \=====================================================================

CREATE TABLE tariffler\_pools (  
    id               UUID PRIMARY KEY,  
    owner\_type       TEXT NOT NULL,  
    owner\_id         TEXT NOT NULL,  
    feature\_key      TEXT NOT NULL REFERENCES tariffler\_features(key),  
    unit             TEXT NOT NULL,  
    allow\_negative   BOOLEAN NOT NULL DEFAULT FALSE,  
    posted\_balance   BIGINT NOT NULL DEFAULT 0,  
    reserved\_balance BIGINT NOT NULL DEFAULT 0 CHECK (reserved\_balance \>= 0),  
    version          BIGINT NOT NULL DEFAULT 0,  
    created\_at       TIMESTAMPTZ NOT NULL DEFAULT now(),  
    CHECK (allow\_negative OR (posted\_balance \- reserved\_balance) \>= 0)  
);

CREATE TABLE tariffler\_pool\_sublimits (  
    id             UUID PRIMARY KEY,  
    pool\_id        UUID NOT NULL REFERENCES tariffler\_pools(id),  
    scope\_type     TEXT NOT NULL,  
    scope\_id       TEXT NOT NULL,  
    period\_range   TSTZRANGE NOT NULL CHECK (NOT isempty(period\_range)),  
    limit\_units    BIGINT NOT NULL CHECK (limit\_units \>= 0),  
    used\_units     BIGINT NOT NULL DEFAULT 0 CHECK (used\_units \>= 0),  
    reserved\_units BIGINT NOT NULL DEFAULT 0 CHECK (reserved\_units \>= 0),  
    CHECK (used\_units \+ reserved\_units \<= limit\_units),  
    EXCLUDE USING GIST (  
        pool\_id WITH \=,  
        scope\_type WITH \=,  
        scope\_id WITH \=,  
        period\_range WITH &&  
    )  
);

CREATE TABLE tariffler\_grants (  
    id                  UUID PRIMARY KEY,  
    pool\_id             UUID NOT NULL REFERENCES tariffler\_pools(id),  
    grant\_key           TEXT NOT NULL UNIQUE, \-- идемпотентность S9  
    amount\_units        BIGINT NOT NULL CHECK (amount\_units \> 0),  
    remaining\_units     BIGINT NOT NULL CHECK (remaining\_units \>= 0 AND remaining\_units \<= amount\_units),  
    priority            SMALLINT NOT NULL DEFAULT 100 CHECK (priority BETWEEN 0 AND 255),  
    effective\_at        TIMESTAMPTZ NOT NULL,  
    expires\_at          TIMESTAMPTZ NULL,  
    voided\_at           TIMESTAMPTZ NULL,  
    rollover\_min\_units  BIGINT NULL CHECK (rollover\_min\_units IS NULL OR rollover\_min\_units \>= 0),  
    rollover\_max\_units  BIGINT NULL CHECK (rollover\_max\_units IS NULL OR rollover\_max\_units \>= 0),  
    source\_contract\_ref TEXT NOT NULL,  
    created\_at          TIMESTAMPTZ NOT NULL DEFAULT now(),  
    CHECK (expires\_at IS NULL OR expires\_at \> effective\_at),  
    CHECK (rollover\_min\_units IS NULL OR rollover\_max\_units IS NULL OR rollover\_min\_units \<= rollover\_max\_units)  
);  
CREATE INDEX idx\_tariffler\_grants\_burndown  
    ON tariffler\_grants (pool\_id, priority ASC, expires\_at ASC NULLS LAST, created\_at ASC, id ASC)  
    WHERE remaining\_units \> 0 AND voided\_at IS NULL;

CREATE TABLE tariffler\_reservations (  
    id                       UUID PRIMARY KEY,  
    idempotency\_key          TEXT NOT NULL UNIQUE,  
    request\_fingerprint      CHAR(64) NOT NULL,  
    pool\_id                  UUID NULL REFERENCES tariffler\_pools(id),  
    sublimit\_id              UUID NULL REFERENCES tariffler\_pool\_sublimits(id),  
    beneficiary\_type         TEXT NOT NULL,  
    beneficiary\_id           TEXT NOT NULL,  
    context\_key              TEXT NULL,  
    feature\_key              TEXT NOT NULL REFERENCES tariffler\_features(key),  
    reserved\_included\_units  BIGINT NOT NULL DEFAULT 0 CHECK (reserved\_included\_units \>= 0),  
    reserved\_overage\_units   BIGINT NOT NULL DEFAULT 0 CHECK (reserved\_overage\_units \>= 0),  
    committed\_included\_units BIGINT NULL,  
    committed\_overage\_units  BIGINT NULL,  
    committed\_disputed\_units BIGINT NULL,  
    status                   TEXT NOT NULL CHECK (status IN ('open', 'pending\_reconciliation', 'committed', 'released', 'expired')),  
    coverage\_snapshot        JSONB NOT NULL,  
    policy\_version           TEXT NOT NULL,  
    extension\_schema\_version SMALLINT NOT NULL DEFAULT 1,  
    expires\_at               TIMESTAMPTZ NOT NULL,  
    created\_at               TIMESTAMPTZ NOT NULL DEFAULT now(),  
    finalized\_at             TIMESTAMPTZ NULL  
);  
CREATE INDEX idx\_tariffler\_reservations\_open\_exp  
    ON tariffler\_reservations (expires\_at)  
    WHERE status IN ('open', 'pending\_reconciliation');

CREATE TABLE tariffler\_ledger\_entries (  
    id                  BIGSERIAL PRIMARY KEY,  
    entry\_uuid          UUID NOT NULL UNIQUE,  
    idempotency\_key     TEXT NOT NULL UNIQUE,  
    pool\_id             UUID NULL REFERENCES tariffler\_pools(id),  
    grant\_id            UUID NULL REFERENCES tariffler\_grants(id),  
    reservation\_id      UUID NULL REFERENCES tariffler\_reservations(id),  
    entry\_type          TEXT NOT NULL CHECK (entry\_type IN (  
                            'grant\_issue', 'grant\_expire', 'grant\_void', 'grant\_rollover',  
                            'commit\_included', 'commit\_overage', 'commit\_disputed',  
                            'adjustment\_included', 'adjustment\_overage', 'adjustment\_disputed',  
                            'migration\_opening\_balance'  
                        )),  
    delta\_units         BIGINT NOT NULL,  
    origin\_payer\_type   TEXT NULL,  
    origin\_payer\_id     TEXT NULL,  
    origin\_contract\_ref TEXT NULL,  
    origin\_pricing\_ver  TEXT NULL,  
    occurred\_at         TIMESTAMPTZ NOT NULL,  
    recorded\_at         TIMESTAMPTZ NOT NULL DEFAULT now(),  
    supersedes\_entry\_id BIGINT NULL REFERENCES tariffler\_ledger\_entries(id),  
    payload             JSONB NOT NULL DEFAULT '{}'::jsonb  
);

\-- Защита append-only журнала на уровне PostgreSQL (запрет UPDATE/DELETE/TRUNCATE)  
CREATE FUNCTION tariffler\_reject\_ledger\_mutation() RETURNS TRIGGER AS \$\$  
BEGIN  
    RAISE EXCEPTION 'tariffler\_ledger\_entries is append-only; mutation % is forbidden', TG\_OP;  
END;  
\$\$ LANGUAGE plpgsql;

CREATE TRIGGER trg\_tariffler\_ledger\_no\_update\_delete  
    BEFORE UPDATE OR DELETE ON tariffler\_ledger\_entries  
    FOR EACH ROW EXECUTE FUNCTION tariffler\_reject\_ledger\_mutation();

CREATE TRIGGER trg\_tariffler\_ledger\_no\_truncate  
    BEFORE TRUNCATE ON tariffler\_ledger\_entries  
    FOR EACH STATEMENT EXECUTE FUNCTION tariffler\_reject\_ledger\_mutation();

\-- Активные места (S11 limit\_slot)  
CREATE TABLE tariffler\_active\_slots (  
    id          UUID PRIMARY KEY,  
    pool\_id     UUID NOT NULL REFERENCES tariffler\_pools(id),  
    holder\_type TEXT NOT NULL,  
    holder\_id   TEXT NOT NULL,  
    acquired\_at TIMESTAMPTZ NOT NULL DEFAULT now(),  
    released\_at TIMESTAMPTZ NULL  
);  
CREATE UNIQUE INDEX uq\_tariffler\_active\_slots\_live  
    ON tariffler\_active\_slots (pool\_id, holder\_type, holder\_id)  
    WHERE released\_at IS NULL;

\-- Ступенчатый журнал хранилища (S11 byte-seconds)  
CREATE TABLE tariffler\_storage\_events (  
    id              BIGSERIAL PRIMARY KEY,  
    idempotency\_key TEXT NOT NULL UNIQUE,  
    pool\_id         UUID NOT NULL REFERENCES tariffler\_pools(id),  
    subject\_type    TEXT NOT NULL,  
    subject\_id      TEXT NOT NULL,  
    bytes\_total     BIGINT NOT NULL CHECK (bytes\_total \>= 0),  
    occurred\_at     TIMESTAMPTZ NOT NULL,  
    recorded\_at     TIMESTAMPTZ NOT NULL DEFAULT now()  
);  
CREATE INDEX idx\_tariffler\_storage\_events\_window  
    ON tariffler\_storage\_events (pool\_id, subject\_type, subject\_id, occurred\_at ASC);

\-- Транзакционный Outbox в Billium с контролем последовательности  
CREATE TABLE tariffler\_billing\_outbox (  
    id                  BIGSERIAL PRIMARY KEY,  
    event\_uuid          UUID NOT NULL UNIQUE,  
    idempotency\_key     TEXT NOT NULL UNIQUE,  
    request\_fingerprint CHAR(64) NOT NULL,  
    stream\_partition    TEXT NOT NULL,  
    partition\_seq       BIGINT NOT NULL CHECK (partition\_seq \> 0),  
    period\_key          TEXT NOT NULL, \-- например, '2026-11'  
    event\_kind          TEXT NOT NULL CHECK (event\_kind IN ('net\_billable', 'signed\_adjustment', 'window\_ready')),  
    payload             JSONB NOT NULL,  
    status              TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'processing', 'published', 'done', 'dead')),  
    attempts            INTEGER NOT NULL DEFAULT 0 CHECK (attempts \>= 0),  
    claimed\_at          TIMESTAMPTZ NULL,  
    published\_at        TIMESTAMPTZ NULL,  
    created\_at          TIMESTAMPTZ NOT NULL DEFAULT now(),  
    UNIQUE (stream\_partition, partition\_seq)  
);  
CREATE INDEX idx\_tariffler\_outbox\_pending  
    ON tariffler\_billing\_outbox (id ASC)  
    WHERE status \= 'pending';

\-- Таблица счётчиков partition\_seq для строго монотонной нумерации без пропусков  
CREATE TABLE tariffler\_outbox\_sequences (  
    stream\_partition TEXT PRIMARY KEY,  
    last\_seq         BIGINT NOT NULL DEFAULT 0 CHECK (last\_seq \>= 0)  
);

### **5.3. Конечные автоматы, SQL-транзакции и битемпоральный аудит**

Фрагмент кода  
stateDiagram-v2  
  state "Цикл резерва (tariffler\_reservations)" as RES {  
    \[\*\] \--\> open: reserve() \[TX1 FOR UPDATE\]  
    open \--\> committed: commit(confirmed\_provider) \[TX2\]  
    open \--\> pending\_reconciliation: unknown\_outcome / stream\_abort  
    open \--\> released: release() (ошибка до списания)  
    open \--\> expired: ttl\_sweep (подтверждён 0 расход)  
    pending\_reconciliation \--\> committed: Admin API / сверка завершена  
    pending\_reconciliation \--\> released: сверка подтвердила 0 расход  
  }

  state "Цикл Outbox (tariffler\_billing\_outbox)" as OUT {  
    \[\*\] \--\> pending: атомарно в TX2 с ledger\_entries  
    pending \--\> processing: poller FOR UPDATE SKIP LOCKED  
    processing \--\> published: Billium HTTP 200/201  
    published \--\> done: ack / подтверждение фиксации  
    processing \--\> pending: re-drive (stale claimed\_at & attempts \< max)  
    published \--\> pending: re-drive (no ack & attempts \< max)  
    processing \--\> dead: attempts \>= max (алерт оператору)  
  }

**Канонические правила конкурентного выполнения на PostgreSQL:**

> 1. **Нулевые сетевые вызовы внутри транзакций БД:** SELECT ... FOR UPDATE удерживает строковую блокировку до COMMIT50, поэтому вызов LLM всегда идёт *между* короткой транзакцией reserve (TX1) и короткой транзакцией commit (TX2).  
> 2. **Жёсткий порядок блокировок (исключение deadlock):** во всех операциях строки блокируются строго в порядке tariffler\_pools (ORDER BY id) \-\> tariffler\_pool\_sublimits (ORDER BY id) \-\> tariffler\_grants (ORDER BY priority ASC, expires\_at ASC NULLS LAST, created\_at ASC, id ASC) \-\> tariffler\_outbox\_sequences (stream\_partition)9. При неизменности уникальных ключей допускается FOR NO KEY UPDATE, чтобы не блокировать проверки внешних ключей FOR KEY SHARE50.  
> 3. **Защита от пропусков последовательности Outbox:** последовательности PostgreSQL (BIGSERIAL) не транзакционны — откат транзакции создаёт дыру, а более поздний коммит делает id \= 100 видимым после id \= 10111. Поэтому:  
   * воркер всегда выбирает WHERE status \= 'pending' ORDER BY id LIMIT \$1 FOR UPDATE SKIP LOCKED (никогда id \> last\_id)12;  
   * для детектора пробелов S12 (partition\_seq) выделяется транзакционный счётчик tariffler\_outbox\_sequences (обновляется UPDATE ... SET last\_seq \= last\_seq \+ 1 RETURNING last\_seq внутри TX2), что гарантирует плотную нумерацию 1..N без дыр при коммите;  
   * закрытие биллингового окна сериализуется через \`pg\_advisory\_xact\_lock(hashtextextended(stream\_partition \|

\| ':' \| \| period\_key, 0))\[cite: 50\]. 4\. \*\*Доказуемая сверка проекции (Replay Verification):\*\* периодическая фоновая задача на консистентном снимкеREPEATABLE READпересчитываетSUM(delta\_units)изtariffler\_ledger\_entriesпо каждомуpool\_idи сверяет сtariffler\_pools.posted\_balance— любое отклонение\!= 0поднимает критический алерт \[cite: 9, 10\]. 5\. \*\*Объяснение решения на прошлую дату:\*\* для завершённой операции — чтение замороженногоcoverage\_snapshotизtariffler\_reservations/tariffler\_ledger\_entries; для ретроспективного вопроса «почему на дату Dпо состоянию знанийas\_ofдействовало право X?» — битемпоральный запросvalid\_range @\> \$D AND recorded\_at \<= \$as\_ofпо неизменяемым версиям тарифов, назначениям, оверрайдам иtariffler\_coverage\_links\`52.

## **6\. Учёт ресурсов: нормализация токенов, 4 слоя оценки и не-токенные метрики**

### **6.1. Матрица нормализации токенов и стриминга по провайдерам (AI Gateway)**

Из-за несовместимости счётчиков у поставщиков LLM нормализация **обязательно** выполняется в AI Gateway до передачи факта в Tariffler.

| Провайдер / SDK | Семантика входа и кеша | Семантика выхода и reasoning | Поведение стрима и обрыва | Admin API для сверки |
| :---- | :---- | :---- | :---- | :---- |
| **OpenAI Chat Completions**6 | prompt\_tokens **включает** cached\_tokens и cache\_write\_tokens. Формула: input\_uncached \= prompt\_tokens \- cached\_tokens \- cache\_write\_tokens. | completion\_tokens **включает** reasoning\_tokens. Формула: output\_text \= completion\_tokens \- reasoning\_tokens. | Требуется stream\_options: { include\_usage: true }. При обрыве соединения финальный чанк **не приходит** (finality \= pending\_reconciliation). | /v1/organization/usage/completions (1m/1h/1d), /v1/organization/costs (1d)7. |
| **OpenAI Responses API**6 | input\_tokens включает кешированную часть (input\_tokens\_details.cached\_tokens). | output\_tokens включает reasoning-часть. | Обязательно слушать **оба** события: response.completed и response.incomplete (при обрезании по max\_output\_tokens). | Тот же OpenAI Admin Usage/Costs API7. |
| **Anthropic Messages API**6 | input\_tokens **исключает** кеш\! Полный вход \= input\_tokens \+ cache\_read\_input\_tokens \+ cache\_creation\_input\_tokens. Множители: 5m write \= 1.25x, 1h write \= 2.0x, read \= 0.1x (исключения 0.05x / 0.025x). | output\_tokens включает thinking-токены (output\_tokens\_details.thinking\_tokens); thinking из кеша учитывается в cache\_read\_input\_tokens. | Вход приходит в message\_start, выход — в message\_delta **накопительно** (перезаписывать, не суммировать). TTL кеша считается от старта запроса. | /v1/organizations/usage\_report/messages (\~5 мин) и beta /v1/organizations/analytics/usage & /cost (4-24 ч)8. |
| **Gemini GenerateContent API**56 | promptTokenCount **включает** cachedContentTokenCount. Отсутствующий ключ cachedContentTokenCount означает 0\. | candidatesTokenCount **не включает** thoughtsTokenCount (тарифицируется как выход). totalTokenCount \= prompt \+ toolUsePrompt \+ candidates \+ thoughts. | При пропуске ключей использовать default 0, не падать ошибкой парсинга. | Cloud Billing / Gemini usage logs. |
| **Laravel AI SDK (laravel/ai v1.x)**5 | TextUsage содержит \$inputTokens, \$cacheReadInputTokens, \$cacheWriteInputTokens и helper uncachedInputTokens(). В v1.x inputTokens включает кеш (в отличие от v0.x). | \$outputTokens, \$reasoningTokens; для других модальностей: ImageUsage, TranscriptionUsage (audioSeconds), RerankingUsage (searchUnits). | stream()-\>then(fn (StreamedAgentResponse \$r)) даёт \$r-\>usage, но \$r-\>raw равен null при стриминге и Bedrock. | Зависит от базового провайдера. |

**Правила обработки граничных кейсов выполнения LLM:**

* **Повтор доставки квитанции vs второй вызов модели (S8):** ключ операции строится как (operation\_idempotency\_key, step\_index, attempt\_no) в паре с provider\_request\_id. Повтор квитанции с тем же ключом является идемпотентным no-op; второй вызов модели или следующий шаг агента имеет новый step\_index и новый provider\_request\_id.  
* **Скрытый retry SDK и failover провайдеров:** SDK может повторять запрос (например, 2 ретрая по умолчанию63), а laravel/ai автоматически переключается на резервный провайдер при RateLimitedException, ProviderOverloadedException, InsufficientCreditsException5. Каждая фактически исполненная попытка пишется в внутренний журнал COGS для сверки со счётом провайдера, но клиентский пул списывается **единожды** — за доставленный бизнес-результат; затраты дублирующей аварийной попытки относятся на platform\_absorbed\_cost.  
* **Неизвестный результат и оборванный стрим:** резерв переводится в pending\_reconciliation (не освобождается автоматически — правило Edufy \[OWNER\]) до сверки через Admin API провайдера или договорного закрытия.  
* **Перерасход сверх согласия:** раскладка факта выполняется строгим каскадом:  
  1. included \= min(actual\_units, available\_in\_reserved\_and\_pool)  
  2. remaining\_after\_included \= actual\_units \- included  
  3. billable\_overage \= min(remaining\_after\_included, overage\_cap\_remaining) (если нет согласия, cap \= 0, значит billable\_overage \= 0\)  
  4. disputed \= remaining\_after\_included \- billable\_overage  
     Спорная часть фиксируется только в tariffler\_ledger\_entries (commit\_disputed) и **никогда** не попадает в tariffler\_billing\_outbox автоматически (\[OWNER\]).

### **6.2. Четыре слоя оценки и переносимость правил на не-токенные ресурсы**

> 1. **Слой 1 — Физические единицы:** непересекающиеся токены, секунды, байты, места (источник правды для аудита).  
> 2. **Слой 2 — Себестоимость провайдера (FinOps / COGS):** USD по прайсу поставщика на дату вызова; используется для маржинальности и сверки с Admin Cost API, никогда не меняет задним числом клиентские квоты7.  
> 3. **Слой 3 — Продуктовые кредиты Edufy (ai\_credits):** по \[OWNER\], 1 продуктовый кредит \= 10 000 минимальных единиц. Тип BIGINT (int64, максимум 9 223 372 036 854 775 807\) вмещает 922 337 203 685 477 продуктовых кредитов без переполнения68. Конвертация токенов в минимальные единицы кредита выполняется по версионированной таблице conversion\_rule\_version через BcMath\\Number38 с записью версии правила в payload журнала.  
> 4. **Слой 4 — Клиентская цена (Billium):** валюта договора, ступени/тарифы, налоги, скидки и округление на агрегированной строке счёта62.

**Применимость правил к не-токенным ресурсам:** идемпотентность с fingerprint, транзакционный outbox и привязка origin\_\* при корректировках универсальны. Двухфазный расходуемый резерв (consumable) применим только к токенам/вызовам; для остальных типов действуют собственные режимы:

| Ресурс | Режим metering\_mode | Механизм учёта и конкурентности | Единица для Billium |
| :---- | :---- | :---- | :---- |
| **Места / лицензии (S11)** | limit\_slot | Обратимые слоты без периодического сброса (аналог Limit \+ release() в Subscriptionify32). В TX: SELECT ... FOR UPDATE на tariffler\_pools, проверка active\_slots \< 50, вставка в tariffler\_active\_slots под частичным UNIQUE (pool\_id, holder\_type, holder\_id) WHERE released\_at IS NULL47. Освобождение выставляет released\_at \= now() и декрементирует счётчик. | seat |
| **Хранение файлов (S11)** | gauge\_time\_weighted | Запрещено суммировать периодические снимки объёма64. Каждое изменение объёма пишется в tariffler\_storage\_events как ступенчатая функция; за период интегрируются байто-секунды (аналог WEIGHTED\_SUM в Lago и практик GB-hours/GB-months65). Правило тарифа обязано явно задать режим (time\_weighted\_avg, peak\_max, period\_end\_latest) и базу (GiB \= 1024^3 vs GB \= 1000^3)64. | byte (с явным периодом/агрегацией) |
| **Внетарифные ручные работы (S10)** | Не входит в квоты Tariffler | Основание начисления — подтверждённый коммерческий заказ/акт выполнения (Order/Fulfillment), отправляемый напрямую в Billium: 45 мин консультации \= 2 700 ед. second; 1 отчёт \= 1 ед. event (или фикс-позиция)68. Обе единицы уже поддерживаются Billium (\[OWNER\]). | second, event |

Формула ступенчатой интеграции хранилища (S11) за период длительностью ![][image7]65:  
![][image8]  
Контрольный профиль **S11** (30 дней \= 2 592 000 с; база 1 GiB \= 1 073 741 824 байт)68:

| Интервал | Длительность Δti​ (с) | Объём Bi​ (GiB) | Объём Bi​ (байт) | Вклад Bi​⋅Δti​ (байто-сек) |
| :---- | :---- | :---- | :---- | :---- |
| День 1-10 | 864 000 | 10 | 10 737 418 240 | 9 277 129 359 360 000 |
| День 11-20 | 864 000 | 30 | 32 212 254 720 | 27 831 388 078 080 000 |
| День 21-30 | 864 000 | 5 | 5 368 709 120 | 4 638 564 679 680 000 |
| **Итог (30 дн.)** | **2 592 000** | **avg \= 15 GiB-month / peak \= 30 GiB / latest \= 5 GiB** | **avg \= 16 106 127 360 байт** | **41 747 082 117 120 000** |

## **7\. Расчёт контрольных сценариев S6-S8 и исполняемая матрица S1-S12**

### **7.1. Пошаговый числовой расчёт S6, S7 и S8**

Исходные условия **S6**: общий пул министерства \= 1 000 токенов; ставка перелимита \= 200 копеек за 1 000 токенов (0.2 коп./токен); налоги и скидки \= 068. Инвариант **Reverse Waterfall (размотка сверху вниз)** для **S7**: при уменьшении ранее подтверждённого расхода сначала уменьшается disputed, затем billable\_overage, и только после полного обнуления платного перелимита возвращается часть included в исходный пул (при условии, что срок действия пула/гранта ещё не истёк)68.

Фрагмент кода  
sequenceDiagram  
  autonumber  
  participant A as Школа A  
  participant B as Школа B  
  participant T as Tariffler Quotas (PG)  
  participant O as Outbox \-\> Billium  
  participant M as Министерство (исх. плательщик)  
  participant N as Новый спонсор B

  Note over T: Общий пул министерства \= 1 000 токенов  
  A-\>\>T: S6.1 reserve+commit 800  
  T--\>\>A: included=800, overage=0, pool\_left=200

  B-\>\>T: S6.2 reserve+commit 500 (cap=300)  
  T--\>\>B: included=200, overage=300, pool\_left=0  
  T-\>\>O: net\_billable (+300 tok, origin\_payer=Ministry, rate=200 kop/1000)  
  O-\>\>M: Счёт \+60 коп. (0.60 RUB)

  Note over B,N: S7: Смена спонсора B \-\> Новый спонсор (valid\_range=\[T\_switch, inf))  
  B-\>\>T: S7.1 Повтор старого факта (тот же idempotency\_key \+ fingerprint)  
  T--\>\>B: 200 Idempotent-Replayed (no-op, 0 коп.)

  B-\>\>T: S7.2 Коррекция факта B: 500 \-\> 450 (delta \= \-50)  
  Note over T: Reverse Waterfall: overage 300-\>250, included остаётся 200  
  T-\>\>O: signed\_adjustment (-50 tok, origin\_payer=Ministry, origin\_pricing\_ver=v1)  
  O-\>\>M: Кредит-корректировка \-10 коп. (итого 50 коп.)  
  Note over N: Новому спонсору начислено 0 коп.

| Шаг / кейс | Входное событие | Включено из пула (included) | Платный перелимит (billable\_overage) | Остаток пула | Сумма / дельта (коп.) | Адрес счёта / реакция |
| :---- | :---- | :---- | :---- | :---- | :---- | :---- |
| **S6.1 (Школа A)** | Резерв и коммит 800 токенов | min(800, 1 000\) \= 800 | 0 | 200 | 0 коп. | Покрыто пулом министерства68 |
| **S6.2 (Школа B, cap \= 300\)** | Запрос и коммит 500 токенов | min(500, 200\) \= 200 | 500 \- 200 \= 300 (\<= 300\) | 0 | 300 \* 200 / 1 000 \= 60 коп. (0.60 руб.) | Исходный плательщик B (Министерство по договору B)68 |
| **S6.3 (Школа B, cap \= 0\)** | Запрос 500 токенов при запрете постоплаты | 0 (атомарный отказ до старта работы) | 0 (дефицит 300 токенов) | 200 (не списано) | 0 коп. | Отказ INSUFFICIENT\_QUOTA (available \= 200, shortage \= 300\)68 |
| **S7.1 (Повтор факта S6)** | Повтор с тем же idempotency\_key и fingerprint | Без изменений | Без изменений | 0 | 0 коп. | Идемпотентный no-op (Idempotent-Replayed: true)68 |
| **S7.2 (Правка 500 \-\> 450\)** | Уменьшение расхода B на \-50 после смены спонсора | min(450, 200\) \= 200 | max(0, 450 \- 200\) \= 250 (delta \= \-50) | 0 | Итого 50 коп.; **дельта \-10 коп. (-0.10 руб.)** | **Исходный плательщик S6 (Министерство)** по origin\_contract\_ref; новому спонсору 068 |
| **S7-край A (500 \-\> 150\)** | Глубокое снижение ниже включённых 200 | 150 (+50 возвращено в пул, если не истёк) | 0 (delta \= \-300) | 50 (если пул активен) | **Дельта \-60 коп.** | Исходный плательщик S6 (Министерство)68 |
| **S7-край B (500 \-\> 453\)** | Дробные копейки (paid \= 253\) | 200 | 253 | 0 | 253 \* 0.2 \= 50.6 коп. | Доказывает необходимость округления на агрегированной строке счёта в Billium, не по событиям68 |

**Расчёт S8 (непересекающиеся токены):** провайдер вернул prompt\_tokens \= 600 (из которых cached\_tokens \= 100\) и completion\_tokens \= 200\. Каноническая запись в AI Gateway: input\_uncached \= 600 \- 100 \= 500, input\_cache\_read \= 100, output\_text \= 200, итог \= 800 токенов (устраняется ошибка двойного счёта 600 \+ 100 \+ 200 \= 900\)55. Отличие повтора квитанции от второго вызова модели проверяется по (operation\_idempotency\_key, step\_index, attempt\_no) и provider\_request\_id.

### **7.2. Исполняемая матрица приёмки S1-S12 (спецификация для tariffler-testkit)**

| ID | Given (предусловие) | When (действие) | Then / Assert (обязательная проверка) |
| :---- | :---- | :---- | :---- |
| **S1** | Установлено только ядро axiomasoft/tariffler; школа назначена на plan\_version \= v1 («электронный журнал»). | Выполняется чтение \#1 \-\> публикуется v2 с изменёнными правилами \-\> выполняется чтение \#2. | Оба чтения возвращают условия v1; v1 защищена триггером от мутаций; 0 таблиц расширений в БД. |
| **S2** | Активен семейный пул home\_study для 2 детей; у взрослого \#2 в Identity отозвано право представлять ребёнка. | Запрос инициируют: (a) взрослый \#2, (b) родитель \#1, (c) ребёнок. | (a) DENIED: AUTHORITY\_REVOKED, 0 списаний; (b) и (c) ALLOWED, списание из общего семейного пула. |
| **S3** | Министерство финансирует школы A и B в режиме (a) общий пул \+ сублимит школы и (b) раздельные выделенные пулы. | Обе школы расходуют квоту конкурентно. | В обоих режимах срабатывает один код tariffler-quotas; в (a) школа A не видит траты B и не превышает свой сублимит; в (b) лимиты полностью изолированы. |
| **S4** | Частная школа на самооплате (school\_self\_paid, 200); госшкола имеет пул министерства (100) \+ школьный договор перелимита (200, consent, cap). | Оба типа школ превышают базовый объём. | Частная школа оплачивает весь объём по своему договору; у госшколы included идёт из пула министерства, overage \<= cap — на договор школы. |
| **S5** | Ребёнок имеет активное покрытие и для school\_lesson, и для home\_study; у функции requires\_context \= true. | Приходит запрос с usage\_context \= null. | DENIED: CONTEXT\_REQUIRED, 0 списаний, 0 записей в tariffler\_reservations и журнале. |
| **S6** | Общий пул \= 1 000; ставка 200 коп./1 000 ток.; (a) у B есть согласие cap \= 300, (b) у B cap \= 0\. | A резервирует и коммитит 800, затем B запрашивает 500\. | (a) A: 800/0; B: 200/300, в outbox \+300 (60 коп.), пул 0; (b) B получает INSUFFICIENT\_QUOTA, пул остаётся 200\. |
| **S7** | После счёта S6 школа B переведена на нового спонсора (valid\_range \= \[T\_switch, inf)). | Приходят: (a) дубль факта S6; (b) правка 500 \-\> 450; (c) доп. тест 500 \-\> 150\. | (a) no-op; (b) \-50 платных токенов \-\> \-10 коп. исходному плательщику, новому 0; (c) \-300 платных (-60 коп.) \+ \+50 возврат в активный пул. |
| **S8** | Ответ провайдера: prompt \= 600 (в т.ч. cached \= 100), output \= 200\. | (a) приходит квитанция \#1; (b) дубль квитанции \#1; (c) второй вызов модели с новым step\_index/provider\_request\_id. | (a) записано 500 \+ 100 \+ 200 \= 800; (b) идемпотентный no-op; (c) записана вторая независимая операция. |
| **S9** | Годовой договор создаёт 12 помесячных грантов \[m\_i, m\_{i+1}). | (a) повтор подтверждения финансирования; (b) смена условий с 1-го числа нового месяца. | (a) UNIQUE (grant\_key) предотвращает дубли; (b) прошлые гранты неизменны, новые открываются без минутных коллизий OpenMeter3. |
| **S10** | Вне тарифа заказаны 45 мин консультации и 1 отчёт за фикс-цену. | Order Service подтверждает выполнение. | В Billium уходят 2 700 second и 1 event (или фикс-позиция); квоты Tariffler не затрагиваются68. |
| **S11** | (a) Занято 49 из 50 мест (limit\_slot); (b) файл-профиль: 10 дн. \* 10 GiB \+ 10 дн. \* 30 GiB \+ 10 дн. \* 5 GiB. | (a) 2 параллельных соединения PG занимают 50-е место, затем 1 освобождает; (b) расчёт за 30 дней. | (a) ровно 1 успех и 1 отказ, после release() новый запрос проходит; (b) time\_weighted\_avg \= 15 GiB-month, peak \= 30 GiB, latest \= 5 GiB68. |
| **S12** | Операция зафиксирована, но HTTP-ответ потерян. | (a) повтор с тем же ключом и телом; (b) тот же ключ с другим телом; (c) в outbox обнаружен пробел partition\_seq или открытый резерв. | (a) replay исходного ответа (Idempotent-Replayed: true); (b) 422; (c) гейт переводит окно в BLOCKED\_GAP\_DETECTED / BLOCKED\_OPEN\_RESERVATIONS69. |

## **8\. Контракт интеграции с Billium: потоки, JSON-схемы и обратная совместимость**

По \[OWNER\], Billium принимает факты расхода, агрегирует их за период, применяет версию цены, выставляет и корректирует счета, требует выбора ровно одного потока (gross\_usage или normalized\_net\_billable) на одно основание начисления; в ревизии 2026-10 HTTP принимает usage.fact.v1 (допускает token), встроенный PHP API поддерживает также v2, а нормализованный факт, метрика и цена ограничены единицами call, seat, byte, member, second, event.

### **8.1. Почему выбран normalized\_net\_billable, а не сводный отчёт и не gross\_usage**

> 1. **Против сводного месячного отчёта:** теряется трассируемость до конкретной операции и невозможна адресная ретрокоррекция на старого плательщика и цену после смены спонсора (S7).  
> 2. **Против gross\_usage:** дублирует состояние пулов и спонсорства в Billium, создавая второй источник правды и расхождение между реальным лимитом и выставленным счётом14.  
> 3. **Гарантия однократности и полноты (Outbox \+ Inbox \+ window\_ready):**  
   * В одной транзакции PostgreSQL с записью commit\_overage / adjustment\_overage в tariffler\_ledger\_entries создаётся строка tariffler\_billing\_outbox с плотным partition\_seq и idempotency\_key \= "tariffler:net:{entry\_uuid}"11.  
   * Релей читает WHERE status \= 'pending' ORDER BY id LIMIT \$N FOR UPDATE SKIP LOCKED, переводит строку в processing, отправляет в Billium и переводит в done только после подтверждения; зависшие строки возвращаются в pending фоновым re-drive, а превысившие лимит попыток уходят в dead12.  
   * Приёмник Billium реализует Transactional Inbox13 со строгой HTTP-семантикой Idempotency-Key \+ SHA-256 request\_fingerprint69:

| Состояние idempotency\_key в Inbox Billium | Совпадение request\_fingerprint | HTTP-ответ | Побочный эффект |
| :---- | :---- | :---- | :---- |
| Новый ключ | — | 201 Created | Атомарная запись факта \+ сохранение ключа и ответа |
| Завершённый ключ | Совпадает | 200 OK \+ Idempotent-Replayed: true | Нет (replay сохранённого ответа, S7.1 / S12) |
| Ключ в обработке (in\_flight) | Совпадает | 409 Conflict \+ Retry-After | Нет (клиент ждёт и повторяет) |
| Существующий ключ | **Не совпадает** | 422 Unprocessable Entity | Нет (ошибка клиента, S12) |

### **8.2. Эталонные JSON-контракты событий (Tariffler Adapter \-\> Billium)**

Точные имена полей в ревизии 2026-10 по \[ASSUMPTION\] требуется сверить с локальными billium/docs/requirements.md и defs.json на шаге 015; приведённый контракт фиксирует обязательные семантические поля.

JSON  
{  
  "schema": "usage.fact.v2",  
  "stream": "normalized\_net\_billable",  
  "event\_uuid": "019a9b3c-8f12-7c00-91a4-000000000001",  
  "idempotency\_key": "tariffler:net:019a9b3c-8f12-7c00-91a4-000000000001",  
  "stream\_partition": "edufy:payer:ministry-01",  
  "partition\_seq": 42,  
  "period\_key": "2026-11",  
  "occurred\_at": "2026-11-15T10:12:04Z",  
  "quantity": 300,  
  "unit": "token",  
  "origin\_fact\_id": "019a9b3c-8f12-7c00-91a4-000000000001",  
  "origin\_contract\_id": "contract-ministry-b-2026",  
  "origin\_payer\_id": "ministry-01",  
  "origin\_pricing\_version\_ref": "price-ai-overage-v1",  
  "dimensions": {  
    "beneficiary\_ref": "school:b",  
    "usage\_context": "school\_lesson",  
    "feature\_key": "ai\_tutor\_tokens"  
  }  
}

JSON  
{  
  "schema": "usage.fact.v2",  
  "stream": "normalized\_net\_billable",  
  "event\_kind": "signed\_adjustment",  
  "event\_uuid": "019a9b99-1122-7c00-91a4-000000000002",  
  "idempotency\_key": "tariffler:adj:019a9b99-1122-7c00-91a4-000000000002",  
  "stream\_partition": "edufy:payer:ministry-01",  
  "partition\_seq": 43,  
  "period\_key": "2026-11",  
  "occurred\_at": "2026-11-15T10:12:04Z",  
  "recorded\_at": "2026-12-03T08:00:00Z",  
  "quantity\_delta": \-50,  
  "unit": "token",  
  "origin\_fact\_id": "019a9b3c-8f12-7c00-91a4-000000000001",  
  "origin\_contract\_id": "contract-ministry-b-2026",  
  "origin\_payer\_id": "ministry-01",  
  "origin\_pricing\_version\_ref": "price-ai-overage-v1",  
  "reason": "provider\_reconciliation\_revision"  
}

JSON  
{  
  "schema": "billing.window\_ready.v1",  
  "stream\_partition": "edufy:payer:ministry-01",  
  "period\_key": "2026-11",  
  "min\_partition\_seq": 1,  
  "max\_partition\_seq": 43,  
  "event\_count": 43,  
  "open\_reservations\_count": 0,  
  "pending\_outbox\_count": 0,  
  "gap\_check\_passed": true,  
  "sealed\_at": "2026-12-01T00:05:00Z"  
}

### **8.3. Обязательные изменения контракта Billium и совместимость старых клиентов**

| Изменение на стороне axiomasoft/billium | Альтернативы | Рекомендация и гарантия совместимости |
| :---- | :---- | :---- |
| **Поддержка единицы token (и при счетах в кредитах — credit)** | (A) Временно маппить token \-\> event в адаптере; (B) Аддитивно добавить token (и credit) в defs.json для нормализованных фактов, метрик и цен; (C) Снять enum-валидацию. | **Вариант B** (A допустим только как временный мост в shadow-режиме). Расширение enum обратно совместимо со всеми клиентами v1, отправляющими 6 прежних единиц (\[ASSUMPTION\] — проверить правила аддитивного расширения в локальном upgrade-map.json15). |
| **HTTP-эндпоинт для usage.fact.v2** | Оставить v2 только во встроенном PHP API vs открыть v2 на HTTP API. | **Открыть usage.fact.v2 по HTTP** с поддержкой normalized\_net\_billable и Idempotency-Key \+ request\_fingerprint (409/422)69, сохранив параллельную работу usage.fact.v1 для существующих клиентов. |
| **Знаковые корректировки без 24ч ограничения** | Отмена только за 24 ч (как в Stripe MeterEventAdjustment92) vs неограниченные знаковые корректировки с origin\_\*. | **Знаковые корректировки с origin\_fact\_id, origin\_contract\_id, origin\_payer\_id, origin\_pricing\_version\_ref**, выпускаемые отдельной корректирующей строкой без изменения закрытого счёта (принцип Kill Bill23). |
| **Округление на уровне агрегированной строки счёта** | Округлять копейки на каждом событии vs суммировать точно и округлять итоговую строку. | **Округление на агрегированной строке счёта** по фиксированному правилу (253 токена \= 50.6 коп. в S7-край B68). |

## **9\. План перехода Edufy, стоп-критерии и политика видимости**

### **9.1. Маппинг сущностей Edufy (a2d9cf7440ce) и 4-фазное переключение**

По \[OWNER\], в Edufy уже существуют домены Identity, School, Government и модуль Commerce/Billing с правами на ИИ-агентов, грантами ai\_credits (1 кредит \= 10 000 минимальных единиц), кредитным журналом, резервированием с удержанием при неизвестном результате и согласием на постоплату. Переключение прав/квот и денежных расчётов разводится по времени41.

Фрагмент кода  
flowchart LR  
  P0\["Фаза 0: Backfill & Watermark\<br/\>(сверка остатков 1:1, допуск \= 0 мин. ед.)"\]  
  P1\["Фаза 1: Теневой режим прав/квот\<br/\>(боевой \= legacy, Tariffler пишет diff)"\]  
  P2\["Фаза 2: Cutover прав/квот\<br/\>(боевой \= Tariffler, деньги \= legacy)"\]  
  P3\["Фаза 3: Теневой Billium \>= 1 мес.\<br/\>(проверка S7, S9, S12, возвратов)"\]  
  P4\["Фаза 4: Волновой Cutover денег\<br/\>(пилот \-\> когорты \-\> все \+ план отката)"\]

  P0 \--\>\|"0 расхождений"\| P1  
  P1 \--\>\|"0 стоп-критериев"\| P2  
  P2 \--\>\|"legacy резервы закрыты"\| P3  
  P3 \--\>\|"0 коп. diff по каждой строке"\| P4

| Текущая сущность Edufy (\[OWNER\]) | Целевая сущность Tariffler / Billium | Правило переноса и верификации |
| :---- | :---- | :---- |
| Права на ИИ-агентов | tariffler\_plan\_versions \+ tariffler\_assignments | Фиксация неизменяемого снимка действующих условий и valid\_range. |
| Гранты ai\_credits | tariffler\_grants в tariffler\_pools | Хранение в BIGINT минимальных единиц (credits \* 10 000\) с переносом priority, expires\_at, source\_contract\_ref. |
| Остатки кредитного журнала | Проводка migration\_opening\_balance в tariffler\_ledger\_entries | Построчная сверка по каждому пулу на общем committed watermark72 (допуск \= 0 мин. ед.). |
| Согласия на постоплату и потолки | tariffler\_coverage\_links (overage\_consent\_id, overage\_cap\_units) | Явная проверка статуса согласия; без согласия строго overage\_cap\_units \= 0\. |
| Денежные счета и акты | Billium (tariffler\_billing\_outbox) | Переключается только в Фазе 4 после минимум 1 полного расчётного месяца теневого прогона72. |

**Правила границы T\_cutover (открытые резервы и возвраты):**

> 1. **Открытые legacy-резервы:** все резервы помечаются source\_engine IN ('legacy', 'tariffler'). Резервы, открытые до T\_cutover, финализируются и сверяются строго в legacy-движке, после чего их фактическое списание переносится идемпотентной корректирующей проводкой (idempotency\_key \= "legacy\_res:{id}") в баланс целевого пула Tariffler.  
> 2. **Возвраты и корректировки прошлых счетов:** корректировка счёта, выставленного legacy Billing, всегда выполняется в legacy Billing (Billium не корректирует чужие документы). Если при возврате нужно восстановить неистёкшую квоту в Tariffler, выпускается компенсирующий грант с полем source\_contract\_ref \= "legacy\_refund:{invoice\_id}".  
> 3. **Структура записи теневого diff (Фаза 1):** для каждого запроса логируется {request\_id, watermark, legacy\_allowed, tariffler\_allowed, reason\_diff, legacy\_pool\_id, tariffler\_pool\_id, included\_diff\_min\_units, overage\_diff\_min\_units, payer\_diff} — сверка выполняется **по каждой записи**, а не только по суммам72.

### **9.2. Нулевые стоп-критерии перехода и матрица видимости**

Переход автоматически блокируется при срабатывании **любого** критерия72:

> 1. \> 0 случаев ошибочного разрешения доступа (Tariffler выдал ALLOWED при локальном DENY, отозванном родстве S2 или пустом usage\_context S5).  
> 2. \> 0 случаев начисления billable\_overage \> 0 без активного согласия или выше overage\_cap\_units.  
> 3. \> 0 расхождений по origin\_payer\_id или origin\_contract\_ref (включая S4 и ретрокоррекцию S7).  
> 4. Расхождение остатка \> 0 минимальных единиц (0.0001 кредита) на любом пуле или \> 0 копеек на любой строке теневого счёта Billium против legacy после согласованного округления72.  
> 5. Любой неразобранный пробел partition\_seq в outbox, превышение SLA по доле зависших open/pending\_reconciliation резервов или выход p99 задержки reserve() за утверждённый бюджет.

| Роль | Разрешённые к просмотру сведения | Строго запрещённые сведения |
| :---- | :---- | :---- |
| **Семья** (подтверждённый родитель/опекун в Identity) | Свой семейный пул, гранты, детализация home\_study своих детей, свои счета; по school\_lesson — только булев флаг наличия школьного покрытия. | Объём и остаток пула министерства, договорные цены школы/министерства, данные чужих детей; для отозванного взрослого (S2) — полный запрет просмотра с даты отзыва. |
| **Школа** (авторизованный админ через AzGuard) | Свои платные тарифы, свой сублимит или выделенный пул по программе министерства, расход school\_lesson своих учеников, свой потолок и счета за школьный перелимит. | Домашние занятия и оплаты семей (home\_study), траты и остатки других школ в общем пуле министерства, закупочные договорные цены министерства. |
| **Министерство** (Government) | Свои региональные пулы, выданные гранты, суммарный расход и разрез по подведомственным школам в своей юрисдикции на дату D, свои счета и корректировки (S7). | Расходы частных школ на самооплате (S4), счета школ за их собственный перелимит (если иное не закреплено договором), любая домашняя активность и платежи семей. |

## **10\. Порядок дальнейшей детализации плана для Codex**

К этапу написания кода, миграций и прогона тестов переходить только после последовательного закрытия шагов 0-6.

### **Шаг 0 (блокирующий): локальная сверка 7 файлов экосистемы (\[ASSUMPTION\] \-\> verified)**

| Репозиторий и файл | Что именно проверить Codex локально | Влияние на спецификацию Tariffler |
| :---- | :---- | :---- |
| axiomasoft/packman docs/reference/installation.md16 | Точный механизм lockstep-сборки, тегирования и публикации нескольких пакетов монорепозитория. | Финализирует CI/CD-раздел (PKG-02). |
| axiomasoft/packman packages/plugins/src/Contracts/Registry/ExtensionPlugin.php17 | Точная сигнатура интерфейса плагина, методы регистрации миграций/провайдеров/версий. | Согласует SPI реестра плагинов ядра (PKG-02, PKG-03). |
| axiomasoft/azguard docs/guides/tenants-and-scopes.md20 | Модель scopes, границ полномочий пользователя внутри tenant и кросс-тенантных вызовов. | Финализирует адаптер AuthorityVerifier и границы видимости (COV-02, EDU-02). |
| axiomasoft/tenant docs/architecture/laravel-profiles.md19 | Способ переключения landlord/tenant соединений и проброс изоляции в фоновые очереди. | Подтверждает config('tariffler.connection') и интеграцию Context в очередях (COV-04). |
| axiomasoft/billium docs/requirements.md21 | Точные требования к gross\_usage vs normalized\_net\_billable, коррекциям, идемпотентности и полноте окна. | Уточняет BIL-01, BIL-02, BIL-03. |
| axiomasoft/billium spec/revisions/2026-10/schema/common/defs.json15 | Точные enum-определения единиц, денег, метрик, цен и форматов идентификаторов. | Формирует точный PR/RFC на добавление token (и credit) (BIL-02). |
| axiomasoft/billium spec/revisions/2026-10/upgrade-map.json18 | Политика совместимости версий, правила аддитивных/breaking изменений v1 \-\> v2. | Подтверждает обратную совместимость старых v1-клиентов (BIL-02). |

### **Шаги 1-6: последовательная сборка финальных артефактов плана**

> 1. **Заморозка 4 ADR:**  
   * ADR-001: трёхзвенные границы (AI Gateway / Tariffler / Billium) и CanonicalTokenUsage;  
   * ADR-002: DAG монорепозитория, lockstep-релизы, PHP 8.4/8.5 SPI-контракты и дисциплина Expand-Migrate-Contract;  
   * ADR-003: центральная (landlord) БД PostgreSQL (16+/18+), DDL-инварианты, порядок блокировок и append-only журнал;  
   * ADR-004: RFC изменений контракта Billium (token/credit, HTTP usage.fact.v2, origin\_\* знаковые корректировки, window\_ready, округление на строке счёта).  
> 2. **Детализация ядра axiomasoft/tariffler:** финализировать DDL 6 таблиц ядра, автомат draft \-\> published \-\> retired с content\_hash, 4-значный RuleState и минимальный API проверки прав для S1 без расширений.  
> 3. **Детализация tariffler-sponsorship:** финализировать 5-шаговый CoverageResolver, шкалу scope\_specificity, fail-closed отказы (CONTEXT\_REQUIRED, AUTHORITY\_REVOKED, LOCAL\_BLOCK, AMBIGUOUS\_COVERAGE), раздельные included\_funding/overage\_funding и политику видимости.  
> 4. **Детализация tariffler-quotas:** финализировать SQL-шаблоны TX1 (reserve) и TX2 (commit), Reverse Waterfall (S7), limit\_slot и gauge\_time\_weighted (S11), tariffler\_billing\_outbox с плотным partition\_seq, re-drive и window\_ready (S12), а также Replay Verification.  
> 5. **Детализация tariffler-testkit:** перевести таблицу раздела 7.2 (S1-S12) в спецификацию исполняемых тест-кейсов на реальном PostgreSQL, добавив тесты конкурентных гонок (100+ параллельных соединений), тесты выживания открытых резервов при миграции v1-\>v2 и проверку SQL-триггеров неизменяемости.  
> 6. **Детализация миграции Edufy и адаптера Billium:** описать процедуру backfill с watermark, схему shadow-diff логирования, автоматические алерты на 5 стоп-критериев, обработку открытых legacy-резервов и возвратов на границе T\_cutover, а также пошаговый чеклист отката каждой волны.

#### **Источники**

> 1. Release Notes \| Laravel 13.x \- The clean stack for Artisans and agents, [https\://laravel.com/framework/docs/releases](https://laravel.com/framework/docs/releases)  
> 2. Laravel Version Support Dates and PHP Compatibility (2026), [https\://larasoft.io/resources/laravel-version-support/](https://larasoft.io/resources/laravel-version-support/)  
> 3. Documentation: 19: 5.7. Temporal Tables \- PostgreSQL, [https\://www\.postgresql.org/docs/19/ddl-temporal-tables.html](https://www.postgresql.org/docs/19/ddl-temporal-tables.html)  
> 4. Documentation: 18: E.7. Release 18 \- PostgreSQL, [https\://www\.postgresql.org/docs/18/release-18.html](https://www.postgresql.org/docs/18/release-18.html)  
> 5. Laravel AI SDK \| Laravel 13.x \- The clean stack for Artisans and agents, [https\://laravel.com/framework/docs/ai-sdk](https://laravel.com/framework/docs/ai-sdk)  
> 6. Streamed LLM Responses Hide Their Token Count. Where Usage, [https\://dev.to/gabrielanhaia/streamed-llm-responses-hide-their-token-count-where-usage-lives-in-3-typescript-apis-5hg2](https://dev.to/gabrielanhaia/streamed-llm-responses-hide-their-token-count-where-usage-lives-in-3-typescript-apis-5hg2)  
> 7. OpenAI Usage API and Costs API: Pull Your Spend Programmatically, [https\://useweckr.com/how-to/openai-usage-cost-api](https://useweckr.com/how-to/openai-usage-cost-api)  
> 8. Usage and Cost API \- Claude Platform Docs, [https\://platform.claude.com/docs/en/manage-claude/usage-cost-api](https://platform.claude.com/docs/en/manage-claude/usage-cost-api)  
> 9. GitHub \- CMDevRG/ledgerd: A double-entry accounting ledger in Go, [https\://github.com/CMDevRG/ledgerd](https://github.com/CMDevRG/ledgerd)  
> 10. Deterministic Execution and Margin Enforcement in Financial, [https\://www\.techrxiv.org/doi/pdf/10.36227/techrxiv.176827209.92538217](https://www.techrxiv.org/doi/pdf/10.36227/techrxiv.176827209.92538217)  
> 11. Transactional Outbox Is Easy. Preserving Event Order Under Failure, [https\://medium.com/engineering-playbook/transactional-outbox-is-easy-preserving-event-order-under-failure-is-the-hard-part-05392abbb4ba](https://medium.com/engineering-playbook/transactional-outbox-is-easy-preserving-event-order-under-failure-is-the-hard-part-05392abbb4ba)  
> 12. Build a Message Pipeline That Never Drops a Message \- Amit Das, [https\://amit-das.com/blog/outbox-postgres-redis/](https://amit-das.com/blog/outbox-postgres-redis/)  
> 13. Implementing Webhook Idempotency with a Transactional Inbox, [https\://tomodahinata.com/en/blog/webhook-idempotency-transactional-inbox-postgresql-guide](https://tomodahinata.com/en/blog/webhook-idempotency-transactional-inbox-postgresql-guide)  
> 14. Enforce Usage Limits Where the Usage Happens \- OpenMeter, [https\://openmeter.io/blog/enforce-limits-where-usage-happens](https://openmeter.io/blog/enforce-limits-where-usage-happens)  
> 15. [https\://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/schema/common/defs.json](https://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/schema/common/defs.json)  
> 16. [https\://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/docs/reference/installation.md](https://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/docs/reference/installation.md)  
> 17. [https\://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/packages/plugins/src/Contracts/Registry/ExtensionPlugin.php](https://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/packages/plugins/src/Contracts/Registry/ExtensionPlugin.php)  
> 18. [https\://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/upgrade-map.json](https://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/upgrade-map.json)  
> 19. [https\://github.com/axiomasoft/tenant/blob/6325c62d5a9c0afe1f7bce769b32b7b24c726294/docs/architecture/laravel-profiles.md](https://github.com/axiomasoft/tenant/blob/6325c62d5a9c0afe1f7bce769b32b7b24c726294/docs/architecture/laravel-profiles.md)  
> 20. [https\://github.com/axiomasoft/azguard/blob/42bdb639d3ab4ea2571c3026113cac7727c88b18/docs/guides/tenants-and-scopes.md](https://github.com/axiomasoft/azguard/blob/42bdb639d3ab4ea2571c3026113cac7727c88b18/docs/guides/tenants-and-scopes.md)  
> 21. [https\://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/docs/requirements.md](https://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/docs/requirements.md)  
> 22. Laravel Subby, [https\://bpuig.github.io/laravel-subby/v6.x/](https://bpuig.github.io/laravel-subby/v6.x/)  
> 23. Billing Glossary: 37 Terms Explained \| Kill Bill, [https\://killbill.io/glossary](https://killbill.io/glossary)  
> 24. getlago/lago: Open Source Metering and Usage Based Billing API, [https\://github.com/getlago/lago](https://github.com/getlago/lago)  
> 25. getlago/lago-api: Open Source Metering and Usage Based Billing, [https\://github.com/getlago/lago-api](https://github.com/getlago/lago-api)  
> 26. GitHub \- ishandutta2007/Awesome-Revenue-Recognition-Software, [https\://github.com/ishandutta2007/Awesome-Revenue-Recognition-Software](https://github.com/ishandutta2007/Awesome-Revenue-Recognition-Software)  
> 27. [https\://github.com/openmeterio/openmeter](https://github.com/openmeterio/openmeter)  
> 28. killbill/LICENSE at master \- GitHub, [https\://github.com/killbill/killbill/blob/master/LICENSE](https://github.com/killbill/killbill/blob/master/LICENSE)  
> 29. killbill/killbill: Open-Source Subscription Billing & Payments Platform, [https\://github.com/killbill/killbill](https://github.com/killbill/killbill)  
> 30. bpuig/laravel-subby: Laravel Plan and Subscriptions manager., [https\://github.com/bpuig/laravel-subby](https://github.com/bpuig/laravel-subby)  
> 31. Laravel Subscriptions \| Assembly Line, [https\://assemblyline.org/software/laravelcm/laravel-subscriptions](https://assemblyline.org/software/laravelcm/laravel-subscriptions)  
> 32. revoltify/subscriptionify: Feature-based subscription management for, [https\://github.com/revoltify/subscriptionify](https://github.com/revoltify/subscriptionify)  
> 33. GitHub \- laravel/pennant: A simple, lightweight library for managing, [https\://github.com/laravel/pennant](https://github.com/laravel/pennant)  
> 34. Kill Bill \- GitHub, [https\://github.com/killbill](https://github.com/killbill)  
> 35. Laravel Pennant \- The clean stack for Artisans and agents \- Laravel, [https\://laravel.com/framework/docs/pennant](https://laravel.com/framework/docs/pennant)  
> 36. Laravel Release Cycle: Versions, Support Policy, and Dates, [https\://laravel-news.com/laravel-releases](https://laravel-news.com/laravel-releases)  
> 37. Free Stack Check: PHP and Laravel Support Dates \- Peretz.Agency, [https\://peretz.agency/blog/stack-check-php-laravel-support-dates](https://peretz.agency/blog/stack-check-php-laravel-support-dates)  
> 38. BcMath\\Number \- Manual \- PHP, [https\://www\.php.net/manual/en/class.bcmath-number.php](https://www.php.net/manual/en/class.bcmath-number.php)  
> 39. New Features \- Manual \- PHP, [https\://www\.php.net/manual/en/migration84.new-features.php](https://www.php.net/manual/en/migration84.new-features.php)  
> 40. Changelog \| FinAegis, [https\://finaegis.org/changelog](https://finaegis.org/changelog)  
> 41. PHP 8 Versionen Vergleich 2026: 8.0 bis 8.6 \- Never Code Alone, [https\://nevercodealone.de/de/glossare/php-glossar/php-8-versionen-vergleich-features-8-0-bis-8-6-2026](https://nevercodealone.de/de/glossare/php-glossar/php-8-versionen-vergleich-features-8-0-bis-8-6-2026)  
> 42. Entitlements for Stripe: How Schematic Manages Them, [https\://schematichq.com/blog/entitlements-for-stripe](https://schematichq.com/blog/entitlements-for-stripe)  
> 43. Hierarchical Accounts Tutorial \- Kill Bill Documentation, [https\://docs.killbill.io/latest/ha](https://docs.killbill.io/latest/ha)  
> 44. How Database-per-Tenant Multi-Tenancy Works in Laravel (Central, [https\://dev.to/eramitgupta/how-database-per-tenant-multi-tenancy-works-in-laravel-central-vs-tenant-4f4p](https://dev.to/eramitgupta/how-database-per-tenant-multi-tenancy-works-in-laravel-central-vs-tenant-4f4p)  
> 45. Laravel Multi-Tenancy 2026: Complete Multi-Tenant SaaS Guide, [https\://laracopilot.com/blog/laravel-multi-tenancy-saas-guide/](https://laracopilot.com/blog/laravel-multi-tenancy-saas-guide/)  
> 46. Context \| Laravel 13.x \- The clean stack for Artisans and agents, [https\://laravel.com/framework/docs/context](https://laravel.com/framework/docs/context)  
> 47. [https\://www\.postgresql.org/docs/current/ddl-constraints.html](https://www.postgresql.org/docs/current/ddl-constraints.html)  
> 48. Documentation: 19: 8.14. JSON Types \- PostgreSQL, [https\://www\.postgresql.org/docs/current/datatype-json.html](https://www.postgresql.org/docs/current/datatype-json.html)  
> 49. Double-Entry Ledger Schema: Zero-Drift Balance Architecture, [https\://tanhdev.com/series/core-banking-architecture/part-1-double-entry-ledger-schema/](https://tanhdev.com/series/core-banking-architecture/part-1-double-entry-ledger-schema/)  
> 50. [https\://www\.postgresql.org/docs/current/explicit-locking.html](https://www.postgresql.org/docs/current/explicit-locking.html)  
> 51. 18: F.8. btree\_gist — GiST operator classes with B-tree behavior, [https\://www\.postgresql.org/docs/current/btree-gist.html](https://www.postgresql.org/docs/current/btree-gist.html)  
> 52. [https\://www\.postgresql.org/docs/current/rangetypes.html](https://www.postgresql.org/docs/current/rangetypes.html)  
> 53. Laravel 12: What's New From 12.0 to 12.20 \- Medium, [https\://medium.com/@dario.durzo/laravel-12-whats-new-from-12-0-to-12-19-1ea878e66c16](https://medium.com/@dario.durzo/laravel-12-whats-new-from-12-0-to-12-19-1ea878e66c16)  
> 54. Documentation: 19: SELECT \- PostgreSQL, [https\://www\.postgresql.org/docs/current/sql-select.html](https://www.postgresql.org/docs/current/sql-select.html)  
> 55. Prompt caching \- GreenPT Docs, [https\://docs.greenpt.ai/prompt-caching](https://docs.greenpt.ai/prompt-caching)  
> 56. Google Gemini \- Stigg Documentation, [https\://docs.stigg.io/documentation/ai-agents/providers/gemini](https://docs.stigg.io/documentation/ai-agents/providers/gemini)  
> 57. Generating content \- Gemini API \| Google AI Studio, [https\://ai.google.dev/api/generate-content?\_gl=1\*1wkkuyr\*\_up\*MQ..\*\_ga\*ODU2NjEzNjIyLjE3MzcwMTMxMDM.\*\_ga\_P1DBVKWT6V\*MTczNzAxMzEwMy4xLjAuMTczNzAxMzEyMC4wLjAuMjEyMTYzNDU1OQ..](https://ai.google.dev/api/generate-content?_gl=1*1wkkuyr*_up*MQ..*_ga*ODU2NjEzNjIyLjE3MzcwMTMxMDM.*_ga_P1DBVKWT6V*MTczNzAxMzEwMy4xLjAuMTczNzAxMzEyMC4wLjAuMjEyMTYzNDU1OQ..)  
> 58. Prompt caching \- Claude Platform Docs, [https\://platform.claude.com/docs/en/build-with-claude/prompt-caching](https://platform.claude.com/docs/en/build-with-claude/prompt-caching)  
> 59. spaanproductions/laravel-ai-usage — Laravel Package \| Larablocks, [https\://larablocks.com/package/spaanproductions/laravel-ai-usage](https://larablocks.com/package/spaanproductions/laravel-ai-usage)  
> 60. \[Streaming\] Token usage not returned when stream is aborted mid, [https\://github.com/openai/openai-openapi/issues/539](https://github.com/openai/openai-openapi/issues/539)  
> 61. 5.4 — Cost and Token Management \| AI Cert Guides, [https\://claudecertificationguide.com/ccdv-f/learn/5-model-selection-optimisation/5-4-cost-token-management](https://claudecertificationguide.com/ccdv-f/learn/5-model-selection-optimisation/5-4-cost-token-management)  
> 62. Continuous Consumption Discounts \- Oracle Help Center, [https\://docs.oracle.com/en-us/iaas/Content/Billing/Concepts/pricing-offers-and-commitments.htm](https://docs.oracle.com/en-us/iaas/Content/Billing/Concepts/pricing-offers-and-commitments.htm)  
> 63. LLM Cost Tracking per Tenant in Node.js and Postgres \- Medium, [https\://medium.com/@khawaja.muhammad.mushood/llm-cost-tracking-per-tenant-in-node-js-and-postgres-f39d1777f8bb](https://medium.com/@khawaja.muhammad.mushood/llm-cost-tracking-per-tenant-in-node-js-and-postgres-f39d1777f8bb)  
> 64. Usage-Based Billing: API Calls, Storage, Seats and Close \- Gruv, [https\://gruv.ai/blog/usage-based-billing-platforms-meter-charge-api-calls-storage-seats](https://gruv.ai/blog/usage-based-billing-platforms-meter-charge-api-calls-storage-seats)  
> 65. Engineering the Forge Billing Platform for Reliability and Scale, [https\://www\.atlassian.com/blog/how-we-build/engineering-the-forge-billing-platform-for-reliability-and-scale](https://www.atlassian.com/blog/how-we-build/engineering-the-forge-billing-platform-for-reliability-and-scale)  
> 66. Subscriptionify: Feature-Based Subscription Management for Laravel, [https\://laravel-news.com/subscriptionify](https://laravel-news.com/subscriptionify)  
> 67. Idempotency Key and Transactional Outbox: The Exactly-Once Myth, [https\://www\.techtriber.com/blog/idempotency-key-outbox-pattern-exactly-once](https://www.techtriber.com/blog/idempotency-key-outbox-pattern-exactly-once)  
> 68. [unknown\_url](http://docs.google.com/unknown_url)  
> 69. Idempotency-Key \- Expert Guide to HTTP headers, [https\://http.dev/idempotency-key](https://http.dev/idempotency-key)  
> 70. Idempotency keys: how payment systems avoid charging you twice, [https\://medium.com/@jitinbahri/idempotency-keys-how-payment-systems-avoid-charging-you-twice-32d87aeb7586](https://medium.com/@jitinbahri/idempotency-keys-how-payment-systems-avoid-charging-you-twice-32d87aeb7586)  
> 71. Idempotency-Key middleware for Rack and Rails APIs ... \- GitHub, [https\://github.com/bharat3645/idempotent-rack](https://github.com/bharat3645/idempotent-rack)  
> 72. Data Warehouse Migration Project Plan and Cutover Checklist, [https\://uvik.net/blog/data-warehouse-migration-checklist/](https://uvik.net/blog/data-warehouse-migration-checklist/)  
> 73. llms.txt \- Getlago, [https\://getlago.com/llms.txt](https://getlago.com/llms.txt)  
> 74. [https\://getlago.com/docs/guide/events/real-time-usage](https://getlago.com/docs/guide/events/real-time-usage)  
> 75. nafiswatsiq/subbase — Laravel Package \- Larablocks, [https\://larablocks.com/package/nafiswatsiq/subbase](https://larablocks.com/package/nafiswatsiq/subbase)  
> 76. rinvex/laravel-subscriptions: ⚠️ \[ABANDONED\] Rinvex ... \- GitHub, [https\://github.com/rinvex/laravel-subscriptions](https://github.com/rinvex/laravel-subscriptions)  
> 77. Crumbls Subscriptions \- Documentation, [https\://documentation.crumbls.com/subscriptions/1](https://documentation.crumbls.com/subscriptions/1)  
> 78. README.md \- laravelcm/laravel-subscriptions \- GitHub, [https\://github.com/laravelcm/laravel-subscriptions/blob/main/README.md](https://github.com/laravelcm/laravel-subscriptions/blob/main/README.md)  
> 79. Getting class create\_plan\_features\_table not found? ▷ Download, [https\://php-download.com/package/laravelcm/laravel-subscriptions/file/database/migrations/create\_plan\_features\_table.php](https://php-download.com/package/laravelcm/laravel-subscriptions/file/database/migrations/create_plan_features_table.php)  
> 80. laravel/pennant \- Packagist.org, [https\://packagist.org/packages/laravel/pennant](https://packagist.org/packages/laravel/pennant)  
> 81. Usage Deduplication is Challenging \| OpenMeter by Kong, [https\://openmeter.io/blog/usage-deduplication](https://openmeter.io/blog/usage-deduplication)  
> 82. Grant \| OpenMeter by Kong, [https\://openmeter.io/docs/billing/entitlements/grant](https://openmeter.io/docs/billing/entitlements/grant)  
> 83. Creating Meters \| OpenMeter by Kong, [https\://openmeter.io/docs/metering/guides/creating-meters](https://openmeter.io/docs/metering/guides/creating-meters)  
> 84. Open Source Billing Software: Why It Matters \| Kill Bill, [https\://killbill.io/about-open-source-software](https://killbill.io/about-open-source-software)  
> 85. Kill Bill Overview: Open-Source Billing and Payments, [https\://killbill.io/overview](https://killbill.io/overview)  
> 86. Invoice Examples \- Kill Bill Documentation, [https\://docs.killbill.io/latest/invoice\_examples](https://docs.killbill.io/latest/invoice_examples)  
> 87. Create a billing meter event \| Stripe API Reference, [https\://docs.stripe.com/api/billing/meter-event/create](https://docs.stripe.com/api/billing/meter-event/create)  
> 88. The Billing Meter object \| Stripe API Reference, [https\://docs.stripe.com/api/billing/meter/object](https://docs.stripe.com/api/billing/meter/object)  
> 89. Create a billing meter \| Stripe API Reference, [https\://docs.stripe.com/api/billing/meter/create](https://docs.stripe.com/api/billing/meter/create)  
> 90. The Credit Grant object \| Stripe API Reference, [https\://docs.stripe.com/api/billing/credit-grant/object](https://docs.stripe.com/api/billing/credit-grant/object)  
> 91. Entitlements \- Stripe Documentation, [https\://docs.stripe.com/billing/entitlements?dashboard-or-api=api](https://docs.stripe.com/billing/entitlements?dashboard-or-api=api)  
> 92. Create a billing meter event adjustment \| Stripe API Reference, [https\://docs.stripe.com/api/billing/meter-event-adjustment/create](https://docs.stripe.com/api/billing/meter-event-adjustment/create)  
> 93. Pricing Optimization — Agent Skill \- skills.ws, [https\://www\.skills.ws/skills/pricing-optimization](https://www.skills.ws/skills/pricing-optimization)  
> 94. getlago/lago-go-client \- GitHub, [https\://github.com/getlago/lago-go-client](https://github.com/getlago/lago-go-client)  
> 95. Welcome to Lago \- Getlago, [https\://getlago.com/docs/guide/introduction/welcome-to-lago](https://getlago.com/docs/guide/introduction/welcome-to-lago)  
> 96. [https\://getlago.com/docs/guide/events/ingesting-usage](https://getlago.com/docs/guide/events/ingesting-usage)  
> 97. The wallet object \- Lago \- Getlago, [https\://getlago.com/docs/api-reference/wallets/wallet-object](https://getlago.com/docs/api-reference/wallets/wallet-object)  
> 98. Prepaid credits and wallets: bill usage against a balance \- Getlago, [https\://getlago.com/docs/guide/wallet-and-prepaid-credits/overview](https://getlago.com/docs/guide/wallet-and-prepaid-credits/overview)  
> 99. Usage-Based Billing: How It Works, Models & Examples (2026), [https\://getlago.com/blog/usage-based-billing](https://getlago.com/blog/usage-based-billing)  
> 100. BcMath\\Number::add \- Manual \- PHP, [https\://www\.php.net/manual/en/bcmath-number.add.php](https://www.php.net/manual/en/bcmath-number.add.php)  
> 101. Visibility \- Manual \- PHP, [https\://www\.php.net/manual/en/language.oop5.visibility.php](https://www.php.net/manual/en/language.oop5.visibility.php)  
> 102. Основные функции PHP 8.5, [https\://www\.php.net/releases/8.5/ru.php](https://www.php.net/releases/8.5/ru.php)  
> 103. PHP: PHP 8.5 Release Announcement, [https\://www\.php.net/releases/8.5/en.php](https://www.php.net/releases/8.5/en.php)  
> 104. README.md \- AI Hub \- GitHub, [https\://github.com/wuwx/ai-hub/blob/main/README.md](https://github.com/wuwx/ai-hub/blob/main/README.md)  
> 105. Ship a Laravel Admin Panel in a Day with Filament 5 and TomatoPHP, [https\://dev.to/fadymondy/ship-a-laravel-admin-panel-in-a-day-with-filament-5-and-tomatophp-36o6](https://dev.to/fadymondy/ship-a-laravel-admin-panel-in-a-day-with-filament-5-and-tomatophp-36o6)  
> 106. TigerBeetle vs PostgreSQL for Financial Ledgers: Debit-Credi, [https\://iotdigitaltwinplm.com/tigerbeetle-vs-postgres-financial-ledger-database-debit-credit-design-2026/](https://iotdigitaltwinplm.com/tigerbeetle-vs-postgres-financial-ledger-database-debit-credit-design-2026/)  
> 107. Nur einmal bitte\! Wie du in Laravel 12 doppelte Daten elegant, [https\://birdapi.de/blog/laravel/nur-einmal-bitte-wie-du-in-laravel-12-doppelte-daten-elegant-vermeidest/drucken?auto=1](https://birdapi.de/blog/laravel/nur-einmal-bitte-wie-du-in-laravel-12-doppelte-daten-elegant-vermeidest/drucken?auto=1)  
> 108. efureev/laravel-support-db — Laravel Package \| Larablocks, [https\://larablocks.com/package/efureev/laravel-support-db](https://larablocks.com/package/efureev/laravel-support-db)  
> 109. Tpetry Laravel Postgresql Enhanced PHP Package, [https\://laravel-news.com/package/tpetry-laravel-postgresql-enhanced](https://laravel-news.com/package/tpetry-laravel-postgresql-enhanced)  
> 110. The Transactional Outbox Pattern, Explained Simply \- LoomLoops, [https\://loomloops.com/post/transactional-outbox-pattern/](https://loomloops.com/post/transactional-outbox-pattern/)  
> 111. Free Bitemporal valid-time and transaction-time practice dataset, [https\://databasesample.com/datasets/bitemporal-valid-time-and-transaction-time-practice-dataset](https://databasesample.com/datasets/bitemporal-valid-time-and-transaction-time-practice-dataset)  
> 112. Looking Forward to Postgres 19: It's About Time \- pgEdge, [https\://www\.pgedge.com/blog/looking-forward-to-postgres-19-its-about-time](https://www.pgedge.com/blog/looking-forward-to-postgres-19-its-about-time)  
> 113. Sanidhyavijay24/pgtime: Temporal tables extension for PostgreSQL, [https\://github.com/Sanidhyavijay24/pgtime](https://github.com/Sanidhyavijay24/pgtime)  
> 114. Create completion \| OpenAI API Reference, [https\://developers.openai.com/api/reference/resources/completions/methods/create/](https://developers.openai.com/api/reference/resources/completions/methods/create/)  
> 115. Rate limits \- Claude Platform Docs, [https\://platform.claude.com/docs/en/api/rate-limits](https://platform.claude.com/docs/en/api/rate-limits)  
> 116. Usage and Cost Analytics API \- Claude Platform Docs, [https\://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api](https://platform.claude.com/docs/en/manage-claude/usage-cost-analytics-api)  
> 117. Gemini API implicit caching returns 0 cached tokens: causes and fixes, [https\://www\.datastudios.org/post/gemini-api-implicit-caching-0-cached-tokens-causes-fixes](https://www.datastudios.org/post/gemini-api-implicit-caching-0-cached-tokens-causes-fixes)  
> 118. Gemini Generate Content API Guide \- Ace Data Cloud, [https\://docs.acedata.cloud/en/guides/gemini/gemini\_generate\_content](https://docs.acedata.cloud/en/guides/gemini/gemini_generate_content)  
> 119. ai/UPGRADE.md at 1.x · laravel/ai \- GitHub, [https\://github.com/laravel/ai/blob/1.x/UPGRADE.md](https://github.com/laravel/ai/blob/1.x/UPGRADE.md)  
> 120. Terms of Service \| Electric, [https\://electric.ax/about/legal/terms](https://electric.ax/about/legal/terms)  
> 121. Meter and Bill the Services You Deliver \- Exivity Core, [https\://exivity.com/products/exivity-core](https://exivity.com/products/exivity-core)  
> 122. Usage-based billing with Stripe: a practical data model \- AppMaster, [https\://appmaster.io/blog/usage-based-billing-stripe-data-model](https://appmaster.io/blog/usage-based-billing-stripe-data-model)

[image1]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAmwAAAAxCAYAAABnGvUlAAAGyElEQVR4Xu3cB4hdRRTG8aPYOzZERKPYsYOoICaooChiRKwIFhQLNizYjYJCrCj2vvZeULFLQLEgduyFBHvDBioqovMxc/LOnn2bTeLm7S77/8HhzUzuvjf3zYV7MjP3mQEAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA0M8auWGc2LHE1Nw4Tu2X6lunOgAAGCa3lpiRG4ewcInncuM4ofNeKDeOU9NyQ3FabgAAYCQcXOLPEi+WeLrEMyW+LbFKPGgMWaHE/rlxCL+VWCq1PVbikxLfWP1efinRV2LFcMxYd1RusM718K/V81aMputByaXGxfuncfnMhm9cTkj1E1MdAIARo5tfpOTl19Q2lqyeG4awZ25oNFu3dKh/agO/q7FssHNR+0WhPtquB42LkspIfV4vtc0Nvc+2qe2sVAcAYETkG/dxJa5LbSPtY6v93KjESyXuLzGhxJ1WZwWdjvHz+a6VJ5e4osTtflCwmtX3zOa3OrMU6b2UtPWC+n6E1b6/W+Iyq4nEqyUeCMcdWuJZq0ubvg9P4+ffwxKhnP2cGxodu0uoj7brQeOiGVC3sdVxWTy0za3pJY5PbQ+lOgAAPbdgiZ9KnFviDKvLS7v3O2L0eK3EIq2sBGbLVt43lJVoeHKyXCjLW6Hsui0LivYu6W+nlLjRatKk76pX1PfHQ1191147uSq0x43y6u/2rbxYiQ+tLhE/P/OI/p7MDda5HjSLpetBx/j1oM9fs5VHks5T4+/joqR1uNxt9T8B0depDgBAz2nWJs4onF7in1DPLijxgQ1cNuqFV0L5Eutslt/LOk/07WydJG2ZUJbXQ9nl2RQ3rcTnof5VKPeC+n5eqMe+Xx7KSqJOKnGl1XONybbGSHvwBhuru3KDDbwexK+HidZ/qbQbjcuDuXGY5XHZItQHc1+JM3NjF9da3RsX/W11xhUAgBGjhw3mC3XtA+q2fCZrt1cd3y35mR0rWWeJrlv4DFE36qtTYrBAKythUzIh+pkK778vB7pufc4/5eD0d4enei+p75r1dIMlbLFfKuu78O9Fs2taWn1k5hH9dZthy9eDxM8YKmHT589Lu9rAcckJ1v+h2bWccA62dAwAQE/sbf1vxsu2+s2trlmJ5Ut8317Xbe0SEwglSXJ9e32hxJGtPFyURLwf6vosfyDgoBI7tbIeIPBzWjWURUuEmfZ9bZobrS4LxlkVfx+d12ah/nB71fFKlLRUJ3FfnRKKQ0JdbitxbGqL1PdLW1nnHvveZ539Wt4PLYGqrOVB9fvoEk+1f3vUOsl29ENusIHXw9XWuR5ES6VystU+zGj1vvaqsZC3rS6vHtPqE61eQ1pm9T1hfqzTZ2tv4qzoGsjjcovVcYnL4Te1V10jGhf9e19r88+IM3XuoxKHpbZuex8BAOiJA63e3HyGQqEb2A7hGO1X0sZ3zTBsYN0TtiVLXGz1RqyN/eKJxnDSjVp91Z6ll1v5S6szZHpi8HerS4h/tH9Tv5VoqqxZo61a+Z0SG1p/cQ+Ulll1vnq/OHOj/VKq6321yd2XSLXXTfTe2l+nJOeUEm+0dskzNnJOiTtyYxD7riVo77uf+xcl9rGa9Cix1hgoCZxu9XvwsdW4eTmLbboe9P75ergnHCM+u6fkSMvPP1ode38owZOwG9rr5lYTrPgjtPoM/c2FoU209NotiRIfF++fJ4Ial/esjov4uCjRFI2JQmPc19r8nPRzLpnePy+x8tMeAIBRzWdWdKPUbNz64d90k3S+cd+Tl6GWzUYb7VFaOTfOwibWSSyUnIlu9FrGVMIkmtU6u5WVxHTbL6bfPBtJ3vc54deEEkTNXvksnRJV8YRND4hoZtCT923aq/hSbF561Xv4DN7c8nHxhG1Rq+OiWbO+1nZve/2rvUZ51nM4H2gAAGCe0GyOZoI0W6LZoGuszozoxqrZND2AILoBatO7lgonWf0JjrFEyZQ27s8uzSZpVk+zTNOsbtRXwna+1Sc7lahNsbpMqxkgX6rzJWNRsjJcP/Y6tzTzpJnHOaEfllVSpoRNNObaa3dqiT2sLhHv1tr0XShhm2A1EdPf6DO1NKrrRX8TKdGflNrmhL5PHxcljBqXqVbH5YkSb1rto5aXt7M6Jp5Uy1rWeQrZaWkXAACMEuvkhnFisvHDsO6AVI/LuAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAADGgv8A/XFeJRzIdYMAAAAASUVORK5CYII=>

[image2]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAADcAAAAVCAYAAADiv3Z7AAACcElEQVR4Xu2WW4iNURzFlwaDIkJuLyOSUG6hJEQkRVLePAnDwzSKcoviQbmXa4oMIuX6QLm8EMmtmBeKpFxLcnmheGCt1t7Nd/YZNSbnNF/Oql9n7/3/zvfttff+772BiiqqqKISaTy5Tt6RX+RJqEdehd+J8Q951AnYXL+kfRD5Tj6RnkksN3pJ7qeNQfdg4+PSQB40Au789jRAjYVjT0lVEsuFVsAGpmXaOpIl5AO5SYZkYrnSZdjcebKLbCBHyWeyKfNcNZlABmfa2rS6wBvGxTRATSU/yfFQn0Juk53xgRaqHdlIDsL/V70smgnPmpZmc7oLx4eGumb1b83NgHfjAeQUymhuK9z5kWkg6D0cj0uxNeYWk31pYzl0BzbQnBbCxnSIR60jt8hqspmcIT1CrC85TbaQ/aQPGUYukIfwwLQno8gleHc+QoaTGnIDPo62kQeke3h+Lzw4u+FLR4vUH+78yaS9A6kn3+AzTs9FrYWXWNQa+OOS8nZWKC8ih0N5KWkI5U7kGRkY6qPJi9CunNY3e8ED0Y2shAdL0up5Hsp/1Bg4l37A5t6g8Mqlj18jy1F8tslcdonNIa9JV/hdcbfdAc+elDU3G8Ud/Apf7yaRR0lMK+sc/E6h/nUueOIfKjU3l7wlvWFzWoapatFkbh58X43SjGlHng6bS29Jj8mypK1kkrljmbpmKt5srpK6UNaOuD6U1bmGUFZ+foQHQ5oPz6RmYzKKzekdZzN15brO25JI5lbBObUHNqfRl5Qr2mAOwBuPlr82gCukEU3HjQzpvDsEL3/ldA2cy19Q+E6lhZa43qv8WxDa/z/9BqyDhnlvl/tpAAAAAElFTkSuQmCC>

[image3]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACkAAAAVCAYAAADb2McgAAABzUlEQVR4Xu2WPSiFURzGH4MkDAYjC0opMjAgheRjMLGQkoSEDCQLyqCUlAxG8lEGJCRskmT2USQD5avEolh4/v3P2z3vkZKvN3Wf+tU5z//ct+ee+z/nvUBYYYX1bWWRLXJPXsmxmR+SJzPvJ5HeB4LUHDRkkuVFkwHjj1l+YLogO65JJUNDXrqFv1YmNEivW6DaobV5t/DX6oIGybC8OFJDrqE9Gm/VAtEGeYD23yBZhYaWcOWhZcEphjyTaccfJrskwfE/q1hySkrcwldUAd21ZscvM760wlfVDT1439YINEy643t92uf4gWif3JAIx9/E+x3OJQdkkgyRcTJD8qA3g7RMtllbRbZJvZmPQp/XAu39BfgP6odKhH5wyS1AD43UGs1cwkh/dpITEmX8M4RaopIsm7FIrq0Gay5vNe954rvnwCe5F/fIC0IXtYQqtNakknXozq2QIuPLvSlvJ09HpMCMS6G750m+mB3yFqG2qoU+91fUCv8OSMh8M5aQ9ltL1tkhr0iaGUvINav2o+rAxyHlRpBry9Ms/CHv4A8pv9SPKwd6oCRYNWkjj2QK2g7SBnIIm0xd/kFJj6aQHmh7TZBiskjOSR3+q94AtX9oE1jYv+4AAAAASUVORK5CYII=>

[image4]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACsAAAAVCAYAAADfLRcdAAAB70lEQVR4Xu2WP0hWURjGn4YwCQUhFyGXrCGjcNDBP0EOWg1tgjhLQpo0iBhYSUqF4qA4CUFRBEEgoSjWpEiIsxZETjkYgSiBoIs9D+97+U7nIyf1KnwP/ODc5z3n3vee773v+YCccsrpyFRBPpMNske++fUK2fbrJ+R0suA46B0s2dLAyyd97o8Gfur6SRZik7oAS3YtDqSla7CEHsYB6j4s9j4OpKUuWEJXA6+AtJB1WA0XBbFUNUs2YfXZT6ZgySvJW5lp6ess2SFvIn+QfCHFkZ+qbsN2sS3yb7qvEjk2GoYlVR75SR0/jvxUtUR+kVOR/wnZO15Nlskr8pyMkbekBtZJVEqVPveMX/eQF6TB/UtkBHbvVthmqG1qzr46D1s0EQdgH1dyQ0lJqX4fkO8kz/1VZErlDvno40LygZyDHS6/fZxonDyCvczlwM+S+uoi2UWm4Su5G8Gci2QGtpOTpN599V2ddom+kus+biTzQayM3CO9sG5zJYipFWqtkj006eFh59ADa32sZJNTsI78gL20pJ9am5RIv8w0mUN2CR6YOvH/ZNVB1O6kp+S1j/UnSDvb7EjdsJ3WvdrdO1BVwT48JdhEOsgWLCmVicpDH+tdWCIqtQFY4i89rpLRoaN1JWSI/CHP8G9Nnzz9BV+NaxceGbdCAAAAAElFTkSuQmCC>

[image5]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAJoAAAAVCAYAAAC+GfcaAAADyElEQVR4Xu2aaaiNQRjH/7LvIeIDXywpsm8hZd994gsp2ZO1LKFcW0ghS1FkJz7YSZaydENKPtiKLEXWsqQUEs+/Z6YzZ+49et9zl3POPfOrf/d9n5l37jvzPjPzzHMvEAgEAoFAIBAIBAJCZ9EV0WfRX9ETc/9I9MPcF4iq2gcqGPne/yhsER33jelyFDrQLRxbTdFKY9/m2Csi+d7/VPQU/REV+gXp8hrFN9YSOtBv/IIKRr73vzjqiSaLXoheemVp0RE6mEv9AmEOtKzUls4sJN/7nwr2vbrotui3qHJycXwWQgezg2OrKxoveg+NWRo4ZeXNVuj7RdUNfSwy2d5/l/so2t//aa0+FpveSIzHaWhbzRLF6XFJ9BUaj6wRnYc2zAEenqhWYcn3/vvUEE1x7ndDx6OrY4tNbdFP0SHPvlF0S9TYs0eljuiZaLBfkGWUVf9zmQXQg5BlPdTRRjm22IyANjLDsw8zdm4r6bIIGkxnM2XZ/1ykD/SU6W/B1DSnXmw2QRtp59lt3LLCs2eCuDHaNX0sErnQf5e4MdpqfSwS3DIPiyp59okohbG4K/qAoo1fhjbuznQGiA9F+6HL6Q7oi3EW8MTG7ae7qTtWdFM0ydwz6cf2ZkJjoRNIDr4zRZz+cxulnR97iWid6Dr01LpctAv6USzLRBtEq0TzjK2auf8kOijqD00Mc+yamjqZYjM0ge1jV/2dfkFUmkMbOOUXQANhlk0193QoDvR80VPosZc8R2J7GSM6Y64JUwLMw1iYfbft0e7HReVNOv3vYuxtjH2f6Ky5ri/6Iqpi7reL+prrq0iOceiQ/B2cpCXakkqJkUh9Wu8F7bP7bSPBGXhH9AvaAJOR7DRnl6W16CJ0BTsnGmDszK0wi255LOpnrodCVzELP47raB+R2KImQNvNBCXpP599aytBVzGuZoRbD9vjT9IQuqJztecqOMvYLXTw4py8POFE4qGN703xhOnC93tgyjheHKchSTXKCA6WuxLR0eyspaMVOmWs5zraO1Fbc01Hu+CU5QrtoX9FsNDRbKLXOlotUSPoBxxtyjgWnKQujA9fIfNbZlYyF6kdjSc1pgQsR5DsaIxLXEfjipFrdEJqR2NKgI7G1M4gJP/Zhrk5jh3jM8LVk2MzXXTMVgooPaDBMJ1rnGi26JvoAHRr4ZbKwJqDx3L+5wP39VbQ4JlLLz/MQNFJ6Idwg+dspwl0a2HebTF0tboHPeWy/wz86WjMwXHb5ERiAE3nKoAmhhlY7xV9N88zbuMze0TdEAgE4vEPr2wpyM0rkoYAAAAASUVORK5CYII=>

[image6]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAA8AAAAWCAYAAAAfD8YZAAAAuklEQVR4XmNgGAU0AUFA/ApdkBggDMR3gPg/EHOiyREEBUC8gAGiWRVVCj/wZ4Bo6GKAaLZHlcYNBIE4BMouZoBojkBI4weZQMwIZccxQDQXIqTxA7I1uwKxDhLfkwGiGeR3vEAIiJ8wQBSj48VI6rCCKUAsjiYmxwDRvBtNHAWAogYUr+iAmwGi+Sq6BAyA4vM2EHOhS0DBVyD+jC5oBsRngPgvA8J0NiT5BiA+BJUD4WNAXIokP6IAAMyuJ4F+eQvAAAAAAElFTkSuQmCC>

[image7]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAADQAAAAVCAYAAAAJiM14AAACR0lEQVR4Xu2WWajNURjFl8iQecqTIjORlAfkCaWEB6SU8UUp975QyFimN8lQEsmYZArJlKF0b14oDxRJhjd5oEgSa1n7dHdfN+ec25G/Oqt+tVvff//b397fHoC66qqrrlY0n/wkP8hzcot8Tt530kzup7i8qe5WXF0lm0jPzLsJD35Y5o0jX0i/zCucepDrwesMD/xF8KWn0SialpNFwZsBr86B4HeBy7HQUkl1Ct4OOCHtrVwdyajg/Rd6CCfUKwb+scaQSdEsp+7wyfYoBmqobvD+VGlXqr7kKHkVA+U0G16dXTFQY60lQ6JZRqPRhoT2wglNj4ECaCTakNBj8hU+uqNWk0/kDGkgF+CTsF2KT07eVrKbtEdLn0PwfbcSPmwekGXqRPUm58gecoTMSb60hFwkG8lmVJnQIHh1/nQ03yZrUlsDfkIWkq7kNXyvScfI0tTWJb2TTINLWjpLVqT2abI4tbW/XpKxZCJ5B/9b0oSVTag/nIB4Dyck1FHewJZPf+sGnEBJKtETZBb5CL84xGF4NSRd3PEKOAknpENIT6rBWewSWUfWk/OZPx4VJFStNLg8oYPkFFkAT0hrUp+5wdMkKCGVmyZwRBa7R7aRLeRa5v+1hBpTWy8HPWY1+3oHfoDfe1Ifsiq1taoxIU1CqeTukHmpPQB+dk2Ay+4t6ZBiFZVctVJCmjVt4CtwWZSkQahM9dLYAJez9tEb+BCYmb7Taj4jl8lQMpzcJftJE5mSvpO0X4+T7WQf+QbvuZopllyh9AvplXs/cKbdgwAAAABJRU5ErkJggg==>

[image8]: <data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAmwAAABGCAYAAABxPchcAAAEm0lEQVR4Xu3dSYgdRRgH8FITEaO4EFGIEvEgbgcPCh5ExwTxkHgQgzuKC6hoBI17EhgFwYAoioGIC1EPCS5EcUFxQzSiiCsiREFFvYQERQ9KkKBf2fWYnprJZN7kPedl/P3gT1d9PS9NbkVVd1VKAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAADPd33UBAIDB8nxdAABgsNwUuTXyYn0DAIDeOjTyZ+TTyBtV3o78lJrlz5wTy2+Oirxc2gAA/Af2SM2AbEV9o+XeyObSXluu8yOrSnsqropsi3yQmgHim6l5xuHtP5qie9LEg8oldQEAYND9EvmjLlY6y5+flOvDkaHSnqqfq/7FkXeqWrfmRT5OzSD09Opeh48mAIDd0vrIC3Wxz+qBU3437tGq1q0vI3tGPktj//2OD+sCAMDu4IC04wFOv+T35zryMuZfkf1btak4u1zPTc3/Z1brXl56fTfydWR5qw4AsNvIg6b8Ttns+kYfLIgsa/XzO3TbW/1TW+22DZHz6mJRbzeyOPJtVbsrsl+rn5+zsdUHABh4a+pCn+SBYf7goePYNLkZvotSMxs4ntPqQho9yzYnNR86AABMWWcLjZ2lXxamyc2ubaoL47iiLrTkZc+8/Nn2SBr5v92cut/j7eS6UOTtSa4s7bPSyDOWlmt+Tp7tAwAYeHMjR9fFXfBdXSguTyMDz86eb3m/tzyY6tgnsrXV35nj0thBbZ3LUjMzl79yfav5WToiNc85pPQBAAbWXqkZOE3kknLNL/Pfkpr90laOk/nl73Y0YJuM/I5a/mJ17/pGH+Tn5A2EAQC6dkwau/yZ+3dXtV7Iy5ET+SLyUWqWMg+MnDP69ri+rwtdWB15rC72SX7OBXURAGAy1qXRA7bOiQSXtmq7Ki+D/prGLh+Ol+PLb26MnF/aE/mxLgAAzDRb0si7Vtkzkdtb/bYH09gBVju9dGFkuC5Wrk/NyQnDVR0AYEbJA632l4+vRE5q9QEAmGb5fM/8MUBH3sH/6Va/F+qZuP97AAAmbVHkuqqWz8g8o6oBADANHkjNbM97aeTsy29S89UoAAAAADBTzUvNzGA+tSBv6ZHbX0V+L20AAKbZbZEjS3tFGjm/86DI56UNAMA0WtNqb2u1s3wAOwAAA6SfS6D5oPahuggAQHe214UuPFcXKstSfweEAAAz3pLUnwPq2/KHDQAATFE+13RBq39mZFPkztScjXpw5LDI+sjqcj/vM/dU5PHIS83P/j3sPvcfKv1TIhsiN0Q2lxoAAF14MjXbeOTlyq2Rxa17y8s1z751tvy4P3Jfqd9RrtnV5bqxVcvnqOajujq2tNoAAPRAZ0CWZ9HyDNzrkaWpmUXLOgO67JpyHS7X2ZFrIz9ETojMSs3ebgAA9FAesD0RWReZE5kbeTY1y6RDqTl+Kw/gstciCyP7RtZG3i/1XHs1siryW2o26gUAoEdW1gUAAAbHUGpm0BZVdQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAgF75BxxlFdt5Zc05AAAAAElFTkSuQmCC>