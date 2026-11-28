# **Независимый технический аудит архитектурного плана Tariffler**

**Кто считает токены и что получает Billium.** Физические токены модели подтверждает и нормализует пограничный ИИ-шлюз (AI Gateway) приложения в момент получения ответа провайдера, раскладывая расход на четыре непересекающиеся корзины (input\_uncached, input\_cache\_write, input\_cache\_read, output) до обращения к тарифному пакету ([OpenAI Prompt Caching](https://developers.openai.com/api/docs/guides/prompt-caching)1; [Anthropic Prompt Caching](https://platform.claude.com/docs/en/build-with-claude/prompt-caching)2). Пакет квот axiomasoft/tariffler-quotas не разбирает сырые HTTP-чанки моделей и не считает деньги: он переводит нормализованный расход по версионированному коэффициенту продукта в целочисленные единицы квоты (токены в одномодельных договорах или минимальные доли кредита в Edufy, где 1 продуктовый кредит \= 10 000 минимальных единиц *(данные владельца)*), атомарно выполняет резервирование, каскадное списание из пулов спонсора и проверку согласованного потолка постоплаты, вычисляя чистый платный перерасход операции (net\_billable). Биллинг **Billium** для всех тарифных оснований с включённой квотой, общим пулом или спонсором получает от адаптера пооперационные факты потока normalized\_net\_billable (включая ревизионные дельта-коррекции с привязкой к исходному договору и плательщику), применяя к ним версию цены, налоги и корректировки счёта *(данные владельца)*. Поток gross\_usage в Billium используется только для внетарифных разовых работ (**S10**) и тарифов со 100%-ной постоплатой без пулов квот *(данные владельца)*.  
**Как одним компактным ядром обслужить оба полюса сложности.** Ядро axiomasoft/tariffler ограничивается пятью таблицами неизменяемого каталога опубликованных версий тарифов (PlanVersion) и темпоральных назначений (Assignment), обслуживая простой доступ к функции (электронный журнал в **S1**) без таблиц резервов, кредитного журнала и спонсоров. Сценарий «школьник пользуется услугой — квоту даёт министерство — превышение оплачивает школа» (**S4**, **S6**, **S7**) собирается композицией поверх того же ядра: базовый Assignment изначально разделяет получателя (beneficiary\_ref) и держателя договора (holder\_ref), а пакеты tariffler-quotas и tariffler-sponsorship добавляют пулы квот (QuotaPool), согласия плательщиков на превышение (OverageConsent), правила межтенантного делегирования и координатор блокировок на выделенном центральном соединении PostgreSQL ([PostgreSQL Explicit Locking](https://www.postgresql.org/docs/current/explicit-locking.html)3; [Tenancy Queues](https://tenancyforlaravel.com/docs/v3/queues/)4).  
**Статус первоисточников и целевой платформы.** При проверке ссылок прямое содержимое семи файлов по commit-URL в репозиториях github.com/axiomasoft/{packman,azguard,tenant,billium} оказалось недоступно внешнему индексатору5. Выводы по этим четырём внутренним пакетам опираются на спецификацию из постановки задачи *(данные владельца)* и документацию [Laravel 13](https://laravel.com/framework/docs/releases)10, [Filament 5](https://filamentphp.com/docs/5.x/plugins/panel-plugins)11 и [PostgreSQL](https://www.postgresql.org/docs/current/ddl-constraints.html)12; точки обязательной локальной сверки сигнатур агентом **Codex** выделены в критериях проверки. Целевой стек Laravel 13 (поддерживает PHP 8.3–8.510) и PHP 8.4/8.5 ([релиз PHP 8.5](https://www.php.net/releases/8.5/en.php) вышел в ноябре 2025 года14) стабилен и даёт штатные механизмы нативных атрибутов, clone with, Queue::route() и скрытого Context для фоновых заданий ([Laravel Context](https://laravel.com/framework/docs/12.x/context)10).

## **1\. Разделение контуров учёта ресурсов, квот и денег**

Передача сырых токенов напрямую в биллинг либо списание всех токенов по курсу 1:1 из мультимодельного пула приводит к потере маржи при включении prompt caching. Согласно официальной документации [OpenAI Prompt Caching](https://developers.openai.com/api/docs/guides/prompt-caching), вес входного токена внутри одной модели различается до **50 раз** — от 2,5× базовой ставки при записи в кеш с удержанием 12 часов (1,25× для 30 минут) до 0,05× при чтении из кеша на моделях линейки GPT-6.1/6.2 (0,1× на стандартных моделях)17. В экосистеме Anthropic, по данным профильных технических разборов тарификации Claude API, разрыв достигает **80 раз**: от 2,0× за 1-часовую запись (1,25× за 5-минутную) до 0,025× за чтение из кеша на отдельных моделях (0,1× на базовых)18. При этом сами контракты ответа несовместимы: в OpenAI поле input\_tokens / prompt\_tokens **включает** в себя cached\_tokens и cache\_write\_tokens1, тогда как в [Anthropic Messages API](https://platform.claude.com/docs/en/build-with-claude/prompt-caching) поле input\_tokens содержит **только некешированный остаток** после последней точки кеширования, а полный вход равен сумме cache\_read\_input\_tokens \+ cache\_creation\_input\_tokens \+ input\_tokens.  
Схема ниже фиксирует разложение несовместимых счётчиков OpenAI и Anthropic до обращения к пакету квот и маршрут данных через три контура системы1:

Фрагмент кода  
flowchart TD  
    subgraph L1\["Слой 1: Приложение и AI Gateway (подтверждение факта)"\]  
        OAI\["OpenAI API usage\<br/\>ordinary \= input\_tokens \- cached\_tokens \- cache\_write\_tokens"\]  
        ANT\["Anthropic API usage\<br/\>раздельные input\_tokens, cache\_creation, cache\_read"\]  
        BKT\["4 непересекающиеся корзины (S8)\<br/\>cache\_write (1.25x..2.50x) \| uncached (1.00x)\<br/\>cache\_read (0.025x..0.10x) \| output"\]  
        NRM\["UsageNormalizer\<br/\>перевод в token или credit\_min\_unit (1 кредит \= 10 000 ед.)"\]  
        S10\["Внетарифные заказы (S10)\<br/\>консультация 2 700 second \| отчёт 1 event"\]  
        OAI \--\> BKT  
        ANT \--\> BKT  
        BKT \--\> NRM  
    end

    subgraph L2\["Слой 2: Tariffler и tariffler-quotas (резерв и водопад)"\]  
        WF\["Водопад по pinned\_snapshot операции\<br/\>1. included из QuotaPool спонсора\<br/\>2. billable\_overage в рамках OverageConsent\<br/\>3. absorbed\_overrun сверх согласия (не тарифицируется)"\]  
        NRM \--\> WF  
    end

    subgraph L3\["Слой 3: Billium (версия цены, налоги, счёт и кредит-ноты)"\]  
        NET\["Поток normalized\_net\_billable\<br/\>fact\_id \= tf:reservation\_id:rev:n\<br/\>единицы token / credit / seat / byte"\]  
        GRS\["Поток gross\_usage\<br/\>прямая тарификация разовых работ и 100% постоплаты"\]  
        WF \--\>\|"billable\_overage и ретро-дельты"\| NET  
        S10 \--\>\|"в обход Tariffler"\| GRS  
    end

Справочник мультипликаторов prompt caching и исходных JSON-полей провайдеров (относительно базовой ставки 1.00x обычного входного токена модели) сведён в таблицу для реализации UsageNormalizer1:

| Провайдер и линейка | Категория входных токенов | JSON-поле или формула извлечения | Вес к базовому входу | Условие применения |
| :---- | :---- | :---- | :---- | :---- |
| OpenAI (GPT-5.6 / GPT-6.x) | Запись в кеш (TTL 12 ч) | usage.input\_tokens\_details.cache\_write\_tokens | 2.50x | Удержание 12 ч ("12h") в Responses API |
| OpenAI (GPT-5.6 / GPT-6.x) | Запись в кеш (TTL 30 мин) | usage.input\_tokens\_details.cache\_write\_tokens | 1.25x | Стандартное удержание 30 мин ("30m") |
| OpenAI (GPT-5.6 / GPT-6.x) | Обычный некешированный вход | input\_tokens \- cached\_tokens \- cache\_write\_tokens | 1.00x | Вычитание обязательно (input\_tokens включает кеш) |
| OpenAI (GPT-5.6 / GPT-6.x) | Чтение из кеша (стандарт) | usage.input\_tokens\_details.cached\_tokens | 0.10x | Большинство моделей GPT-5.6+ при любом TTL |
| OpenAI (GPT-6.1 / 6.2 Sol, Astra, Terra) | Чтение из кеша (спецтариф) | usage.input\_tokens\_details.cached\_tokens | 0.05x | Повышенная скидка чтения на выделенных моделях |
| Anthropic (Claude 5.x) | Запись в кеш (TTL 1 ч) | usage.cache\_creation\_input\_tokens | 2.00x | Запись префикса до cache\_control с TTL 1 ч |
| Anthropic (Claude 5.x) | Запись в кеш (TTL 5 мин) | usage.cache\_creation\_input\_tokens | 1.25x | Базовый эфемерный кеш с TTL 5 мин |
| Anthropic (Claude 5.x) | Обычный некешированный вход | usage.input\_tokens | 1.00x | Только хвост после последней границы cache\_control |
| Anthropic (Claude 5.x) | Чтение из кеша (стандарт) | usage.cache\_read\_input\_tokens | 0.10x | 100% совпадение префикса на базовых моделях Claude |
| Anthropic (Fable 5.1 / Mythos 5.1) | Чтение из кеша (глубокая скидка) | usage.cache\_read\_input\_tokens | 0.025x | Специальный тариф чтения для длинных сессий агентов |

Чтобы исключить двойной учёт кеша в **S8** и изолировать биллинг от специфики LLM-провайдеров, контуры подтверждения факта, квотирования и тарификации денег разводятся по трём слоям согласно таблице ниже.

| Класс ресурса | Слой 1: Подтверждение факта (Приложение / Шлюз) | Слой 2: Квота и резерв (Tariffler) | Слой 3: Поток и единица в Billium | Примечание по себестоимости (COGS) |
| :---- | :---- | :---- | :---- | :---- |
| Флаг / конфиг функции (**S1**) | Не требуется | axiomasoft/tariffler (enabled / denied / config) | Не передаётся (оплата за подписку на план в целом) | Нулевая переменная себестоимость |
| LLM-токены в одномодельном договоре (**S6**, **S7**) | AI Gateway раскладывает ответ в 4 непересекающиеся корзины токенов (**S8**)1 | tariffler-quotas: резерв и списание в token; водопад included \-\> billable \-\> overrun | normalized\_net\_billable в единице token (ревизия контракта 2026-11) | Считается отдельно во внутренней аналитике по ставкам модели |
| Мультимодельные ИИ-агенты Edufy *(данные владельца)* | AI Gateway подтверждает 4 корзины \+ UsageNormalizer переводит их в credit\_min\_unit | tariffler-quotas: пул и резерв в bigint минимальных единицах (1 кредит \= 10 000 ед.) | normalized\_net\_billable в единице credit (или целочисленных долях с масштабом цены) | Защищает маржу при смене модели и кеш-хитах1 |
| Конкурентные места / слоты (**S11**) | События назначения и отзыва участника (member\_ref) | tariffler-quotas: режим concurrent\_limit (acquire / release без фазы пре-резерва)17 | normalized\_net\_billable (сверх лимита) или gross\_usage в единице seat / member *(данные владельца)* | Линейна по активным местам |
| Хранение файлов в периоде (**S11**) | События изменения объёма бакета / снапшоты байтов во времени | tariffler-quotas: проверка потолка current\_bytes \<= limit (concurrent\_limit) | Интеграл байт × секунда / длина\_окна (средневзвешенные byte за окно)22 | Пропорциональна интегралу объёма во времени |
| Внетарифные работы и разовые отчёты (**S10**) | Акт подтверждения исполнения заказа (ServiceFulfilled / ReportDelivered) | **Не проходит через Tariffler** (нет тарифного пула и резервирования) | gross\_usage: 2 700 second за 45 мин консультации; 1 event за фиксированный отчёт *(данные владельца)* | Прямая привязка к заказу/наряду |

## **2\. Сравнительный анализ аналогов и границ переносимости (Вопрос 1\)**

Изучение семи профильных пакетов и биллинговых платформ показывает, что ни одно готовое решение не объединяет неизменяемость версий тарифа (**S1**), синхронный конкурентный резерв до запуска дорогой работы (**S6**, **S12**) и разделение получателя, пула спонсора и плательщика за превышение (**S3**–**S5**). Тем не менее проверенные алгоритмические примитивы из систем под лицензиями MIT и Apache-2.0 целесообразно перенести на уровне доменной модели и ограничений БД, тогда как серверный код Lago (lago-api) не допускает прямого заимствования в проприетарный или пермиссивный пакет из\-за копилефтной лицензии AGPL-3.0 ([getlago/lago-api](https://github.com/getlago/lago-api)24, при MIT только у SDK и CLI25).  
Диаграмма ниже сопоставляет переносимые примитивы, лицензионные барьеры и окна дедупликации/отмены событий семи изученных систем с целевым контуром Tariffler \+ Billium21:

Фрагмент кода  
flowchart LR  
    subgraph LV\["Пакеты Laravel (MIT)"\]  
        SUB\["Subscriptionify / Laravelcm\<br/\>Типы фич Toggle, Consumable, Limit\<br/\>Нет снапшота S1 и резерва S6"\]  
        SBY\["Laravel Subby / Tashil\<br/\>Снапшот плана на подписке (S1)\<br/\>Нет общих пулов и резерва S6"\]  
        PEN\["Laravel Pennant\<br/\>FeatureScopeable и request-кеш\<br/\>Stateful БД-драйвер ломает S2 и S5"\]  
    end

    subgraph MT\["Метрические и биллинговые платформы"\]  
        OM\["OpenMeter (Apache-2.0)\<br/\>Гранты 0..255, rollover, Backfill API\<br/\>Дедуп id+source 32 сут., шаг сброса 1 мин"\]  
        KB\["Kill Bill HA (Apache-2.0)\<br/\>Счета старого спонсора за ним (S7)\<br/\>PARENT\_SUMMARY Beta, общий overdue (S3)"\]  
        ST\["Stripe Billing (Proprietary)\<br/\>Денежные кредиты 0..100, леджер\<br/\>Дедуп и cancel ровно 24 ч при окне 35 сут."\]  
        LG\["Lago (AGPL-3.0 сервер — копилефт)\<br/\>Кошельки balance и ongoing\_balance\<br/\>Дедуп transaction\_id+timestamp, предел 1.70e12"\]  
    end

    subgraph TF\["Целевая связка Tariffler \+ Billium"\]  
        CORE\["Неизменяемый PlanVersion (S1)\<br/\>+ Синхронный резерв FOR NO KEY UPDATE (S6)\<br/\>+ Разделение получателя, пула и плательщика (S4, S7)\<br/\>+ Ретро-коррекции без барьера 24 ч и WindowReadinessGate (S12)"\]  
    end

    SUB \-.-\>\|"типы лимитов"\| CORE  
    SBY \-.-\>\|"иммутабельность S1"\| CORE  
    PEN \-.-\>\|"сериализация субъекта"\| CORE  
    OM \-.-\>\|"приоритет грантов"\| CORE  
    KB \-.-\>\|"инвариант смены спонсора"\| CORE  
    ST \-.-\>\|"леджер корректировок"\| CORE  
    LG \-.-\>\|"только концепция балансов"\| CORE

Сводная матрица первоисточников, лицензий, переносимых механизмов и сценариев отказа приведена в таблице ниже.

| Система и первоисточник | Лицензия | Переносимый механизм | Граница применимости | Сценарий проявления ограничения |
| :---- | :---- | :---- | :---- | :---- |
| [revoltify/subscriptionify](https://github.com/revoltify/subscriptionify)17 | MIT17 | Разделение Toggle, Consumable (периодический сброс), Limit (release() слотов) и Metered; прямые гранты без подписки; точность bccomp в HasFunds17. | Простые односубъектные подписки без предварительного резервирования и без иммутабельных версий плана. | **S1** (в 6 таблицах схемы нет снимка условий на подписке — правка feature\_plan меняет действующие лимиты, в отличие от foysal50x/tashil17); **S4** (value \= 0 означает безлимит, а грант неаддитивно затирает цену и период сброса плана32); **S6** (нет фазы резерва). |
| [laravelcm/laravel-subscriptions](https://packagist.org/packages/laravelcm/laravel-subscriptions) и [bpuig/laravel-subby](https://bpuig.github.io/laravel-subby/v6.x/)35 | MIT37 | В subby: заморозка снимка функций на момент оформления подписки (plan\_subscription\_features)35. | Индивидуальные подписки без общих спонсорских пулов; копирование строк функций в subby избыточно при тысячах учеников (лучше ссылка на PlanVersion). | В laravelcm: функции привязаны к одному плану (plan\_features), canUseFeature() не различает 0, false и NULL, а renew() и changePlan() при смене цикла удаляют историю расхода (usage()-\>delete()) (**S1**, **S4**, **S9**)36. |
| [laravel/pennant](https://laravel.com/framework/docs/pennant) ([GitHub](https://github.com/laravel/pennant))40 | MIT41 | Сериализация произвольного субъекта (FeatureScopeable, useMorphMap()) и array-кеш в пределах одного запроса40. | Только фича-флаги релизов и A/B-тестов либо краткоживущий request-кеш поверх резолвера тарифов. | **S2**, **S5**, **S9**: дефолтный database-драйвер после первой проверки сохраняет вычисленное значение в таблице features и больше не вызывает замыкание до ручного forget/purge40, выдавая устаревший доступ после отзыва родства или смены контекста. |
| [OpenMeter Entitlements & Grants](https://openmeter.io/docs/billing/entitlements/grant) ([GitHub](https://github.com/openmeterio/openmeter))27 | Apache-2.043 | Три типа прав (Boolean, Static, Metered); порядок сжигания грантов priority (0..255) \-\> expiresAt \-\> createdAt; формула rollover MIN(max, MAX(before, min))27. | Асинхронный учёт CloudEvents (окно дедупликации (id, source) по обзору [UsageBox](https://usagebox.com/articles/idempotent-usage-metering-dedup-late-events) — 32 дня31) поверх стека Kafka \+ ClickHouse \+ PostgreSQL. | **S1/S9**: правило «один Entitlement на (customer, featureKey)» требует удаления старого права перед созданием нового, создавая окно потери доступа37; округление истории до **1 минуты** ломает повторный сброс или выдачу гранта и сброс в одну минуту27; **S6**: нет синхронного резерва в БД. |
| [Kill Bill Hierarchical Accounts](https://docs.killbill.io/latest/ha) ([GitHub](https://github.com/killbill/killbill))28 | Apache-2.044 | Инвариант un-parenting / re-parenting: смена родителя не переносит старые неоплаченные счета на нового спонсора28. | Консолидация всех платежей дочернего аккаунта в ежедневный сводный счёт родителя (PARENT\_SUMMARY) при isPaymentDelegatedToParent \= true28. | Статус функции — Beta; **S4**: делегирование бинарно на весь аккаунт (нельзя разделить квоту министерства и overage школы); **S3**: просрочка оплаты родителем переводит в overdue **все** дочерние школы, даже без начислений по ним. |
| [Stripe Billing Meters & Credits](https://docs.stripe.com/api/billing/meter-event/create)29 | Проприетарный | Неизменяемый леджер баланса клиента (debit/credit корректировки без перезаписи прошлых строк) и приём событий до создания подписки47. | Постоплатная агрегация (sum, count, last50) и денежные кредиты (amount.type \= monetary, приоритет 0..10048). | **S7**, **S12**: уникальность identifier гарантирована минимум **24 часа**29, отмена события (meter\_event\_adjustments) заблокирована спустя **24 часа**30, таймстампы старше 35 дней отклоняются26, нетоварные гранты в токенах не поддерживаются17. |
| [Lago Metering & Wallets](https://getlago.com/docs/guide/events/ingesting-usage) ([Wallets](https://getlago.com/docs/guide/wallet-and-prepaid-credits/overview))21 | AGPL-3.0 (lago-api); MIT (SDK/CLI) | Только концептуально (без переноса кода): разделение balance и ongoing\_balance в кошельке51; агрегации unique\_count\_agg (add/remove) и weighted\_sum\_agg21. | Асинхронный биллинг подписок; предоплаченные кошельки списываются в порядке priority \-\> скорейшее истечение \-\> старейший. | **S10**: предоплаченные кредиты не применяются к разовым счетам; **S12**: в ClickHouse-пайплайне ретрай без явного timestamp тарифицируется дважды, значения свыше 1,70 × 10¹² переполняются21, а одно невалидное событие роняет весь батч с 42252. |

## **3\. Реестр существенных замечаний и архитектурных поправок для Codex**

### **3.1. Пакеты, зависимости и переживание обновлений (Вопрос 2\)**

Основной риск предложенного разбиения пакетов — протечка полиморфных JOIN-запросов спонсорства в горячий путь проверки квот, если ядро изначально проектируется под одного «подписчика» (как Subscribable в Subscriptionify32). Более простая альтернатива — сразу заложить пару beneficiary\_ref и holder\_ref в Assignment ядра (при самооплате оба поля указывают на одну сущность), а в tariffler-quotas хранить owner\_ref пула и payer\_ref согласия на превышение. Тогда tariffler-sponsorship остаётся компактным модулем правил делегирования, подлимитов (**S3**) и верификаторов юрисдикции без переделки базовых таблиц.

| ID и направление | Решение | Конкретная поправка | Адресат | Основание | Критерий будущей проверки |
| :---- | :---- | :---- | :---- | :---- | :---- |
| **PKG-01** Имена и границы пакетов | **изменить** | Сформировать в packages/ четыре рантайм-пакета (axiomasoft/tariffler, axiomasoft/tariffler-quotas, axiomasoft/tariffler-sponsorship, опциональный UI-пакет axiomasoft/tariffler-filament) и dev-пакет axiomasoft/tariffler-testkit. Поля beneficiary\_ref / holder\_ref включить в Assignment ядра, поля owner\_ref / payer\_ref — в tariffler-quotas, а в tariffler-sponsorship вынести делегирование пулов и адаптеры полномочий. | tariffler, tariffler-quotas, tariffler-sponsorship | Позволяет подключить спонсорство без миграции старых назначений; следует модели дополнений CHATOM (poll со своими таблицами, провайдером и вкладом в панель *(данные владельца)*) и контракту [Filament Panel Plugins](https://filamentphp.com/docs/5.x/plugins/panel-plugins)35. | Установка одного axiomasoft/tariffler проходит сценарий **S1** на 5 таблицах ядра без установленных quotas и sponsorship. |
| **PKG-02** Зависимости и цикл релизов | **уточнить** | Направить зависимости строго к ядру: tariffler требует только php: ^8.4 и illuminate/{contracts,database,support}: ^13.010; tariffler-quotas \-\> tariffler; tariffler-sponsorship \-\> tariffler \+ tariffler-quotas; tariffler-filament \-\> tariffler \+ filament/panels: ^5.011. Выпускать все пакеты из tariffler-monorepo единым синхронным релизом (по образцу Packman *(данные владельца)* и subtree-split монорепозиториев55); самостоятельные релизы вводить только для будущего tariffler-billium при расхождении ревизий API Billium. | tariffler-monorepo (composer.json, CI release) | Исключает попадание зависимостей UI, очередей и биллинга в ядро и предотвращает конфликт версий внутренних контрактов до стабилизации v1.036. | Проверка composer.json подтверждает отсутствие billium, filament, tenant и azguard в require ядра; Codex сверяет ExtensionPlugin.php и installation.md в локальном axiomasoft/packman7. |
| **PKG-03** Данные vs Плагин vs Панель | **сохранить** | Разграничить три способа расширения: 1\) **данными** добавляются семейства, наборы известных функций, новые опубликованные PlanVersion, назначения и гранты; 2\) **плагином** (в реестре провайдера по паттерну Packman *(данные владельца)*) подключаются новые типы вычислителей (FeatureEvaluator), конвертеры единиц (UsageNormalizer), проверки полномочий (AuthorityVerifier) и приёмники биллинга (BillingSink); 3\) **через панель** создаются черновики, публикуются новые версии планов и выдаются гранты, но отсутствует действие редактирования уже опубликованной версии. | tariffler, tariffler-filament | Защищает **S1** от мутации действующих назначений (слабое место Subscriptionify и laravelcm17), позволяя собирать новые тарифные линейки без деплоя кода. | Автотест доменной модели и триггера БД: попытка UPDATE опубликованных условий в tf\_plan\_versions / tf\_plan\_entitlements отклоняется исключением. |
| **PKG-04** Переживание обновлений расширений | **изменить** | Хранить в tf\_plan\_entitlements версионированный ключ обработчика (evaluator\_key, например consumable.v1), а в tf\_reservations — неизменяемый pinned\_snapshot (jsonb с полем snapshot\_version), фиксирующий на момент открытия резерва pool\_id, overage\_consent\_id, payer\_ref, billing\_agreement\_ref и курс конвертации единиц. При выпуске расширения v2 сохранять handler закрытия (settle/release) резервов v1 до полного исчерпания открытых записей v1. | tariffler, tariffler-quotas | Обновление алгоритма плагина или смена спонсора (**S7**) между reserve и settle не должны менять выбранный пул и плательщика уже начатой операции. | Тест обновления на лету: открыть резерв под v1, зарегистрировать в контейнере v2, выполнить settle и убедиться в списании строго по pinned\_snapshot v1. |

Целевой граф пакетов монорепозитория и направления зависимостей (PKG-01, PKG-02) выглядит следующим образом11:

Фрагмент кода  
flowchart TD  
    subgraph APP\["Уровень приложения (Edufy / Хост-проект)"\]  
        HOST\["Доменные адаптеры приложения\<br/\>AI Gateway \| Identity \| School \| Government\<br/\>AzGuard Scopes \| Tenant Queue Context"\]  
        BADP\["App Billium Adapter\<br/\>tf\_billing\_outbox \+ WindowReadinessGate"\]  
    end

    subgraph MONO\["Монорепозиторий axiomasoft/tariffler-monorepo (единый релиз)"\]  
        FIL\["axiomasoft/tariffler-filament\<br/\>UI черновиков, публикаций и грантов"\]  
        SPN\["axiomasoft/tariffler-sponsorship\<br/\>tf\_pool\_delegations \+ AuthorityVerifier"\]  
        QTA\["axiomasoft/tariffler-quotas\<br/\>Пулы, согласия, резервы, леджер, места"\]  
        COR\["axiomasoft/tariffler (ядро, 5 таблиц)\<br/\>Families, Features, PlanVersions, Entitlements, Assignments"\]  
        TST\["axiomasoft/tariffler-testkit (dev)\<br/\>Контрактные и конкурентные тесты S1..S12 на PostgreSQL"\]  
    end

    BIL\["axiomasoft/billium\<br/\>Спецификация 2026-11 (token, credit, usage.fact.v2)"\]

    HOST \--\> SPN  
    HOST \--\> QTA  
    HOST \--\> COR  
    HOST \--\> BADP  
    BADP \--\> QTA  
    BADP \--\> BIL  
    FIL \--\> COR  
    FIL \-.-\>\|"опционально"\| QTA  
    SPN \--\> QTA  
    SPN \--\> COR  
    QTA \--\> COR  
    TST \-.-\>\|"проверяет"\| COR  
    TST \-.-\>\|"проверяет"\| QTA  
    TST \-.-\>\|"проверяет"\| SPN

Для однозначной реализации PKG-04 рекомендуется зафиксировать следующую каноническую структуру pinned\_snapshot (snapshot\_version \= 1\) в tf\_reservations, которая остаётся неизменной при обновлении расширений, смене тарифов и переходе школы к новому спонсору (**S7**):

JSON  
{  
  "snapshot\_version": 1,  
  "evaluator\_key": "consumable.v1",  
  "assignment\_id": "0195f3a0-...",  
  "plan\_version\_id": "0195f100-...",  
  "context\_key": "school\_lesson",  
  "beneficiary\_ref": "student:4812",  
  "holder\_ref": "school:104",  
  "pool\_id": "0195e8b0-...",  
  "included\_cap\_units": 200,  
  "overage\_consent\_id": "0195e9c0-...",  
  "consented\_overage\_cap\_units": 300,  
  "payer\_ref": "ministry:M1",  
  "billing\_agreement\_ref": "agr\_M1\_2026",  
  "unit\_code": "token",  
  "unit\_scale": 1,  
  "occurred\_at": "2026-11-15T09:30:00Z"  
}

### **3.2. Покрытие, конфликты приоритетов и общий пул при отдельных БД школ (Вопрос 3\)**

Разделение шаблона функций, права получателя, источника квоты и плательщика за превышение в предварительном плане оправдано сценариями **S2**–**S7**, но нуждается в двух архитектурных уточнениях. Во-первых, наследование набора функций от шаблона следует разворачивать в плоский список правил **в момент публикации PlanVersion** (compile-on-publish), полностью убрав обход шаблонов из рантайма. Во-вторых, если у школ отдельные базы данных (database-per-tenant), общий региональный пул министерства нельзя размещать или реплицировать с правом записи в школьные БД ([Multi-Tenant Queues & Central DB](https://saas-laravel.com/blog/laravel-multi-tenant-queues.html)57).  
Выбор действующего права, пула и плательщика должен выполняться детерминированным пятишаговым конвейером:

> 1. **Валидация контекста (S5, fail-closed):** если для субъекта существуют назначения в разных контекстах (school\_lesson, home\_study), пропуск context\_key в запросе завершается отказом AmbiguousContextException без обращения к пулам.  
> 2. **Проверка полномочий инициатора (S2):** при несовпадении actor\_ref и beneficiary\_ref вызывается порт AuthorityVerifier (в Edufy — Identity для семьи, School для школы *(данные владельца)*) в пределах скоупа AzGuard6.  
> 3. **Приоритет явного запрета (Local Deny):** активное правило с access\_mode \= 'denied' на уровне получателя или локального тенанта школы блокирует доступ в соответствующем контексте даже при наличии региональной квоты спонсора *(предположение: административный запрет школы снимается только самой школой)*.  
> 4. **Полный порядок выбора покрытия (устранение ничьей приоритетов):** разрешающие кандидаты сортируются по кортежу (specificity\_rank ASC, priority ASC, upper(effective\_range) ASC NULLS LAST, lower(effective\_range) ASC, assignment\_id ASC). Это переносит проверенное правило [OpenMeter Grants](https://openmeter.io/docs/billing/entitlements/grant) и [Lago Wallets](https://getlago.com/docs/guide/wallet-and-prepaid-credits/overview) (приоритет \-\> ближайший срок истечения \-\> более раннее создание27), дополняя его рангом специфичности (персональный грант \-\> собственный самооплачиваемый договор школы S4 \-\> региональный спонсорский пул) и уникальным assignment\_id для исключения неоднозначности.  
> 5. **Водопад «включённый пул спонсора \-\> потолок постоплаты школы» (S4):** если назначение связывает базовый pool\_id министерства с overage\_consent\_id школы (postpaid\_enabled \= true, потолок overage\_cap\_units), резерв сначала выбирает доступный остаток пула министерства, а остаток запроса резервирует против потолка школы.

Конвейер принятия решения и резервирования квоты представлен на схеме ниже3:

Фрагмент кода  
flowchart TD  
    REQ\["Запрос доступа / резерва\<br/\>(actor\_ref, beneficiary\_ref, feature, context\_key, units)"\] \--\> CTX{"Шаг 1 (S5): задан ли context\_key\<br/\>при разноконтекстных назначениях?"}  
    CTX \--\>\|"Пропущен"\| E422\["Отказ 422 AmbiguousContextException\<br/\>(fail-closed, пулы не трогаются)"\]  
    CTX \--\>\|"Задан и однозначен"\| AUTH{"Шаг 2 (S2): actor \== beneficiary\<br/\>или AuthorityVerifier подтвердил право?"}  
    AUTH \--\>\|"Право отозвано / вне скоупа AzGuard"\| E403\["Отказ 403 Forbidden"\]  
    AUTH \--\>\|"Подтверждено"\| DENY{"Шаг 3: есть ли активный\<br/\>access\_mode \= denied в контексте?"}  
    DENY \--\>\|"Да (Local Deny)"\| EDENY\["Отказ: явный запрет перекрывает\<br/\>региональные и спонсорские пулы"\]  
    DENY \--\>\|"Нет"\| SORT\["Шаг 4: сортировка разрешающих покрытий\<br/\>(specificity\_rank, priority, expires\_at NULLS LAST, effective\_at, id)"\]  
    SORT \--\> POOL\["Шаг 5 (Central DB, FOR NO KEY UPDATE):\<br/\>списание доступного остатка из QuotaPool\<br/\>(с учётом parent\_pool\_id в S3)"\]  
    POOL \--\> REM{"Остался непокрытый\<br/\>дефицит единиц?"}  
    REM \--\>\|"Дефицита нет"\| OK1\["Резерв открыт из включённой квоты\<br/\>фиксация pinned\_snapshot"\]  
    REM \--\>\|"Есть дефицит"\| OVR{"postpaid\_enabled \== true\<br/\>и дефицит в рамках overage\_cap\_units?"}  
    OVR \--\>\|"Нет (запрет постоплаты / превышен потолок)"\| E402\["Отказ 402/429 QuotaExceededException\<br/\>атомарный откат без изменения пула (S6)"\]  
    OVR \--\>\|"Да (согласие плательщика S4, S6)"\| OK2\["Резерв открыт: included \+ overage\<br/\>фиксация payer\_ref в pinned\_snapshot"\]

| ID и направление | Решение | Конкретная поправка | Адресат | Основание | Критерий будущей проверки |
| :---- | :---- | :---- | :---- | :---- | :---- |
| **COV-01** Наследование от шаблона | **изменить** | Материализовать наследуемые функции шаблона в строки tf\_plan\_entitlements при публикации PlanVersion. Запретить чтение шаблонов в рантайме проверки доступа. | tariffler | Гарантирует неизменяемость опубликованной версии (**S1**) при последующей правке шаблона и сокращает чтение права до одного индексированного запроса. | SQL-профайлер вызова проверки права фиксирует 0 обращений к таблице шаблонов. |
| **COV-02** Пропуск контекста (**S5**) | **уточнить** | Сделать context\_key явным параметром запроса доступа и резерва; запретить угадывание контекста по умолчанию, если у получателя активны разноконтекстные назначения. | tariffler, Edufy | Исключает списание домашних занятий ребёнка со школьного/государственного пула и наоборот (**S5**). | Автотест **S5**: запрос без context\_key для ребёнка со школьным и домашним профилями возвращает AmbiguousContextException (422), баланс пулов не меняется. |
| **COV-03** Конфликт приоритетов и локальный запрет | **изменить** | Закрепить правило denied wins внутри контекста и полный ключ сортировки кандидатов (specificity\_rank, priority, expires\_at NULLS LAST, effective\_at, id). | tariffler, tariffler-sponsorship | Исключает недетерминированный выбор договора при совпадении priority и защищает срочные гранты от сгорания раньше бессрочных59. | Тест перестановки порядка вставки двух договоров с равным priority подтверждает выбор одного и того же assignment\_id; локальный denied блокирует региональный enabled. |
| **COV-04** Общий пул при отдельных БД школ (**S3**) | **изменить** | Хранить tf\_quota\_pools, tf\_pool\_delegations, tf\_overage\_consents, tf\_reservations и tf\_ledger\_entries в выделенной **центральной БД** (central\_tariffler connection)4. Право списания с общего пула предоставлять только CentralQuotaCoordinator при наличии активной записи в tf\_pool\_delegations и подтверждённой на дату юрисдикции школы в Government *(данные владельца)*. Админ школы в рамках AzGuard54 вправе лишь понизить локальный порог своей школы. Фоновые джобы сверки маршрутизировать на центральное соединение очередей ('central' \=\> true, Queue::route()4), передавая идентификатор школы и трассировку через Tenant и Context::addHidden()16. | tariffler-quotas, tariffler-sponsorship, Edufy | В database-per-tenant схеме школьная БД изолирована от соседних школ и не может сериализовать конкурентные резервы **S6** без распределённых транзакций; центральная БД решает задачу одной локальной транзакцией PostgreSQL3. | Интеграционный тест двух изолированных школьных подключений против общего пула в центральной БД; Codex сверяет профили изоляции в axiomasoft/tenant и скоупы в axiomasoft/azguard6. |
| **COV-05** Подлимит школы vs выделенный транш (**S3**) | **уточнить** | Поддержать оба варианта **S3** в таблице tf\_quota\_pools: 1\) **общий пул с подлимитом школы** — дочерняя строка с parent\_pool\_id (глубина иерархии строго ≤ 2, блокировка строк от родителя к потомку); 2\) **заранее выделенный объём** — самостоятельный пул школы (parent\_pool\_id IS NULL), пополняемый проводкой transfer\_grant из пула министерства. | tariffler-quotas, tariffler-sponsorship | Подлимит позволяет гибкий овербукинг региональной квоты без простоев остатка38, тогда как выделенный транш снимает межшкольную конкуренцию за блокировку корневой строки пула. | Сравнительный тест **S3**: при выделенных траншах параллельные запросы школ A и B не ждут блокировки друг друга; при подлимитах суммарный расход строго ≤ корневого пула. |

### **3.3. Хранение данных, инварианты схемы и возможности PostgreSQL (Вопрос 4\)**

Оценка трёх развилок модели хранения показывает однозначное преимущество гибридной реляционной схемы над чистым JSON, деревьями аккаунтов и одиночными счётчиками. Во-первых, поля маршрутизации и ограничений (access\_mode, limit\_value, priority, effective\_range, granted\_total, reserved\_total, consumed\_total, postpaid\_enabled) должны храниться в **типизированных колонках** с CHECK-ограничениями и B-tree/GiST индексами ([PostgreSQL Constraints](https://www.postgresql.org/docs/current/ddl-constraints.html)12), а версионированный jsonb (config\_payload \+ schema\_version) уместен только для статических параметров фичи (список разрешённых моделей по образцу Static Entitlement в [OpenMeter](https://openmeter.io/docs/billing/entitlements/entitlement)) и pinned\_snapshot резерва. Во-вторых, вместо дерева родительских аккаунтов (parentAccountId в Kill Bill, не способного выразить ни раздельное покрытие базы и перерасхода в **S4**, ни двойную принадлежность ребёнка семье и школе в **S5**) необходимы **явные таблицы связей покрытия** (tf\_overage\_consents и tf\_pool\_delegations), оставляя двухуровневую ссылку parent\_pool\_id только для подлимитов пулов (**S3**). В-третьих, одиночный счётчик не воспроизводит баланс на прошлую дату (**S9**) и не доказывает расчёт **S7**, а чистый SUM(delta) по журналу тормозит при конкурентных резервах; поэтому в одной ACID-транзакции сочетаются **строка агрегата в tf\_quota\_pools** (для O(1) блокировки и проверки остатка) и **неизменяемый tf\_ledger\_entries** (по аналогии с парой оперативного и расчётного балансов в [Stripe](https://docs.stripe.com/billing/customer/balance) и [Lago](https://getlago.com/docs/guide/wallet-and-prepaid-credits/overview)47).  
Схема минимального ядра (5 таблиц) и расширений квот, спонсорства и биллингового адаптера (6 пакетных таблиц \+ 1 таблица адаптера) сведена ниже.

| Пакет / Контур | Таблица | Ключевые поля, ограничения и индексы |
| :---- | :---- | :---- |
| tariffler (ядро, 5 таблиц) | tf\_features | id, code UNIQUE, kind (boolean, config, consumable, concurrent\_limit), unit\_code NULL. |
| tariffler (ядро) | tf\_plan\_families | id, code UNIQUE, default\_context\_key NULL, metadata jsonb. |
| tariffler (ядро) | tf\_plan\_versions | id, plan\_family\_id FK, version\_no, status (draft, published, archived), published\_at; UNIQUE (plan\_family\_id, version\_no). |
| tariffler (ядро) | tf\_plan\_entitlements | id, plan\_version\_id FK, feature\_id FK, access\_mode (denied, enabled, limited, unlimited), limit\_value bigint NULL, reset\_interval NULL, evaluator\_key, config\_payload jsonb NULL; UNIQUE (plan\_version\_id, feature\_id). |
| tariffler (ядро) | tf\_assignments | id, beneficiary\_type, beneficiary\_id, holder\_type, holder\_id, plan\_family\_id FK, plan\_version\_id FK, context\_key, priority smallint, specificity\_rank smallint, effective\_range tstzrange, status, overage\_consent\_id UUID NULL; GiST-индекс и EXCLUDE по пересечению активных интервалов12. |
| tariffler-quotas (5 таблиц) | tf\_quota\_pools | id, parent\_pool\_id FK NULL, owner\_type, owner\_id, feature\_id, unit\_code, effective\_range tstzrange, granted\_total bigint, reserved\_total bigint, consumed\_total bigint, CHECK (reserved\_total \>= 0 AND consumed\_total \>= 0 AND granted\_total \>= reserved\_total \+ consumed\_total AND parent\_pool\_id IS DISTINCT FROM id)12. |
| tariffler-quotas | tf\_overage\_consents | id, payer\_type, payer\_id, billing\_agreement\_ref, unit\_code, postpaid\_enabled bool, overage\_cap\_units bigint NULL, reserved\_overage bigint, consumed\_overage bigint, effective\_range tstzrange, CHECK (reserved\_overage \>= 0 AND consumed\_overage \>= 0 AND (overage\_cap\_units IS NULL OR overage\_cap\_units \>= reserved\_overage \+ consumed\_overage))12. |
| tariffler-quotas | tf\_reservations | id, idempotency\_scope, idempotency\_key, payload\_hash, pool\_id FK NULL, overage\_consent\_id FK NULL, status (reserved, settled, released, expired, pending\_reconciliation), reserved\_included bigint, reserved\_overage bigint, pinned\_snapshot jsonb, expires\_at; UNIQUE (idempotency\_scope, idempotency\_key). |
| tariffler-quotas | tf\_ledger\_entries | id, pool\_id FK NULL, overage\_consent\_id FK NULL, reservation\_id FK NULL, entry\_type (grant, transfer\_grant, reserve, settle\_included, settle\_billable, absorb\_overrun, release, retro\_adjust, expire), delta\_units bigint, revision\_no int, idempotency\_key UNIQUE, occurred\_at timestamptz. |
| tariffler-quotas | tf\_seat\_allocations | id, pool\_id FK, member\_ref, acquired\_at, released\_at NULL; частичный UNIQUE (pool\_id, member\_ref) WHERE released\_at IS NULL (**S11**)62. |
| tariffler-sponsorship (1 таблица) | tf\_pool\_delegations | id, pool\_id FK, beneficiary\_scope\_type, beneficiary\_scope\_id (например, school\_tenant\_id), jurisdiction\_policy\_key, effective\_range tstzrange, status. |
| App Billium Adapter (1 таблица) | tf\_billing\_outbox | id, fact\_id UNIQUE, stream\_mode (normalized\_net\_billable / gross\_usage), billing\_agreement\_ref, payer\_ref, unit\_code, quantity bigint, supersedes\_fact\_id NULL, source\_partition, seq\_no bigint, occurred\_at, dispatched\_at NULL. |

Для объяснения любого решения на прошлую дату (**S9**) резолвер выполняет детерминированный реплей по срезу tf\_assignments WHERE effective\_range @\> :as\_of AND created\_at \<= :as\_of и сумме проводок tf\_ledger\_entries WHERE occurred\_at \<= :as\_of (опционально дополняя это сохранением компактного аудиторского следа отклонённых проверок). Чтобы исключить встречные взаимоблокировки (40P01) при одновременном захвате общего пула, подлимита и согласия на превышение, глобальный порядок блокировок SELECT ... FOR NO KEY UPDATE фиксируется по table\_rank: 1 — tf\_quota\_pools (сначала корневой пул parent\_pool\_id, затем дочерний подлимит, далее по id ASC), 2 — tf\_overage\_consents (id ASC), 3 — tf\_reservations (id ASC)3.  
Связи между таблицами минимального ядра, квотного контура, спонсорства и биллингового Outbox отражены на ER-диаграмме:

Фрагмент кода  
erDiagram  
    tf\_plan\_families \|\|--o{ tf\_plan\_versions : "publishes"  
    tf\_plan\_families \|\|--o{ tf\_assignments : "groups"  
    tf\_plan\_versions \|\|--o{ tf\_plan\_entitlements : "materializes"  
    tf\_plan\_versions \|\|--o{ tf\_assignments : "pins\_version"  
    tf\_features \|\|--o{ tf\_plan\_entitlements : "defines\_rule"  
    tf\_features \|\|--o{ tf\_quota\_pools : "meters"  
    tf\_quota\_pools \|o--o{ tf\_quota\_pools : "parent\_sublimit"  
    tf\_quota\_pools \|\|--o{ tf\_pool\_delegations : "delegates\_to\_scope"  
    tf\_quota\_pools \|o--o{ tf\_reservations : "reserves\_included"  
    tf\_quota\_pools \|o--o{ tf\_ledger\_entries : "records\_pool\_delta"  
    tf\_quota\_pools \|\|--o{ tf\_seat\_allocations : "holds\_seats"  
    tf\_overage\_consents \|o--o{ tf\_assignments : "covers\_overage"  
    tf\_overage\_consents \|o--o{ tf\_reservations : "reserves\_overage"  
    tf\_overage\_consents \|o--o{ tf\_ledger\_entries : "records\_overage\_delta"  
    tf\_reservations \|o--o{ tf\_ledger\_entries : "settles\_into"  
    tf\_reservations \|o--o{ tf\_billing\_outbox : "emits\_net\_fact"

    tf\_features {  
        uuid id PK  
        varchar code UK  
        varchar kind  
        varchar unit\_code  
    }  
    tf\_plan\_families {  
        uuid id PK  
        varchar code UK  
        varchar default\_context\_key  
        jsonb metadata  
    }  
    tf\_plan\_versions {  
        uuid id PK  
        uuid plan\_family\_id FK  
        int version\_no  
        varchar status  
        timestamptz published\_at  
    }  
    tf\_plan\_entitlements {  
        uuid id PK  
        uuid plan\_version\_id FK  
        uuid feature\_id FK  
        varchar access\_mode  
        bigint limit\_value  
        varchar evaluator\_key  
        jsonb config\_payload  
    }  
    tf\_assignments {  
        uuid id PK  
        varchar beneficiary\_ref  
        varchar holder\_ref  
        uuid plan\_family\_id FK  
        uuid plan\_version\_id FK  
        varchar context\_key  
        smallint priority  
        smallint specificity\_rank  
        tstzrange effective\_range  
        uuid overage\_consent\_id FK  
    }  
    tf\_quota\_pools {  
        uuid id PK  
        uuid parent\_pool\_id FK  
        varchar owner\_ref  
        uuid feature\_id FK  
        tstzrange effective\_range  
        bigint granted\_total  
        bigint reserved\_total  
        bigint consumed\_total  
    }  
    tf\_pool\_delegations {  
        uuid id PK  
        uuid pool\_id FK  
        varchar beneficiary\_scope\_ref  
        varchar jurisdiction\_policy\_key  
        tstzrange effective\_range  
    }  
    tf\_overage\_consents {  
        uuid id PK  
        varchar payer\_ref  
        varchar billing\_agreement\_ref  
        bool postpaid\_enabled  
        bigint overage\_cap\_units  
        bigint reserved\_overage  
        bigint consumed\_overage  
        tstzrange effective\_range  
    }  
    tf\_reservations {  
        uuid id PK  
        varchar idempotency\_key UK  
        varchar payload\_hash  
        uuid pool\_id FK  
        uuid overage\_consent\_id FK  
        varchar status  
        bigint reserved\_included  
        bigint reserved\_overage  
        jsonb pinned\_snapshot  
    }  
    tf\_ledger\_entries {  
        uuid id PK  
        uuid pool\_id FK  
        uuid overage\_consent\_id FK  
        uuid reservation\_id FK  
        varchar entry\_type  
        bigint delta\_units  
        int revision\_no  
        varchar idempotency\_key UK  
        timestamptz occurred\_at  
    }  
    tf\_seat\_allocations {  
        uuid id PK  
        uuid pool\_id FK  
        varchar member\_ref  
        timestamptz acquired\_at  
        timestamptz released\_at  
    }  
    tf\_billing\_outbox {  
        uuid id PK  
        varchar fact\_id UK  
        varchar stream\_mode  
        varchar billing\_agreement\_ref  
        varchar payer\_ref  
        varchar unit\_code  
        bigint quantity  
        varchar source\_partition  
        bigint seq\_no  
    }

| ID и направление | Решение | Конкретная поправка | Адресат | Основание | Критерий будущей проверки |
| :---- | :---- | :---- | :---- | :---- | :---- |
| **STR-01** Ноль vs Безлимит vs Отсутствие | **изменить** | Исключить трактовку 0 \= unlimited (Subscriptionify) и смешивание 0/NULL (laravelcm36). В tf\_plan\_entitlements ввести CHECK: при access\_mode IN ('denied', 'enabled', 'unlimited') требовать limit\_value IS NULL; при access\_mode \= 'limited' требовать limit\_value IS NOT NULL AND limit\_value \>= 0 (где 0 означает ровно 0 включённых единиц под платный overage в **S4**). Отсутствие строки трактовать как «план не высказывается о функции». | tariffler (DDL и доменная модель) | Позволяет без двусмысленности комбинировать два договора, задавать нулевую включённую квоту с постоплатой и явно запрещать функцию. | Тест БД проверяет все 5 состояний (absent, denied, limited=0, limited\>0, unlimited) и отказ CHECK на невалидных комбинациях. |
| **STR-02** Конкурентный резерв в PostgreSQL | **изменить** | Выполнять резерв в транзакции READ COMMITTED (уровень по умолчанию в [PostgreSQL Transaction Isolation](https://www.postgresql.org/docs/current/transaction-iso.html)64), захватывая строки tf\_quota\_pools и tf\_overage\_consents через SELECT ... FOR NO KEY UPDATE в порядке возрастания (table\_rank, id ASC) и выставляя SET LOCAL lock\_timeout \= '2s' *(предположение — порог SLA)* ([PostgreSQL SELECT Locking](https://www.postgresql.org/docs/current/sql-select.html)3). Не применять FOR UPDATE, REPEATABLE READ / SERIALIZABLE и сессионные advisory-блокировки. | tariffler-quotas | FOR UPDATE блокирует FOR KEY SHARE, который PostgreSQL неявно берёт на родительском пуле при INSERT дочерних записей в tf\_reservations и tf\_ledger\_entries, вызывая скрытые дедлоки3; REPEATABLE READ аварийно откатывает ожидающую транзакцию (SQLSTATE 40001\)65; сессионные pg\_advisory\_lock не сбрасываются при ROLLBACK и возврате соединения в пул3. | Нагрузочный тест в 50 конкурентных потоков на **S6** и **S11**: 0 дедлоков (40P01), 0 ошибок сериализации (40001), инвариант reserved \+ consumed \<= granted соблюдён. |
| **STR-03** Диапазоны tstzrange и EXCLUDE | **уточнить** | Использовать тип tstzrange с полуоткрытыми границами \[) и расширение btree\_gist для защиты tf\_assignments от пересекающихся активных назначений в одном семействе и контексте: EXCLUDE USING gist (beneficiary\_type WITH \=, beneficiary\_id WITH \=, plan\_family\_id WITH \=, context\_key WITH \=, effective\_range WITH &&) WHERE (status \= 'active') ([PostgreSQL Range Types](https://www.postgresql.org/docs/current/rangetypes.html)61). | tariffler, tariffler-sponsorship | Граница \[2026-11-01, 2026-12-01) стыкуется с \[2026-12-01, ...) без зазора и наложения на смене месяца (**S9**), а GiST EXCLUDE блокирует только реально пересекающиеся вставки с более высокой конкурентностью, чем SERIALIZABLE61. | Тест стыковки двух месячных периодов в 00:00:00Z успешен; конкурентная вставка накладывающегося диапазона отклоняется с 23P01. |
| **STR-04** Частичные и NULLS NOT DISTINCT индексы | **уточнить** | Применить UNIQUE NULLS NOT DISTINCT для составных ключей с nullable-колонками ([PostgreSQL Unique Indexes](https://www.postgresql.org/docs/current/indexes-unique.html)12), частичный уникальный индекс WHERE released\_at IS NULL для активных мест в tf\_seat\_allocations (**S11**) и частичный индекс WHERE status IN ('reserved', 'pending\_reconciliation') на tf\_reservations (**S12**) ([PostgreSQL Partial Indexes](https://www.postgresql.org/docs/current/indexes-partial.html)). | tariffler-quotas | Сохраняет минимальный размер рабочих индексов активных слотов и незакрытых резервов независимо от объёма исторического архива. | План EXPLAIN запроса проверки открытых резервов окна использует частичный индекс. |
| **STR-05** Обязательность PostgreSQL | **уточнить** | Зафиксировать PostgreSQL как обязательную СУБД для продакшена и интеграционного контура tariffler-testkit, так как tstzrange, btree\_gist и EXCLUDE USING gist отсутствуют в MySQL и SQLite68. | tariffler-testkit, документация | Отказ от возможностей PostgreSQL ради совместимости с SQLite вынудит перенести проверку непересечения интервалов в прикладной код с уязвимостью к race conditions. | CI монорепозитория прогоняет все миграции и тесты гонок на реальном экземпляре PostgreSQL. |

### **3.4. Учёт ресурсов: токены, стриминг, ретраи, места, байты и ручные работы (Вопрос 5\)**

При потоковой генерации ответа (streaming) в [OpenAI Streaming API](https://developers.openai.com/api/reference/resources/chat/subresources/completions/streaming-events/) даже с переданным параметром stream\_options: {"include\_usage": true} все промежуточные чанки содержат "usage": null, а итоговая статистика токенов приходит только в финальном чанке перед \[DONE\] и теряется, если поток прерван или отменён72. Одновременно при сетевом сбое шлюз может выполнить резервную попытку (attempt 2), хотя первый вызов фактически отработал у провайдера. Правила подтверждения и распределения расхода для всех видов ресурсов формализованы ниже.

| ID и направление | Решение | Конкретная поправка | Адресат | Основание | Критерий будущей проверки |
| :---- | :---- | :---- | :---- | :---- | :---- |
| **MTR-01** Непересекающиеся корзины токенов (**S8**) | **изменить** | Фиксировать расход вызова модели четырьмя непересекающимися величинами: input\_uncached, input\_cache\_write (с TTL), input\_cache\_read, output. Для OpenAI вычислять input\_uncached \= prompt\_tokens \- cached\_tokens \- cache\_write\_tokens17; для Anthropic брать input\_tokens напрямую. Дедуплицировать квитанцию по ключу (provider, logical\_operation\_id, attempt\_no) с сохранением provider\_response\_id. | AI Gateway приложения, tariffler-quotas | Исключает двойной учёт 100 кешированных токенов в **S8** и различает повтор доставки одной и той же квитанции (attempt\_no \= 1 \-\> NO-OP) от реального второго вызова модели (attempt\_no \= 2). | Тест **S8** (600 входных с 100 кешированными и 200 выходных): корзины равны 500 / 0 / 100 / 200 (сумма 800); повтор квитанции даёт дельту 0, второй вызов с attempt\_no \= 2 учитывается отдельно. |
| **MTR-02** Прерванный стрим и резервная попытка (**S12**) | **уточнить** | При обрыве стрима без финального usage-чанка74 переводить резерв в pending\_reconciliation (сохраняя удержание единиц, как принято в Edufy *(данные владельца)*), фиксировать оценку (prompt\_estimate \+ streamed\_chunks) и закрывать резерв фоновой сверкой с логом провайдера либо по таймауту политики договора. Если attempt\_no \= 1 прерван инфраструктурным сбоем шлюза/провайдера, а attempt\_no \= 2 успешен — относить затраты attempt 1 на platform\_cogs\_loss, списывая с квоты и счёта клиента только успешный attempt 2\. | AI Gateway приложения, tariffler-quotas | Предотвращает как бесплатную утечку квоты при обрыве клиента, так и двойное списание с пользователя за технические ретраи платформы. | Симуляция обрыва SSE-ответа переводит резерв в pending\_reconciliation и удерживает закрытие биллингового окна до сверки. |
| **MTR-03** Перерасход сверх согласия (absorbed\_overrun) | **изменить** | Заменить в плане термин «спорная часть» на **absorbed\_overrun (поглощённый технический перерасход)** с отдельным булевым флагом претензии. При подтверждении факта actual применять к pinned\_snapshot трёхслойный водопад: 1\) included \= min(actual, pinned\_included\_cap); 2\) billable\_overage \= min(actual \- included, pinned\_consented\_overage\_cap); 3\) absorbed\_overrun \= actual \- included \- billable\_overage76. Дополнительно ограничивать генерацию параметром max\_output\_tokens из объёма резерва. | tariffler-quotas | Постоплата требует явного согласия и ограничена потолком *(данные владельца)* (**S4**, **S6**); перелёт токенизатора сверх included \+ consented\_cap нельзя выставлять в счёт Billium. | Unit-тест водопада: при резерве 200 included \+ 300 consented и факте 540 в Billium передаётся ровно 300, а 40 записываются в леджер как absorb\_overrun37. |
| **MTR-04** Целочисленная шкала кредитов Edufy | **сохранить** | Сохранить в Edufy расчётную единицу пулов credit\_min\_unit (bigint, 1 продуктовый кредит \= 10 000 минимальных единиц *(данные владельца)*). При базовом весе ≥ 1 000 минимальных единиц на стандартный токен все дробные коэффициенты кеширования (1,25×, 0,1×, 0,05×, 0,025×1) выражаются точными целыми числами. | Edufy, tariffler-quotas | Убирает ошибки округления и развязывает внутреннюю себестоимость моделей (COGS), продуктовые кредиты клиента и рублёвую цену кредита в Billium. | Проверка арифметики на всех коэффициентах кеша даёт строго целочисленные значения без дробных остатков37. |
| **MTR-05** Места, байты и разовые работы (**S10**, **S11**) | **изменить** | Применять разные механики к не-токенным ресурсам: 1\) **места (S11)** — режим concurrent\_limit (acquire / release слотов в tf\_seat\_allocations без двухфазного резерва9); 2\) **байты хранения (S11)** — проверка текущего потолка в tariffler-quotas и передача в Billium взвешенного по времени объёма byte за расчётный период (байт × секунда / длина\_периода23); 3\) **внетарифные заказы (S10)** — прямая отправка в Billium потока gross\_usage в обход Tariffler: 2 700 second за 45 минут консультации и 1 event за фиксированный отчёт *(данные владельца)*. | tariffler-quotas, App Billium Adapter | Избавляет Tariffler от искусственных «одноразовых тарифов» ради разовых услуг **S10** и использует штатные единицы Billium (seat/member, byte, second, event *(данные владельца)*). | Автотесты **S10** и **S11**: гонка за 50-е место пропускает ровно одного участника с освобождением после release(); 45-минутная консультация создаёт факт 2 700 second напрямую в Billium. |

### **3.5. Контракт и граница интеграции с Billium (Вопрос 6\)**

Одного сводного месячного отчёта для Billium недостаточно: потеря гранулярности операций делает невозможным точечный перерасчёт исправленного факта (500 \-\> 450\) после смены спонсора в **S7** и скрывает пропуски событий в **S12**. Передача исходных сырых фактов (gross\_usage) также не подходит для тарифных пулов, поскольку Billium принимает ровно один поток на основание начисления (gross\_usage или normalized\_net\_billable *(данные владельца)*) и не управляет межшкольными резервами и спонсорскими лимитами (**S3**, **S6**). Следовательно, целевой режим для тарифных превышений — пооперационная отправка normalized\_net\_billable через транзакционный tf\_billing\_outbox.  
Для устранения расхождения контракта Billium ревизии 2026-10 (внешний HTTP usage.fact.v1 допускает token, но нормализованный факт, метрика и цена в defs.json ограничены единицами call, seat, byte, member, second, event *(данные владельца)*) обходной маппинг токенов в условный event допустим лишь как временная заглушка прототипа, так как он искажает единицу измерения в первичных счетах и актах. Штатное решение — выпустить в axiomasoft/billium обратно совместимую ревизию спецификации 2026-11 с поддержкой единиц token и credit.

| ID и направление | Решение | Конкретная поправка | Адресат | Основание | Критерий будущей проверки |
| :---- | :---- | :---- | :---- | :---- | :---- |
| **BIL-01** Режим потока фактов | **уточнить** | Отправлять из Tariffler через tf\_billing\_outbox пооперационные события normalized\_net\_billable (только для billable\_overage \> 0 и ревизионных дельт коррекции) с детерминированным ключом fact\_id \= tf:{reservation\_id}:rev:{n}. Поток gross\_usage использовать для внетарифных заказов (**S10**) и чистой постоплаты без квот *(данные владельца)*. | App Billium Adapter | Соблюдает ограничение Billium «один поток на основание начисления» *(данные владельца)*, гарантирует идемпотентную однократность при повторах воркера ([Stripe Idempotency](https://docs.stripe.com/api/idempotent_requests)59, [Lago Ingestion](https://getlago.com/docs/guide/events/ingesting-usage)) и сохраняет пооперационный аудит. | Тест **S6**: для A \= 800 факт в Billium не создаётся (0 платных), для B \= 500 уходит один факт normalized\_net\_billable на 300 единиц; повторная отправка Outbox не меняет счёт. |
| **BIL-02** Единицы token / credit и совместимость | **изменить** | Подготовить в axiomasoft/billium ревизию spec/revisions/2026-11: 1\) расширить enum единиц нормализованного факта, метрики и цены в defs.json значениями token и credit; 2\) включить приём usage.fact.v2 по HTTP наряду с v1; 3\) добавить правило трансляции v1 \-\> v2 в upgrade-map.json, сохранив схемы 2026-10 без изменений для старых HTTP-клиентов *(данные владельца)*. | axiomasoft/billium, App Billium Adapter | Снимает рассогласование между HTTP v1 и внутренним v2 без переноса логики квот в Billium и без поломки клиентов, закреплённых на ревизии 2026-10. | Codex сверяет локальные файлы defs.json, upgrade-map.json и requirements.md в billium5; контрактные тесты 2026-10 и 2026-11 зелёные одновременно. |
| **BIL-03** Ретро-коррекция и исходный плательщик (**S7**) | **уточнить** | Передавать при исправлении подтверждённого расхода корректирующий факт usage.fact.v2 (rev \= 2\) со ссылкой на исходный fact\_id (или знаковой дельтой \-50 *(предположение: уточнить точную семантику поля корректировки в локальном requirements.md Billium)*) и реквизитами billing\_agreement\_ref, payer\_ref и occurred\_at из pinned\_snapshot резерва. | axiomasoft/billium, App Billium Adapter | Снятие 24-часового барьера отмены (присущего [Stripe Meter Event Adjustments](https://docs.stripe.com/api/v2/billing/meter-event-adjustments/create?api-version=2026-09-30.preview)) необходимо для перерасчёта закрытых счетов на исходного спонсора и по исходной версии цены (**S7**)28. | Сквозной тест **S7**: коррекция 500 \-\> 450 после смены спонсора уменьшает начисление старого министерства на 10 копеек по прежней ставке 200 коп./1000. |
| **BIL-04** Полнота окна и конфликт ключа (**S12**) | **изменить** | Реализовать перед закрытием расчётного периода в Billium проверку WindowReadinessGate: 1\) нумеровать события каждого потока источника монотонным seq\_no в рамках (source\_partition, window) и блокировать финализацию при обнаружении разрыва последовательности; 2\) блокировать закрытие окна при наличии резервов в статусах reserved или pending\_reconciliation до завершения сверки или истечения буферного окна приёма опоздавших событий (24–72 ч по отраслевой практике [Metronome / UsageBox](https://docs.stripe.com/billing/subscriptions/usage-based/migrate-to-metronome/design-your-migration)31); 3\) при приходе существующего idempotency\_key с иным payload\_hash возвращать 409 Conflict без мутации резерва. | tariffler-quotas, App Billium Adapter | Защищает счёт от недоучёта при потере сообщений в очереди и предотвращает подмену параметров уже зафиксированной операции (**S12**). | Автотест **S12**: пропуск seq\_no и висящий в pending\_reconciliation резерв переводят окно в NOT\_READY\_FOR\_INVOICE; повтор ключа с другим телом возвращает 409\. |

Конечный автомат статусов резерва (tf\_reservations), ревизионных корректировок (**S7**) и барьера готовности биллингового окна WindowReadinessGate (**S12**) показан ниже31:

Фрагмент кода  
stateDiagram-v2  
    \[\*\] \--\> reserved : reserve() успешен (pinned\_snapshot зафиксирован)  
    reserved \--\> settled : settle(actual) получен (водопад included / billable / overrun)  
    reserved \--\> released : release() при отмене до расхода  
    reserved \--\> expired : TTL истёк без старта работы  
    reserved \--\> pending\_reconciliation : обрыв стрима / потеря ответа провайдера (S12)

    pending\_reconciliation \--\> settled : фоновая сверка нашла факт выполнения  
    pending\_reconciliation \--\> released : сверка подтвердила отсутствие вызова

    settled \--\> settled : повтор с тем же payload\_hash (NO-OP) или ретро-коррекция rev+1 (S7)  
    reserved \--\> reserved : тот же ключ с иным payload\_hash возвращает 409 Conflict без мутации (S12)

    state "Барьер WindowReadinessGate перед счётом Billium" as gate {  
        \[\*\] \--\> NOT\_READY : есть reserved / pending\_reconciliation или разрыв seq\_no  
        NOT\_READY \--\> READY\_FOR\_INVOICE : все резервы закрыты и seq\_no непрерывен за окно \+ буфер  
    }

### **3.6. План перехода Edufy, стоп-краны и разграничение видимости (Вопрос 7\)**

При миграции Edufy (a2d9cf7440ce) текущие права на ИИ-агентов из Commerce/Billing сопоставляются с функциями tf\_features и опубликованными PlanVersion, активные гранты ai\_credits переносятся в tf\_quota\_pools (unit\_code \= 'credit\_min\_unit', курс 1 кредит \= 10 000 минимальных единиц) открывающей записью леджера migration\_opening\_balance, согласия на постоплату переносятся в tf\_overage\_consents, а существующие метаданные tariffler в Commerce/Billing выступают ключом идемпотентной сверки *(данные владельца)*. Открытые на момент переключения старые резервы не конвертируются на лету: их сумма отражается как удержание legacy\_hold в пуле, а последующее подтверждение или возврат маршрутизируется по флагу происхождения через адаптер LegacyReservationBridge, доначисляющий неиспользованный остаток в новый пул Tariffler. Возвраты по операциям закрытых исторических периодов проводятся в исходном контуре Commerce/Billing.

| ID и направление | Решение | Конкретная поправка | Адресат | Основание | Критерий будущей проверки |
| :---- | :---- | :---- | :---- | :---- | :---- |
| **MIG-01** Теневой режим (Shadow Mode) | **уточнить** | Включить параллельное асинхронное исполнение проверок доступа и команд reserve/settle/release в Tariffler по копии боевых запросов Edufy Commerce/Billing с теми же (idempotency\_key, occurred\_at, actor, beneficiary, context), записывая расхождения вердиктов и остатков в tf\_shadow\_diffs без влияния на ответ клиенту. | Edufy Commerce/Billing | Выявляет расхождения на пограничных случаях пропущенного контекста (**S5**), отозванного родства (**S2**) и смены юрисдикции школы на дату до боевого переключения. | Минимум 7 суток работы в Shadow Mode *(предположение — целевой SLA)* с 0 необъяснённых расхождений при детерминированном прогоне журнала событий. |
| **MIG-02** Раздельное переключение прав и денег | **сохранить** | Разделить миграцию на два этапа по фича-флагу тенанта/региона: **Этап 1** — переключить проверку прав на агентов и резервирование ai\_credits на Tariffler, сохранив денежные расчёты в текущем Edufy Commerce/Billing; **Этап 2** (строго на границе расчётного месяца 00:00 UTC) — переключить отправку платного превышения на Billium. | Edufy Commerce/Billing, App Billium Adapter | Исключает одновременную замену квотного движка и биллинговой системы и предотвращает дробление месячного счёта между двумя биллингами *(данные владельца)*. | Закрытие как минимум одного полного расчётного периода на Этапе 1 без инцидентов перед стартом Этапа 2\. |
| **MIG-03** Стоп-краны миграции | **уточнить** | Останавливать переход с мгновенным откатом флага маршрутизации при любом из условий: 1\) **\> 0** платных начислений при postpaid\_enabled \= false или на неверного плательщика (**S4**, **S6**, **S7**); 2\) **\> 0** допусков субъекта с отозванным родством Identity (**S2**) или списаний с пула чужой школы (**S3**); 3\) **\> 0** нарушений инварианта granted \- consumed \- reserved \>= 0; 4\) доля расхождений в Shadow Mode \> 0,05% *(предположение — операционный порог)*, не исчезающая после упорядоченной сверки. | Edufy (мониторинг и релиз-автоматика) | Финансовая ошибка плательщика, нарушение согласия на постоплату или пробой семейных/школьных границ доступа критичны с правовой точки зрения. | Интеграционный тест канареечного контура подтверждает автоматическое срабатывание алерта и возврат роутинга в legacy на каждом из 4 триггеров. |
| **MIG-04** Разграничение видимости ролей | **уточнить** | Ограничить API чтения балансов, детализации расхода и счетов проверками Identity, School, Government *(данные владельца)* и скоупами AzGuard54 в строгом соответствии с матрицей видимости ниже. | Edufy, tariffler-sponsorship | Исключает раскрытие домашних занятий и платежей семьи школе/министерству, персональных данных учеников — министерству, а данных ребёнка — взрослому с отозванным правом (**S2**). | Автотесты авторизации подтверждают 403 / фильтрацию полей на всех запрещённых пересечениях ролей и контекстов. |

Матрица допустимой видимости данных в Edufy *(на основе данных владельца о сервисах Identity, School, Government)*:

| Разрез сведений | Семья (подтверждённый взрослый в Identity; при отзыве в S2 — полный отказ 403\) | Школа (подтверждённое членство администратора в School) | Министерство (подтверждённая юрисдикция Government на дату) |
| :---- | :---- | :---- | :---- |
| Домашние занятия (home\_study), семейный пул и счета родителей | **Полный доступ** (остаток пула, расход своих детей дома, согласия на постоплату, семейные счета) | **Запрещено** (школа не видит домашнюю активность, баланс и платежи семьи) | **Запрещено** (вне контура государственного финансирования) |
| Школьные занятия ученика (school\_lesson) | **Только статус доступности функции** для своего ребёнка (без цен, лимитов школы и договоров региона) | **Операционный доступ в рамках своей школы** (расход своих учеников на уроках, остаток пула/подлимита школы) | **Обезличенные агрегаты по школам региона** (выборка квот и превышений без ФИО детей и без содержимого диалогов) |
| Собственные договоры самооплаты и потолки overage школы (**S4**) | **Запрещено** | **Полный доступ** к своим договорам, потолкам согласия и собственным счетам | **Запрещено** для частных самооплачиваемых договоров (**S4**, случай 1); в смешанном договоре видна только часть своего пула |
| Региональный пул министерства и его счета (**S3**, **S6**, **S7**) | **Запрещено** | **Только собственный подлимит/транш школы** (данные соседних школ скрыты) | **Полный доступ** к общему пулу, распределению лимитов между подведомственными школами, своим счетам и кредит-нотам |

## **4\. Расчёт S6–S7 и верификация на контрольных ситуациях S1–S12**

### **Пошаговый математический расчёт S6 и S7**

Исходные условия: в общем пуле министерства M1 находится 1 000 токенов; для школы B министерство M1 согласовало до 300 платных токенов (postpaid\_enabled \= true, overage\_cap\_units \= 300, payer\_ref \= M1); ставка равна 200 копеек за 1 000 токенов (0,2 копейки за 1 токен), налоги и скидки равны 037.

> 1. **Резерв школы A на 800 токенов (S6):** координатор блокирует пул P\_M1 (FOR NO KEY UPDATE). Свободно 1 000 \>= 800, создаётся резерв R\_A (reserved\_included \= 800, reserved\_overage \= 0). В пуле P\_M1 остаётся доступно 1 000 \- 800 \= 200 токенов.  
> 2. **Резерв школы B на 500 токенов при разрешённой постоплате (S6):** из пула P\_M1 забирается весь свободный остаток reserved\_included \= min(500, 200\) \= 200 токенов (P\_M1.available \= 0), а непокрытый дефицит 500 \- 200 \= 300 токенов проходит проверку потолка постоплаты (300 \<= 300\) и резервируется как reserved\_overage \= 300\. В pinned\_snapshot резерва R\_B сохраняются included\_cap \= 200, consented\_overage\_cap \= 300, payer\_ref \= M1, billing\_agreement\_ref \= C\_M1.  
> 3. **Альтернативная ветка S6 при запрете постоплаты (postpaid\_enabled \= false):** запрос школы B на 500 токенов превышает доступный остаток пула (200 токенов), согласие на постоплату отсутствует, поэтому транзакция резервирования **атомарно отклоняется до запуска дорогой работы** (QuotaExceededException). Для B резервируется 0 токенов, а в общем пуле сохраняются свободными 200 токенов37.  
> 4. **Подтверждение обеих работ и расчёт счёта (S6):** после подтверждения actual\_A \= 800 и actual\_B \= 500 общим пулом покрыто 800 \+ 200 \= 1 000 токенов (100% пула), а платное превышение составляет 0 (A) \+ 300 (B) \= 300 токенов. К оплате в Billium предъявляется 300 × 200 / 1 000 \= 60 копеек (0,60 руб.) на счёт министерства M137. *(Примечание: в договорной конструкции типа **S4**, где плательщиком за превышение записана сама школа B, те же 60 копеек уходят на payer\_ref \= School\_B).*  
> 5. **Повтор факта и коррекция с 500 до 450 после смены спонсора школы B на M2 (S7):** приход дубликата старого факта (500 токенов с тем же ключом идемпотентности и хешем тела) гасится без изменений (Δ \= 0 токенов, Δ \= 0 копеек). Последующее официальное исправление старой операции R\_B с 500 до 450 токенов (ревизия 2, дельта расхода \-50 токенов) пересчитывается строго по сохранённому pinned\_snapshot операции R\_B: включённая доля остаётся min(450, 200\) \= 200 токенов (уменьшение расхода сначала сокращает платный слой), платный объём снижается с 300 до min(450 \- 200, 300\) \= 250 токенов (Δ \= \-50 платных токенов), новая стоимость по исходной ставке 200 коп./1000 равна 250 × 200 / 1 000 \= 50 копеек, а разница **\-10 копеек (-0,10 руб.)** зачисляется корректировкой счёта / кредит-нотой на счёт **прежнего спонсора M1** ([Kill Bill HA Un-parenting](https://docs.killbill.io/latest/ha)28). Счёт нового спонсора M2 остаётся нетронутым (0 копеек).

| Этап S6–S7 | Доступно в пуле M1 | Покрыто пулом (A / B) | Платный объём B | Начисление / дельта в Billium | Счёт плательщика |
| :---- | :---- | :---- | :---- | :---- | :---- |
| До начала операций | 1 000 | 0 / 0 | 0 | 0 коп. | — |
| S6: резерв A \= 800, затем B \= 500 (постоплата до 300\) | 0 (1 000 в резерве) | резерв 800 / 200 | резерв 300 | 0 коп. (ожидание факта) | Зафиксирован M1 в pinned\_snapshot |
| S6 (ветка запрета постоплаты): запрос B \= 500 | 200 (800 за A) | резерв 800 / 0 | 0 | 0 коп. | Отказ B до начала работы |
| S6: подтверждение A \= 800, B \= 500, выставление счёта | 0 (1 000 списано) | 800 / 200 (всего **1 000**) | **300 токенов** | **\+60 копеек** | **Министерство M1** |
| S7: переход B \-\> M2, приход повтора факта 500 | 0 | 800 / 200 | 300 токенов (Δ \= 0\) | **0 копеек** (NO-OP) | Без изменений |
| S7: исправление старой операции B с 500 до 450 | 0 | 800 / 200 (Δ \= 0\) | **250 токенов** (Δ \= \-50) | **\-10 копеек** (итого 50 коп.) | **Исходное министерство M1** (M2 \= 0\) |

Последовательность команд, блокировок и проводок в сценариях **S6** и **S7** представлена на диаграмме взаимодействия28:

Фрагмент кода  
sequenceDiagram  
    autonumber  
    participant SA as Школа A  
    participant SB as Школа B  
    participant TQ as Tariffler Quotas (Central DB)  
    participant BL as Billium

    Note over TQ: Общий пул M1 \= 1 000 токенов, потолок overage B \= 300 (плательщик M1, 200 коп. за 1 000\)  
    SA-\>\>TQ: reserve(800)  
    TQ--\>\>SA: OK (included \= 800, остаток пула M1 \= 200\)

    alt Постоплата разрешена (postpaid\_enabled \= true, cap \= 300\)  
        SB-\>\>TQ: reserve(500)  
        TQ--\>\>SB: OK (included \= 200 из M1, overage \= 300, pinned\_snapshot \= M1)  
        SA-\>\>TQ: settle(R\_A, actual \= 800\)  
        SB-\>\>TQ: settle(R\_B, actual \= 500\)  
        TQ-\>\>BL: Outbox fact rev=1 (300 token, payer \= M1, agreement \= C\_M1)  
        BL--\>\>BL: Счёт M1 на \+60 копеек (покрыто пулом 1 000 токенов)  
    else Постоплата запрещена (postpaid\_enabled \= false)  
        SB-\>\>TQ: reserve(500) при доступных 200  
        TQ--\>\>SB: Отказ QuotaExceeded до старта работы (в пуле M1 остаётся 200\)  
    end

    Note over SB,TQ: S7: Школа B переходит к новому спонсору M2  
    SB-\>\>TQ: Повтор старого факта R\_B (500, тот же ключ и хеш)  
    TQ--\>\>SB: Идемпотентный NO-OP (дельта \= 0 токенов, 0 копеек)  
    SB-\>\>TQ: Коррекция R\_B rev=2 (actual \= 450 вместо 500\)  
    Note over TQ: Пересчёт по pinned\_snapshot R\_B: included \= 200, billable \= 250 (дельта \= \-50)  
    TQ-\>\>BL: Outbox корректирующий факт rev=2 (-50 token, payer \= M1, agreement \= C\_M1)  
    BL--\>\>BL: Кредит-нота / корректировка \-10 копеек на счёт M1 (итого 50 коп., счёт M2 \= 0\)

### **Сводная проверка всех контрольных ситуаций S1–S12**

| Код | Контрольная ситуация | Решение в доработанной архитектуре и проверяемый инвариант |
| :---- | :---- | :---- |
| **S1** | Покупка электронного журнала и выпуск новой версии тарифа | Assignment школы хранит ссылку на неизменяемый plan\_version\_id \= v1 (access\_mode \= 'enabled'). Повторные чтения идемпотентны и не записывают состояние в БД (в отличие от Pennant); публикация v2 не меняет условий действующего назначения34. |
| **S2** | Семейный пул на двух детей и отзыв права у второго взрослого | До обращения к семейному пулу порт AuthorityVerifier проверяет полномочия в Identity *(данные владельца)*: запрос второго взрослого отклоняется с 403, тогда как первый родитель и оба ребёнка в контексте home\_study продолжают расходовать общий FamilyPool. |
| **S3** | Министерство и две школы: общий пул с подлимитом vs выделенный объём | В центральной БД (COV-04, COV-05) подлимит (parent\_pool\_id) позволяет гибко делить общий пул без заморозки невыбранного остатка, а выделенный пул (transfer\_grant) полностью изолирует школы от взаимного ожидания блокировок и гарантирует твёрдую квоту. |
| **S4** | Частная школа на самооплате vs база министерства \+ потолок школы | Ранг специфичности (COV-03) направляет частную школу в её самооплачиваемый договор мимо регионального пула. Во втором договоре назначение связывает pool \= Ministry и overage\_consent \= School (cap \= M): после исчерпания квоты министерства до M платит школа, выше M следует отказ. |
| **S5** | Ребёнок учится в школе и дома, контекст в запросе пропущен | Правило fail-closed (COV-02): при context\_key \= null и наличии у ребёнка назначений в school\_lesson и home\_study возвращается AmbiguousContextException (422) без резервирования средств. |
| **S6** | Пул 1 000, A \= 800, B \= 500, согласие 300, 200 коп./1000 | Покрыто пулом 1 000 (800 \+ 200), к оплате 300 токенов \= 60 копеек; при запрете постоплаты запрос B отклоняется до начала работы, оставляя 200 токенов в пуле37. |
| **S7** | Переход B к новому спонсору, дубль и коррекция 500 \-\> 450 | Дубль отсекается идемпотентностью (0 коп.); коррекция по pinned\_snapshot уменьшает платный объём до 250 токенов (-50) и начисляет корректировку \-10 копеек (итог 50 коп.) на счёт **исходного** спонсора по исходной ставке37. |
| **S8** | 600 входных (100 в кеше) и 200 выходных; повтор vs 2-й вызов | Сохраняются непересекающиеся корзины input\_uncached \= 500, input\_cache\_read \= 100, output \= 200 (итого 800\)17. Ключ (provider, logical\_operation\_id, attempt\_no) отличает повторную доставку квитанции (attempt\_no \= 1\) от второго вызова модели (attempt\_no \= 2). |
| **S9** | Годовая оплата \-\> 12 ежемесячных грантов, ретрай и смена условий | Планировщик выпускает гранты с ключом grant:{schedule\_id}:p:{1..12}:rev:{r} и диапазонами tstzrange \[)61. Повтор подтверждения оплаты идемпотентен; смена условий на границе месяца k аннулирует будущие интервалы \>= k и создаёт rev 2, сохраняя неизменной историю месяцев 1..k-1. |
| **S10** | Вне тарифа: 45 минут консультации и 1 отчёт за фикс-цену | Оба заказа идут в обход Tariffler (MTR-05) прямыми фактами gross\_usage в Billium: акт консультации передаёт 2 700 second, сдача отчёта — 1 event *(данные владельца)*. |
| **S11** | Конкурентное занятие 50-го места; учёт байтов хранения за период | Для мест — блокировка FOR NO KEY UPDATE на пуле concurrent\_limit и частичный уникальный индекс активных слотов (STR-02, STR-04): 50-е место занимает один запрос, второй получает отказ, release() освобождает слот3. Для хранения — онлайн-лимит текущих байтов и передача средневзвешенных по времени byte за период в Billium37. |
| **S12** | Потеря ответа, тот же ключ с другим телом, пробел в потоке | Повтор с тем же хешем возвращает исходный результат59; операция без ответа удерживает резерв в pending\_reconciliation; повтор ключа с другим payload\_hash отклоняется с 409 Conflict; пропуск seq\_no или открытый резерв блокируют WindowReadinessGate до устранения пробела и сверки (BIL-04). |

## **5\. Порядок дальнейшей детализации плана агентом Codex**

Для подготовки финального технического задания перед этапом кодирования, миграций и запуска тестов агенту **Codex** рекомендуется детализировать архитектурный план строго в следующем порядке:

> 1. **Локальная верификация контрактов экосистемы AxiomaSoft:** изучить в рабочем окружении файлы packman/packages/plugins/src/Contracts/Registry/ExtensionPlugin.php, packman/docs/reference/installation.md, azguard/docs/guides/tenants-and-scopes.md, tenant/docs/architecture/laravel-profiles.md, а также billium/docs/requirements.md и billium/spec/revisions/2026-10/{schema/common/defs.json,upgrade-map.json} *(данные владельца)*54, выписав точные сигнатуры реестра плагинов, переноса tenant-контекста в очереди и полей корректирующего факта в Billium.  
> 2. **Фиксация DDL и доменных контрактов ядра axiomasoft/tariffler (5 таблиц):** описать миграции PostgreSQL для tf\_features, tf\_plan\_families, tf\_plan\_versions, tf\_plan\_entitlements, tf\_assignments, включая CHECK-правила нуля/безлимита (STR-01), tstzrange \[) с EXCLUDE USING gist (STR-03) и компиляцию шаблонов при публикации (COV-01).  
> 3. **Фиксация DDL и протокола конкурентного резерва tariffler-quotas (5 таблиц на центральном соединении):** специфицировать tf\_quota\_pools, tf\_overage\_consents, tf\_reservations, tf\_ledger\_entries, tf\_seat\_allocations, переходы статусов резерва, JSON-схему pinned\_snapshot (PKG-04), порядок блокировок FOR NO KEY UPDATE (STR-02) и формулу трёхслойного водопада с absorbed\_overrun (MTR-03).  
> 4. **Спецификация пакета tariffler-sponsorship (1 таблица \+ порты полномочий):** описать таблицу tf\_pool\_delegations, контракт AuthorityVerifier для интеграции с Identity/School/Government, полный порядок сортировки приоритетов (COV-03) и строгую валидацию context\_key (COV-02).  
> 5. **Проект ревизии 2026-11 для axiomasoft/billium и Outbox-адаптера приложения:** подготовить изменения defs.json и upgrade-map.json для единиц token и credit и HTTP-приёма usage.fact.v2 с сохранением совместимости 2026-10 (BIL-02), схему tf\_billing\_outbox (BIL-01), формат ревизионных коррекций (BIL-03) и барьер WindowReadinessGate (BIL-04).  
> 6. **Спецификация нормализаторов ресурсов приложения:** описать раскладку непересекающихся корзин токенов OpenAI/Anthropic и целочисленный перевод в credit\_min\_unit (MTR-01, MTR-04), обработку прерванного стриминга и резервных попыток (MTR-02), расчёт байт-секунд хранения и прямой маршрут разовых услуг **S10** в Billium (MTR-05).  
> 7. **Регламент поэтапного перехода Edufy и матрица авторизации чтения:** зафиксировать маппинг текущих прав, грантов ai\_credits и legacy\_hold, протокол Shadow Mode (MIG-01), двухфазный cutover с четырьмя автоматическими стоп-кранами (MIG-02, MIG-03) и правила фильтрации проекций чтения для семьи, школы и министерства (MIG-04).  
> 8. **Спецификация проверочного набора tariffler-testkit:** оформить контрольные ситуации **S1–S12** (включая точные контрольные суммы **S6–S7** и многопоточные стресс-тесты на PostgreSQL) как обязательную приёмочную матрицу для последующей реализации пакетов.

#### **Источники**

> 1. Prompt caching \| OpenAI API, [https\://developers.openai.com/api/docs/guides/prompt-caching](https://developers.openai.com/api/docs/guides/prompt-caching)  
> 2. Prompt caching \- Claude Platform Docs, [https\://platform.claude.com/docs/en/build-with-claude/prompt-caching](https://platform.claude.com/docs/en/build-with-claude/prompt-caching)  
> 3. [https\://www\.postgresql.org/docs/current/explicit-locking.html](https://www.postgresql.org/docs/current/explicit-locking.html)  
> 4. [https\://tenancyforlaravel.com/docs/v3/queues/](https://tenancyforlaravel.com/docs/v3/queues/)  
> 5. [https\://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/schema/common/defs.json](https://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/schema/common/defs.json)  
> 6. [https\://github.com/axiomasoft/azguard/blob/42bdb639d3ab4ea2571c3026113cac7727c88b18/docs/guides/tenants-and-scopes.md](https://github.com/axiomasoft/azguard/blob/42bdb639d3ab4ea2571c3026113cac7727c88b18/docs/guides/tenants-and-scopes.md)  
> 7. [https\://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/packages/plugins/src/Contracts/Registry/ExtensionPlugin.php](https://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/packages/plugins/src/Contracts/Registry/ExtensionPlugin.php)  
> 8. [https\://github.com/axiomasoft/tenant/blob/6325c62d5a9c0afe1f7bce769b32b7b24c726294/docs/architecture/laravel-profiles.md](https://github.com/axiomasoft/tenant/blob/6325c62d5a9c0afe1f7bce769b32b7b24c726294/docs/architecture/laravel-profiles.md)  
> 9. [https\://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/docs/requirements.md](https://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/docs/requirements.md)  
> 10. [https\://laravel.com/framework/docs/releases](https://laravel.com/framework/docs/releases)  
> 11. [https\://filamentphp.com/docs/5.x/plugins/panel-plugins](https://filamentphp.com/docs/5.x/plugins/panel-plugins)  
> 12. Documentation: 19: 5.5. Constraints \- PostgreSQL, [https\://www\.postgresql.org/docs/current/ddl-constraints.html](https://www.postgresql.org/docs/current/ddl-constraints.html)  
> 13. Laravel 13: New Features, PHP Version & Upgrade Guide (2026), [https\://laracopilot.com/blog/laravel-13/](https://laracopilot.com/blog/laravel-13/)  
> 14. PHP: PHP 8.5 Release Announcement, [https\://www\.php.net/releases/8.5/en.php](https://www.php.net/releases/8.5/en.php)  
> 15. PHP: PHP 8.5 Release Announcement, [https\://www\.php.net/releases/8.5/es.php](https://www.php.net/releases/8.5/es.php)  
> 16. Context \| Laravel 12.x \- The clean stack for Artisans and agents, [https\://laravel.com/framework/docs/12.x/context](https://laravel.com/framework/docs/12.x/context)  
> 17. revoltify/subscriptionify: Feature-based subscription management for, [https\://github.com/revoltify/subscriptionify](https://github.com/revoltify/subscriptionify)  
> 18. Anthropic Claude API Prompt Caching and Token Efficiency Guide, [https\://hidekazu-konishi.com/entry/anthropic\_claude\_api\_prompt\_caching\_and\_token\_efficiency.html](https://hidekazu-konishi.com/entry/anthropic_claude_api_prompt_caching_and_token_efficiency.html)  
> 19. Anthropic Prompt Caching Saves 90% — Here's the One Caveat, [https\://dev.to/gabrielanhaia/anthropic-prompt-caching-saves-90-heres-the-one-caveat-nobody-mentions-258k](https://dev.to/gabrielanhaia/anthropic-prompt-caching-saves-90-heres-the-one-caveat-nobody-mentions-258k)  
> 20. Prompt Caching in the API \- OpenAI, [https\://openai.com/index/api-prompt-caching/](https://openai.com/index/api-prompt-caching/)  
> 21. Ingest usage \- Lago \- Getlago, [https\://getlago.com/docs/guide/events/ingesting-usage](https://getlago.com/docs/guide/events/ingesting-usage)  
> 22. Lago Billable Metrics Api \- APIs.io, [https\://apis.io/apis/lago/lago-billable-metrics-api/](https://apis.io/apis/lago/lago-billable-metrics-api/)  
> 23. Recurring vs metered \- Lago \- Getlago, [https\://getlago.com/docs/guide/billable-metrics/recurring-vs-metered](https://getlago.com/docs/guide/billable-metrics/recurring-vs-metered)  
> 24. GitHub \- getlago/lago-api at opentechhub.io, [https\://github.com/getlago/lago-api?ref=opentechhub.io](https://github.com/getlago/lago-api?ref=opentechhub.io)  
> 25. license \- getlago/lago-go-client · GitHub, [https\://github.com/getlago/lago-go-client/blob/main/LICENSE](https://github.com/getlago/lago-go-client/blob/main/LICENSE)  
> 26. getlago/lago-cli \- GitHub, [https\://github.com/getlago/lago-cli](https://github.com/getlago/lago-cli)  
> 27. [https\://openmeter.io/docs/billing/entitlements/grant](https://openmeter.io/docs/billing/entitlements/grant)  
> 28. [https\://docs.killbill.io/latest/ha](https://docs.killbill.io/latest/ha)  
> 29. [https\://docs.stripe.com/api/billing/meter-event/create](https://docs.stripe.com/api/billing/meter-event/create)  
> 30. [https\://docs.stripe.com/api/v2/billing/meter-event-adjustments/create?api-version=2026-09-30.preview](https://docs.stripe.com/api/v2/billing/meter-event-adjustments/create?api-version=2026-09-30.preview)  
> 31. [https\://usagebox.com/articles/idempotent-usage-metering-dedup-late-events](https://usagebox.com/articles/idempotent-usage-metering-dedup-late-events)  
> 32. [https\://context7.com/revoltify/subscriptionify](https://context7.com/revoltify/subscriptionify)  
> 33. Subscriptionify: Feature-Based Subscription Management for Laravel, [https\://msaied.com/articles/subscriptionify-feature-based-subscription-management-for-laravel](https://msaied.com/articles/subscriptionify-feature-based-subscription-management-for-laravel)  
> 34. Tashil: Laravel Subscription Plans & Feature Limits \- Mohamed Said, [https\://msaied.com/articles/tashil-add-subscription-plans-and-feature-usage-limits-to-laravel](https://msaied.com/articles/tashil-add-subscription-plans-and-feature-usage-limits-to-laravel)  
> 35. Laravel Subby, [https\://bpuig.github.io/laravel-subby/v6.x/](https://bpuig.github.io/laravel-subby/v6.x/)  
> 36. laravelcm/laravel-subscriptions \- Packagist.org, [https\://packagist.org/packages/laravelcm/laravel-subscriptions](https://packagist.org/packages/laravelcm/laravel-subscriptions)  
> 37. Entitlement \| OpenMeter by Kong, [https\://openmeter.io/docs/billing/entitlements/entitlement](https://openmeter.io/docs/billing/entitlements/entitlement)  
> 38. Usage Limits and Cost Control \| OpenMeter by Kong, [https\://openmeter.io/use-cases/usage-limits](https://openmeter.io/use-cases/usage-limits)  
> 39. Rinvex Subscriptions部署指南：生产环境最佳实践与性能优化, [https\://blog.csdn.net/gitblog\_00944/article/details/155757614](https://blog.csdn.net/gitblog_00944/article/details/155757614)  
> 40. Laravel Pennant \- The clean stack for Artisans and agents \- Laravel, [https\://laravel.com/framework/docs/pennant](https://laravel.com/framework/docs/pennant)  
> 41. GitHub \- laravel/pennant: A simple, lightweight library for managing, [https\://github.com/laravel/pennant](https://github.com/laravel/pennant)  
> 42. Ship Code Safely with Laravel Pennant Feature Flags \| PHP Architect, [https\://www\.phparch.com/2026/07/19602/](https://www.phparch.com/2026/07/19602/)  
> 43. [https\://github.com/openmeterio/openmeter](https://github.com/openmeterio/openmeter)  
> 44. killbill/LICENSE at master \- GitHub, [https\://github.com/killbill/killbill/blob/master/LICENSE](https://github.com/killbill/killbill/blob/master/LICENSE)  
> 45. TransactionStatus.java \- killbill-api \- GitHub, [https\://github.com/killbill/killbill-api/blob/master/src/main/java/org/killbill/billing/payment/api/TransactionStatus.java](https://github.com/killbill/killbill-api/blob/master/src/main/java/org/killbill/billing/payment/api/TransactionStatus.java)  
> 46. Account \- Kill Bill, [https\://apidocs.killbill.io/account](https://apidocs.killbill.io/account)  
> 47. Customer invoice balance \- Stripe Documentation, [https\://docs.stripe.com/billing/customer/balance](https://docs.stripe.com/billing/customer/balance)  
> 48. The Credit Grant object \| Stripe API Reference, [https\://docs.stripe.com/api/billing/credit-grant/object](https://docs.stripe.com/api/billing/credit-grant/object)  
> 49. Migrate to billing meters \- Stripe Documentation, [https\://docs.stripe.com/billing/subscriptions/usage-based-legacy/migration-guide](https://docs.stripe.com/billing/subscriptions/usage-based-legacy/migration-guide)  
> 50. [https\://docs.stripe.com/api/billing/meter/object](https://docs.stripe.com/api/billing/meter/object)  
> 51. Prepaid credits and wallets: bill usage against a balance \- Getlago, [https\://getlago.com/docs/guide/wallet-and-prepaid-credits/overview](https://getlago.com/docs/guide/wallet-and-prepaid-credits/overview)  
> 52. @openaudr/audr-sink-lago \- npm, [https\://www\.npmjs.com/package/@openaudr/audr-sink-lago](https://www.npmjs.com/package/@openaudr/audr-sink-lago)  
> 53. getlago/lago: Open Source Metering and Usage Based Billing API, [https\://github.com/getlago/lago](https://github.com/getlago/lago)  
> 54. README.md \- AI Hub \- GitHub, [https\://github.com/wuwx/ai-hub/blob/main/README.md](https://github.com/wuwx/ai-hub/blob/main/README.md)  
> 55. Hosting all your PHP packages together in a monorepo, [https\://blog.logrocket.com/hosting-all-your-php-packages-together-in-a-monorepo/](https://blog.logrocket.com/hosting-all-your-php-packages-together-in-a-monorepo/)  
> 56. [https\://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/docs/reference/installation.md](https://github.com/axiomasoft/packman/blob/6e8b283dff3b5f953d51d8ba809512560b3afbce/docs/reference/installation.md)  
> 57. How Database-per-Tenant Multi-Tenancy Works in Laravel (Central, [https\://dev.to/eramitgupta/how-database-per-tenant-multi-tenancy-works-in-laravel-central-vs-tenant-4f4p](https://dev.to/eramitgupta/how-database-per-tenant-multi-tenancy-works-in-laravel-central-vs-tenant-4f4p)  
> 58. Queued Jobs in a Multi-Tenant Laravel App, [https\://saas-laravel.com/blog/laravel-multi-tenant-queues.html](https://saas-laravel.com/blog/laravel-multi-tenant-queues.html)  
> 59. Idempotent requests \| Stripe API Reference, [https\://docs.stripe.com/api/idempotent\_requests](https://docs.stripe.com/api/idempotent_requests)  
> 60. PostgreSQL JSONB vs JSON: Indexing,… \- JusDB, [https\://www\.jusdb.com/blog/postgresql-jsonb-vs-json-indexing-performance](https://www.jusdb.com/blog/postgresql-jsonb-vs-json-indexing-performance)  
> 61. [https\://www\.postgresql.org/docs/current/rangetypes.html](https://www.postgresql.org/docs/current/rangetypes.html)  
> 62. Documentation: 19: 11.8. Partial Indexes \- PostgreSQL, [https\://www\.postgresql.org/docs/current/indexes-partial.html](https://www.postgresql.org/docs/current/indexes-partial.html)  
> 63. Explicit Locking in PostgreSQL \- Medium, [https\://medium.com/@mr-yakar/explicit-locking-in-postgresql-6ed90ddc7e16](https://medium.com/@mr-yakar/explicit-locking-in-postgresql-6ed90ddc7e16)  
> 64. Documentation: 7.1: BEGIN \- PostgreSQL, [https\://www\.postgresql.org/docs/7.1/sql-begin.html](https://www.postgresql.org/docs/7.1/sql-begin.html)  
> 65. [https\://www\.postgresql.org/docs/current/transaction-iso.html](https://www.postgresql.org/docs/current/transaction-iso.html)  
> 66. [https\://www\.postgresql.org/docs/current/sql-select.html](https://www.postgresql.org/docs/current/sql-select.html)  
> 67. 5 PostgreSQL locking behaviors that trip people up \- DEV Community, [https\://dev.to/shinyakato\_/5-postgresql-locking-behaviors-that-trip-people-up-4k7n](https://dev.to/shinyakato_/5-postgresql-locking-behaviors-that-trip-people-up-4k7n)  
> 68. PostgreSQL EXCLUDE Constraints: Overlapping Range Prevention, [https\://www\.sqlfmt.app/blog/postgresql-exclude-constraints](https://www.sqlfmt.app/blog/postgresql-exclude-constraints)  
> 69. 18: F.8. btree\_gist — GiST operator classes with B-tree behavior, [https\://www\.postgresql.org/docs/current/btree-gist.html](https://www.postgresql.org/docs/current/btree-gist.html)  
> 70. Avoiding range overlaps in PostgreSQL with EXCLUDE constraint, [https\://dev.to/franckpachot/postgresql-exclude-constraints-for-better-concurrency-than-serializable-pob](https://dev.to/franckpachot/postgresql-exclude-constraints-for-better-concurrency-than-serializable-pob)  
> 71. Documentation: 19: 11.6. Unique Indexes \- PostgreSQL, [https\://www\.postgresql.org/docs/current/indexes-unique.html](https://www.postgresql.org/docs/current/indexes-unique.html)  
> 72. Issue with Token Usage in Streaming Responses \- Bugs, [https\://community.openai.com/t/issue-with-token-usage-in-streaming-responses/892449](https://community.openai.com/t/issue-with-token-usage-in-streaming-responses/892449)  
> 73. Streaming OpenAI chat completions with usage in Python, [https\://thesmartoken.com/topics/streaming-openai-chat-completions-usage-python-stream-options](https://thesmartoken.com/topics/streaming-openai-chat-completions-usage-python-stream-options)  
> 74. [https\://developers.openai.com/api/reference/resources/chat/subresources/completions/streaming-events/](https://developers.openai.com/api/reference/resources/chat/subresources/completions/streaming-events/)  
> 75. [https\://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/upgrade-map.json](https://github.com/axiomasoft/billium/blob/b7a165b045a053dde17373ffb1246e2490f808a8/spec/revisions/2026-10/upgrade-map.json)  
> 76. [unknown\_url](http://docs.google.com/unknown_url)  
> 77. Design your migration \| Stripe Documentation, [https\://docs.stripe.com/billing/subscriptions/usage-based/migrate-to-metronome/design-your-migration](https://docs.stripe.com/billing/subscriptions/usage-based/migrate-to-metronome/design-your-migration)  
> 78. The Idempotency Token Pattern Every Event-Driven System Forgets, [https\://dev.to/gabrielanhaia/the-idempotency-token-pattern-every-event-driven-system-forgets-until-3-am-2fk2](https://dev.to/gabrielanhaia/the-idempotency-token-pattern-every-event-driven-system-forgets-until-3-am-2fk2)