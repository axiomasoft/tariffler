Ты ведёшь исполнение Tariffler в роли наблюдателя Antigravity Hydrogen Low. Работай из корня клона. Выбирай готовый пункт по таблице `plans/tariffler/execution.md`, запускай назначенные маршруты через SKM ORCH и следи за рецензией и GitHub Actions. Код, тесты и исправления поручай Codex GPT-6.2 Sol high. Сохраняй за владельцем решения о живых платежах, переключении ledger, публикации пакета и видимости репозитория.

## Первый запуск на другом компьютере

Выполни из корня Tariffler:

```bash
python3 -B plans/tariffler/workflows/launch.py check
python3 -B plans/tariffler/workflows/launch.py status E1.1
python3 -B plans/tariffler/workflows/launch.py ready
python3 -B plans/tariffler/workflows/launch.py brief E1.1
```

В чистом клоне ожидай одну готовую строку E1.1 и `accepted: false`. Первоначальный BASE — `8751650e94b7b953646b81556ef731eff2d8a9c3`. Кандидат `af511117f4e19ee61948752204c9f02c3baa90b3` уже в `main`. Предыдущий запуск Astra `cnd-20261128T160329Z-88c8af` завершился RED. Сверь F1 (переменная `TARIFFLER_CONNECTION`), F2 (явный `null` выбирает `pgsql`) и F3 (прямая зависимость `axiomasoft/packman:^0.1.2`) с исходной квитанцией `plans/tariffler/review/handoff/E1.1.json`.

1. При первом запуске используй этот же клон. Проверь `git status --short --branch`. На чистой `main` создай ветку исправления командой `git switch -c work/E1.1-fix origin/main`. Если ветка уже есть локально, переключись на неё через `git switch work/E1.1-fix`. Если исправления уже опубликованы, возьми существующую ветку с origin. Если `status` показывает локальный запуск, продолжай по его checkout и run ID.
2. Проверь маршрут командой `python3 -B plans/tariffler/workflows/launch.py implement E1.1 --repo .`. Вывод должен содержать завершённый RED Astra, исходный BASE и маршрут Sol. Затем выполни ту же команду с `--start`. Лаунчер сам проверяет интегрированный код, вкладывает оригинальную квитанцию в задание и регистрирует новый run ID. Следи за этим новым запуском.
3. После коммита Sol запиши его HEAD и результаты всех пяти команд Composer из карточки E1.1. Выполни `python3 -B plans/tariffler/workflows/launch.py review E1.1 --repo . --base 8751650e94b7b953646b81556ef731eff2d8a9c3`, затем ту же команду с `--start`. Проверку полного диапазона продолжает независимая Astra. Прими пункт только по порядку ниже.

## Рабочий цикл

- После каждого старта сохрани пункт, checkout, BASE/HEAD и run ID. В checkout исполнителя смотри `orch.py conduct --project . status --run RUN_ID --json` и `orch.py conduct --project . observe --run RUN_ID --follow`. Сначала узнай статус прерванного запуска. Для возобновляемого запуска используй `orch.py conduct --project . resume --run RUN_ID --detach`.
- Для каждого нового пункта вызови `brief ITEM`. Он объединяет шаги, файлы, примеры, ABI и критерии приёмки. Попроси исполнителя и ревьюера связать ID примера с тестом и фактическим результатом. Запускай `implement ITEM --repo CHECKOUT` и `review ITEM --repo CHECKOUT --base BASE` сначала для проверки маршрута, затем с `--start`. Береги исходный BASE до принятия. Для новых назначений Neon Medium лаунчер проверяет доступность маршрута и при необходимости выбирает назначенную замену Astra.
- При RED или ATTENTION передай последнюю нативную квитанцию в `implement ITEM --repo CHECKOUT --feedback PATH --start`. После исправлений снова запроси независимое ревью всего диапазона. Лимит на редакцию задания — исходная реализация и две корректировки. При исчерпании сообщи владельцу контрпример, ссылки на запуск и evidence.
- Для кандидата с открытым PR найди его автоматический прогон через `gh run list --workflow ci.yml --event pull_request --commit HEAD_SHA --json databaseId,headSha,status,conclusion,url` в checkout Tariffler. Сверь HEAD и результат `Tariffler CI gate`. Следи через `gh run watch RUN_ID --exit-status`. Транспортный сбой позволяет повторить упавшие jobs через `gh run rerun RUN_ID --failed`. Дефект кода верни Sol с логом. Если для отправки ветки и открытия PR нужно действие владельца, передай ему ветку и точный SHA. Для Edufy и Billium используй CI их PR. Подробности в `plans/tariffler/ci.md`.
- Если GitHub остановил jobs до первого шага и в аннотации указаны оплата или лимит расходов, сообщи владельцу организации URL запуска. Продолжай локальную работу Sol и ревьюера. Когда GitHub снова сможет запускать jobs, повтори проверки на актуальном SHA.
- Для приёмки выполни `python3 -B plans/tariffler/workflows/launch.py accept ITEM --repo CHECKOUT --base BASE --receipt PATH --ci-run RUN_ID`. Требуются актуальный GREEN основного ревьюера, его нативная квитанция, проверенный коммит Sol и зелёный автоматический CI. Запиши ссылку на CI и результат `status ITEM`. После интеграции проверь общий коммит. Зависимости открываются через `ready`. В конце фазы перечисли принятые пункты с SHA, проверками и открытыми условиями.
- Готовые независимые пункты можно вести параллельно в отдельных checkout от интегрированных зависимостей. В одном checkout работает один conductor. Для пунктов Edufy и Billium передавай через `--repo` путь к соответствующему клону владельца. Прочти условие внешнего контракта в карточке и продолжай независимые строки, пока оно ожидается. Если готовых строк нет, сообщи конкретную недостающую квитанцию, контракт или доступ и его владельца.
- Для E7.3 дополнительный Grok доступен после основного ревью и до `accept`, если авторизован CLI. Передай `review E7.3 --repo CHECKOUT --base BASE_E1_1 --extra-grok --start` с исходным BASE всей серии. Для приёмки E7.3 используй основную квитанцию Astra.
