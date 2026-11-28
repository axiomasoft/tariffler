"""Cross-check the numerical examples passed to different owners of the same scenario."""
from decimal import Decimal, ROUND_HALF_EVEN
import json
from pathlib import Path
import unittest

EXAMPLES = Path(__file__).resolve().parents[2] / "plans/tariffler/examples"


def case(task, name):
    items = json.loads((EXAMPLES / f"{task}.json").read_text())["cases"]
    return next(item for item in items if item["id"] == f"{task}/{name}")


class PlanExamples(unittest.TestCase):
    def test_allocation_and_historical_rating(self):
        reserve = case("E3.2", "reserve-split")
        financial = case("E5.4", "original")
        original = financial["expect"]
        self.assertEqual(reserve["expect"]["B"]["billable"], original["billable"])
        price = Decimal(financial["given"]["kopecks_per_1000"]) / 1000
        for name in ("replace-450", "replace-150", "resolve-excess"):
            amendment = case("E3.3", name)
            parts = list(map(int, amendment["expect"]["split"]))
            self.assertEqual(sum(parts), int(amendment["given"]["replacement"]))
        final_quantity = case("E3.3", "replace-450")["expect"]["export_quantity"]
        after = case("E5.4", "after-move")["expect"]
        self.assertEqual(final_quantity, after["export_quantity"])
        amounts = case("E5.3", "rounding")
        for qty, result in zip(amounts["given"]["quantities"], amounts["expect"]["rounded_kopecks"], strict=True):
            self.assertEqual((Decimal(qty) * price).quantize(Decimal(1), rounding=ROUND_HALF_EVEN), Decimal(result))
        self.assertEqual(Decimal(original["billable"]) * price, Decimal(original["M1_kopecks"]))
        self.assertEqual(Decimal(final_quantity) * price - Decimal(original["M1_kopecks"]), Decimal(after["M1_note_kopecks"]))

    def test_gauge_integral_and_independent_order_components(self):
        gauge = case("E4.2", "three-levels")
        data, expected = gauge["given"], gauge["expect"]
        duration = sum(data["durations_seconds"])
        integral = sum(level * seconds for level, seconds in zip(data["levels_gib"], data["durations_seconds"], strict=True))
        self.assertEqual(integral, expected["integral_gib_seconds"])
        self.assertEqual(integral * 2**30, int(expected["average_bytes"]) * duration)
        self.assertEqual(max(data["levels_gib"]) * 2**30, int(expected["peak_bytes"]))
        self.assertEqual(data["levels_gib"][-1] * 2**30, int(expected["latest_bytes"]))
        acts = case("E4.3", "two-acts")
        money = case("E5.2", "positive-money")
        self.assertEqual(acts["given"]["lesson_minutes"] * 60, int(money["given"]["seconds"]))
        lesson = int(money["given"]["seconds"]) * int(money["given"]["kopecks_per_second"])
        self.assertEqual(lesson + int(money["given"]["fixed_report_kopecks"]), int(money["expect"]["total_kopecks"]))
