# Tariffler

Tariffler управляет правами на функции тарифа, покрытием расхода и квотами. В финансовом профиле Billium получает разрешённое к оплате количество и рассчитывает стоимость по исходному договору.

- [План реализации E1–E7 и приёмка S1–S12](plans/tariffler/README.md)
- [Рабочие спецификации всех 30 пунктов](plans/tariffler/specs/README.md) и [примеры для реализации и ревью](plans/tariffler/examples/README.md)
- [Таблица исполнителей и ревьюеров, маршруты SKM ORCH](plans/tariffler/execution.md)
- [GitHub Actions и параллельные проверки](plans/tariffler/ci.md)
- [Стартовый промпт для наблюдателя Hydrogen Low](plans/tariffler/workflows/hydrogen-start.md)

### Запуск на другом компьютере

На машине с настроенными Git, GitHub CLI, Python 3.9+, SKM ORCH (`orch.py`), Codex и Antigravity выполни команды ниже. Нужен доступ к `axiomasoft/tariffler`. Исполнителю E1.1 также нужны PHP 8.4 или 8.5, Composer и тестовый PostgreSQL. При пустом наборе `DB_*` скрипт запускает одноразовую PostgreSQL 16 в Docker. Для последующих интеграций потребуются checkout владельцев [Edufy](https://github.com/axiomasoft/edufy) и [Billium](https://github.com/axiomasoft/billium).

```bash
git clone https://github.com/axiomasoft/tariffler.git
cd tariffler
python3 -B plans/tariffler/workflows/launch.py check
agy --model gemini-4-hydrogen-low --prompt-interactive "$(cat plans/tariffler/workflows/hydrogen-start.md)"
```

В свежем клоне наблюдатель начинает с исправления E1.1. Кандидат `af511117` уже в `main`, открыты три замечания Astra. Лаунчер передаёт их Sol и сохраняет исходный BASE для повторного ревью. [Квитанция Astra](plans/tariffler/review/handoff/E1.1.json) · [Карточка E1.1](plans/tariffler/specs/E1/E1.1.md)
