# GitHub Actions Tariffler

В основе — опубликованная ревизия CoreX `84374d24600ddf9b76261a249f479024417a67a2`. В её основном workflow есть классификация изменений, матрица PHP, PostgreSQL, выбор проверок при ручном запуске и единый итог. В distribution-proof проверяются чистые установки дистрибутива. Для Tariffler архив собирается один раз и передаётся двум независимым потребителям. [CoreX CI](https://github.com/axiomasoft/corex/blob/84374d24600ddf9b76261a249f479024417a67a2/.github/workflows/ci.yml) · [CoreX distribution proof](https://github.com/axiomasoft/corex/blob/84374d24600ddf9b76261a249f479024417a67a2/.github/workflows/distribution-proof.yml)

### Jobs и параллельность

| Job | Когда / после чего | Что доказывает |
|---|---|---|
| plan, workflow | Стартуют параллельно на PR, main, merge queue и ручном запуске | Классификация дерева/изменений, actionlint, аудит workflows через zizmor и целостность таблицы задач и регрессионные проверки самого CI. |
| quality | После plan | Строгая проверка Composer-манифестов, аудит lockfile, стиль и статический анализ. |
| unit ×2 | После plan, PHP 8.4 и 8.5 независимо | Чистые доменные проверки на Laravel 13, воспроизводимые из root composer.lock. |
| postgres | После plan, PHP 8.4, PostgreSQL 16 | Миграции с btree_gist, temporal/FK, два живых соединения для общей квоты и мест, восстановление и outbox. Отдельная БД на job. |
| archive | После plan, параллельно с quality/unit/postgres | Единственный ZIP-кандидат или набор ZIP одного выпуска и индекс Composer, доступные в artifact tariffler-dist. |
| consumer ×2 | После archive, PHP 8.4 и 8.5 параллельно, PostgreSQL 16 | Распаковка одного и того же dist. Каждое приложение ставится в новом каталоге за пределами исходников, из feed, с проверкой реальных provider, миграций, классов и discovery. |
| Tariffler CI gate | После всех jobs, включая fail/cancel/skip | Проверяет точный набор ожидаемых результатов. Пропуск требовавшегося job, потеря вывода plan, ошибка сборки, сбой или отмена дают красный итог. |

PR с одними документами выполняет проверки workflow и маршрутов. В `main` находятся корневые composer.json/lock, манифест core и команды E1.1. Исчезновение этих файлов при продуктовом изменении ломает проверку. Push в main, merge_group и ручной all проверяют всю матрицу. Новый push в тот же PR отменяет его устаревший прогон. Файлы Composer кешируются по lockfile, установленные vendor и БД остаются локальными для job. [Workflow](../../.github/workflows/ci.yml) · [Правила выбора и результата](../../.github/scripts/ci.py)

### Контракт E1.1

Точная проверка миграции на центральном соединении, nullable-конфига и прямых зависимостей описана в [карточке E1.1](specs/E1/E1.1.md). При добавлении sponsorship, quotas или dev-testkit соответствующий пункт включает manifest/lock, сборку нового ZIP и потребительский профиль в том же изменении. PHPUnit должен обнаруживать тесты добавленного пакета в реально запускаемом suite. В отчёте приёмки проверить список выполненных тестов и ID примеров. [Матрица установки E7.1](specs/E7/E7.1.md)

| Команда Composer | Обязательное поведение |
|---|---|
| `ci:lint` | Запускает принятые проектом Pint в режиме проверки и PHPStan по поддерживаемой конфигурации. |
| `ci:test` | Запускает тесты без внешней БД. Отсутствие ожидаемых тестов или assertion — ошибка. |
| `ci:postgres` | Работает на выданном одноразовом PG с переменными DB_CONNECTION/HOST/PORT/DATABASE/USERNAME/PASSWORD. Устанавливает btree_gist, проверяет соединение, запускает миграции и настоящие тесты. Профиль не переходит на SQLite при проблеме соединения. |
| `ci:build-dist` | Из проверяемого checkout строит packages.json и ZIP в `TARIFFLER_DIST`, локально по умолчанию build/dist. Все URL артефактов разрешаются после переноса каталога в другое окружение. |
| `ci:consumer` | Использует скачанный `TARIFFLER_DIST`. При локальном вызове без него строит свежий кандидат из рабочего дерева. Запускается без root vendor в CI. В E1 устанавливает только core, с появлением каждого из следующих пакетов добавляет соответствующий consumer. В E7 обязательны все шесть профилей из E7.1, в том числе dev-testkit и внешний измеритель. Ошибка загрузки feed, пропущенный требуемый профиль и нулевые проверки завершаются с ошибкой. |

На открытых PR используются github-hosted Ubuntu, read-only GITHUB_TOKEN, закреплённые SHA внешних actions и checkout без сохранения учётных данных. Проверки запускаются из PR и не получают доступа к закрытому Edufy, учётным записям LLM или реальным платежам. Для воспроизводимой установки Packman к E1.1 нужен доступный без секрета публичный feed либо распространяемый владельцем публичный снимок той же версии. Сквозные тесты с частными системами выполняются в checkout владельца; в Tariffler входят договорные фикстуры и открытые профили. [Права GitHub Actions](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#permissions) · [Сервис PostgreSQL](https://docs.github.com/en/actions/tutorials/use-containerized-services/create-postgresql-service-containers)

### Включение и наблюдение

1. Ветка `main` содержит workflow. Для его исполнения в настройках Actions должны быть разрешены указанные actions. После первого успешного автоматического прогона владелец включает для main ruleset «Require status checks» с проверкой **Tariffler CI gate** от GitHub Actions. При использовании очереди слияния workflow также запускается на merge_group. Проверяется PR из форка без секретов и защищённая ветка. [Условия обязательных проверок](https://docs.github.com/en/pull-requests/how-tos/merge-and-close-pull-requests/troubleshooting-required-status-checks)
2. Для выборочной диагностики Hydrogen выполняет, например, `gh workflow run ci.yml --ref ИМЯ_ВЕТКИ -f suite=postgres`. Допустимые значения — all, quality, unit, postgres и consumer. У consumer автоматически запускается archive. Ручной результат называется **Tariffler manual result**, поэтому не подменяет автоматическую проверку PR. Найти ID по workflow, событию, SHA и времени запуска, затем выполнить `gh run watch RUN_ID --exit-status`. При сбое читать `gh run view RUN_ID --log-failed`.
3. При красном тесте Sol получает job, SHA и журнал. Транспортный сбой можно перезапустить по тому же run ID. Загрузка релизов, публикация тегов, доступ к production и запуск модельных ролей в этот workflow не входят. Новые архивы выпускаются по решениям E7.
4. Если jobs завершились до первого шага, открой аннотацию job во вкладке Actions или прочитай `gh api repos/axiomasoft/tariffler/check-runs/CHECK_ID/annotations --jq '.[].message'`. При сообщении GitHub об оплате или лимите расходов передай владельцу организации ссылку на run. Sol и ревьюер могут продолжать локально. Приёмка опубликованного кандидата ждёт успешного автоматического CI на его SHA. После восстановления доступа повтори упавшие jobs актуального запуска. [Первый запуск с таким ограничением](https://github.com/axiomasoft/tariffler/actions/runs/46169951560)
