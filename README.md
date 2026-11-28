# Tariffler

Tariffler управляет правами на функции тарифа, покрытием расхода и квотами. В финансовом профиле Billium получает разрешённое к оплате количество и рассчитывает стоимость по исходному договору.

- [План реализации E1–E7 и приёмка S1–S12](plans/tariffler/README.md)
- [Рабочие спецификации всех 30 пунктов](plans/tariffler/specs/README.md) и [примеры для реализации и ревью](plans/tariffler/examples/README.md)
- [Таблица исполнителей и ревьюеров, маршруты SKM ORCH](plans/tariffler/execution.md)
- [GitHub Actions и параллельные проверки](plans/tariffler/ci.md)
- [Стартовый промпт для наблюдателя Hydrogen Low](plans/tariffler/workflows/hydrogen-start.md)

Из корня репозитория таблица проверяется командой `python3 -B plans/tariffler/workflows/launch.py check`. Для интерактивного старта наблюдателя с установленными локальными CLI:

```bash
agy --model gemini-4-hydrogen-low --prompt-interactive "$(cat plans/tariffler/workflows/hydrogen-start.md)"
```
