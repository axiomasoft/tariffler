"""Launch one row of the Tariffler plan through the installed SKM conductor."""
import argparse
from dataclasses import dataclass
import fcntl
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile

PLAN = Path(__file__).resolve().parents[1]
ROOT = PLAN.parents[1]
EXECUTOR = "gpt-6.2-sol"
REVIEWERS = {"Astra": ("codex", "gpt-6.2-astra", "medium"),
             "Neon": ("antigravity", "gemini-4-neon-medium", "medium"),
             "Grok": ("grok", "grok-4.7", "high")}


@dataclass(frozen=True)
class Task:
    id: str
    repo: str
    deps: tuple
    reviewer: str
    scope: tuple
    goal: str
    check: str


def tasks():
    result = {}
    for line in (PLAN / "execution.md").read_text().splitlines():
        if not line.startswith("| E") or not re.match(r"\| E\d+\.\d+ ", line):
            continue
        item, repo, deps, author, reviewer, scope, goal, check, materials = [s.strip() for s in line.strip("|").split("|")]
        phase = item.partition(".")[0]
        if f"(specs/{phase}/{item}.md)" not in materials or f"(examples/{item}.json)" not in materials:
            raise ValueError(f"Missing specification or examples in routing for {item}")
        parents = () if deps == "—" else tuple(deps.split())
        if (item in result or any(d not in result for d in parents) or author != "Sol"
                or reviewer not in {"Astra", "Neon"} or repo not in {"Tariffler", "Edufy", "Billium"}
                or not scope or not goal or not check):
            raise ValueError(f"Invalid routing or out-of-order dependency in {item}")
        result[item] = Task(item, repo, parents, reviewer, tuple(scope.split()), goal, check)
    for n, count in enumerate((3, 3, 5, 4, 4, 8, 3), start=1):
        ids = [i for i in result if i.startswith(f"E{n}.")]
        if ids != [f"E{n}.{j}" for j in range(1, count + 1)]:
            raise ValueError(f"Incomplete phase E{n}")
    return result


def cmd(args, cwd):
    return subprocess.check_output(args, cwd=cwd, text=True).strip()


def git(repo, *args):
    return cmd(["git", *args], repo)


def state_root():
    common = git(ROOT, "rev-parse", "--path-format=absolute", "--git-common-dir")
    return Path(common) / "tariffler-execution"


def receipt_path(item):
    return state_root() / "accepted" / (item + ".json")


def read(path):
    return json.loads(path.read_text())


def published_review(task):
    """An unfinished item may ship its last native review with the plan."""
    path = PLAN / "review" / "handoff" / f"{task.id}.json"
    if not path.is_file():
        return None
    proof = read(path)
    allowed = ("Neon", "Astra") if task.reviewer == "Neon" else (task.reviewer,)
    route = tuple(proof["reviewer"].get(key) for key in ("provider", "model", "effort"))
    reviewer = next((name for name in allowed if REVIEWERS[name][:2] == route[:2] and route[2] in ("low", "medium", "high")), None)
    head, base = proof["candidate"]["head"], proof["base"]
    if (proof["subject"] != f"TARIFFLER.{task.id}" or reviewer is None or not proof["run"]
            or proof["verdict"] not in ("RED", "ATTENTION") or not any(proof["open"].values())
            or not all(re.fullmatch(r"[a-f0-9]{40}", sha) for sha in (head, base)) or head == base):
        raise ValueError(f"Invalid published correction receipt for {task.id}")
    return {"base": base, "head": head, "run": proof["run"], "reviewer": reviewer,
            "verdict": proof["verdict"], "open": proof["open"], "receipt": str(path.relative_to(ROOT)),
            "branch": "main"}


def check_transferred_candidate(repo, checkpoint, handoff, head):
    cmd(["orch.py", "validate", "review-receipt", str(checkpoint)], repo)
    reviewed = handoff["head"]
    git(repo, "merge-base", "--is-ancestor", handoff["base"], reviewed)
    git(repo, "merge-base", "--is-ancestor", reviewed, head)
    paths = list(read(checkpoint)["candidate"]["paths"])
    if not paths or git(repo, "--literal-pathspecs", "diff", "--name-only", reviewed, head, "--", *paths):
        raise ValueError("Files from the published review differ from the merged candidate; inspect the current task state")


def save(path, value):
    path.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.NamedTemporaryFile(mode="w", dir=path.parent, delete=False) as f:
        json.dump(value, f, ensure_ascii=False, indent=2)
        f.write("\n")
    Path(f.name).replace(path)


def owners_repo(task, supplied):
    if supplied is None and task.repo != "Tariffler":
        raise ValueError(f"--repo must name the {task.repo} checkout")
    repo = Path(git(supplied or ROOT, "rev-parse", "--show-toplevel"))
    remote = git(repo, "remote", "get-url", "origin")
    name = remote.rstrip("/").removesuffix(".git").split("/")[-1].split(":")[-1]
    if name.lower() != task.repo.lower():
        raise ValueError(f"{repo} origin does not identify {task.repo}")
    return repo


def require_dependencies(task, table, repo):
    for dep in task.deps:
        mark = receipt_path(dep)
        if not mark.is_file():
            raise ValueError(f"{task.id} waits for {dep}")
        if table[dep].repo == task.repo:
            git(repo, "merge-base", "--is-ancestor", read(mark)["candidate"]["head"], "HEAD")


def options(reviewer):
    return {
        "scout_enabled": False,
        "stages": [{"role": "executor", "provider": "codex", "model": EXECUTOR, "effort": "high"},
                   {"role": "triager", "provider": "codex", "model": EXECUTOR, "effort": "medium"}],
        "reviewer": "/".join(REVIEWERS[reviewer]),
        "review": {"strategy": "each", "dynamic": False, "final_correction": False},
        "commit": {"mode": "final-only"},
        "limits": {"corrections": 1, "review_rounds": 2},
        "fallback_routes": [],
        "rules": [
            "Исполняй только указанный пункт, проверки в тестовой среде. Публикацию, выпуск и реальные переключения выполняет владелец.",
            "Исполнитель отвечает за исправления. Отдельный review-only запуск проверяет весь диапазон пункта.",
            "Чеклист исполнителя (Sol): учитывай DB::getTablePrefix() во всех raw SQL, FK и триггерах; учитывай Laravel 13 ::direct connection suffix (CentralConnection) и ?string (null -> pgsql); инкрементируй draft_revision при любом изменении черновика, влияющем на публикацию (включая base_version_id и термы).",
            "Чеклист исполнителя (Sol): сохраняй точность больших целых в JSON/canonicalize (JSON_BIGINT_AS_STRING / bcmath для numeric(38,0)); нормализуй UUID в lowercase на входе команд и DTO; привязывай digest в proof к фактическому payload команды и записывай source_ref из источника команды.",
            "Чеклист исполнителя (Sol): не откатывай чужие миграции в tearDown() тестов; явно указывай прямые зависимости в packages/*/composer.json независимо от корневого composer.lock; при исправлении замечания проверяй весь класс аналогичных мест.",
            "Правила ревьюера: ревьюй строго по контракту и scope текущего пункта; не повышай синтетические краевые случаи (вроде php_admin_value или >65k параметров) до Major, если они не требуются карточкой.",
        ],
    }


def revision(repo, reference):
    return git(repo, "rev-parse", "--verify", "--end-of-options", f"{reference}^{{commit}}")


def artifacts(repo, entry):
    direct = repo / ".swissknifeman" / "orch-artifacts" / entry["run"] / entry["input"]
    if direct.exists():
        return direct
    run_dir = Path(entry["log"]).parent.parent / entry["run"]
    state_file = run_dir / "state.json"
    if state_file.is_file():
        piece = read(state_file).get("items", {}).get(entry["input"], {})
        orch_run = piece.get("orch_run")
        if orch_run:
            return repo / ".swissknifeman" / "orch-artifacts" / orch_run / entry["input"]
        brief_dir = piece.get("steps", {}).get("brief", {}).get("result", {}).get("artifacts_dir")
        if brief_dir:
            return repo / brief_dir
    return direct


def require_tested_candidate(repo, task, history):
    writes = [entry for entry in history["launches"] if entry["role"] == "implement"]
    if not writes:
        raise ValueError("No registered Sol implementation")
    last = writes[-1]
    folder = artifacts(Path(last["repo"]), last)
    evidence = read(folder / "evidence" / "V1.json")
    # A detached SKM run keeps its state alongside the detached log directory.
    run_dir = Path(last["log"]).parent.parent / last["run"]
    piece = read(run_dir / "state.json")["items"][last["input"]]
    commit = piece["steps"].get("commit", {})
    if (read(folder / "register.json")["status"] not in ("done", "done_with_deviations") or evidence.get("exit") != 0
            or evidence.get("check_id") != "V1" or evidence.get("procedure", {}).get("cmd") != task.check
            or commit.get("status") != "done" or commit.get("result", {}).get("sha") != revision(repo, "HEAD")):
        raise ValueError("Current HEAD needs Sol's registered commit and passing task checks")


def write_input(path, argv, repo, task, review):
    doc = json.loads(cmd(argv, repo))
    if not review:
        # SKM's adhoc builder sets descriptive include; the plan fence reads write_set.
        doc["scope"]["write_set"] = list(task.scope)
        doc.pop("digest")
        doc["input_id"] = "adhoc"
        payload = json.dumps(doc, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()
        doc["digest"] = hashlib.sha256(payload).hexdigest()
        doc["input_id"] += "@" + doc["digest"][:12]
    save(path, doc)
    cmd(["orch.py", "validate", "execution-input", str(path)], repo)
    return doc["input_id"]


def task_brief(task):
    phase = task.id.partition(".")[0]
    spec_dir = PLAN / "specs" / phase
    card = (spec_dir / f"{task.id}.md").read_text().strip()
    phase_intro, rest = (spec_dir / "README.md").read_text().split("### Пункты", 1)
    phase_exit = rest.split("### Условия завершения и передача", 1)[1].split("[Карта всех фаз]", 1)[0]
    sections = (PLAN / "slices.md").read_text().split("\n## E")
    slices = [s for s in sections[1:] if s.partition("\n")[0].strip() == task.id[1:]]
    if len(slices) != 1 or not card.startswith(f"# {task.id} ·") or task.check not in card.split("```bash\n")[-1].split("\n```")[0].splitlines():
        raise ValueError(f"{task.id}: verify the card, its command and the ABI section")
    fixture = read(PLAN / "examples" / f"{task.id}.json")
    cases = fixture["cases"]
    if (fixture.get("task") != task.id or fixture.get("spec") != f"../specs/{phase}/{task.id}.md"
            or len(cases) < 2 or len({case["id"] for case in cases}) != len(cases)):
        raise ValueError(f"{task.id}: incomplete example set or broken link to specification")
    for case in cases:
        if (not case["id"].startswith(task.id + "/") or not isinstance(case.get("given"), dict) or not case["given"]
                or not isinstance(case.get("when"), list) or not all(isinstance(a, str) and a for a in case["when"])
                or not case["when"] or not isinstance(case.get("expect"), dict) or not case["expect"]):
            raise ValueError(f"{task.id}: incomplete example {case['id']}")
    abi = sections[0].partition("# Зафиксированный ABI ядра")[2].strip()
    if not abi:
        raise ValueError("Missing core ABI")
    examples = json.dumps(fixture, ensure_ascii=False, indent=2)
    return "\n\n".join([card, phase_intro.strip(), "Выход фазы\n" + phase_exit.strip(),
                        "Разрешённые пути в checkout " + task.repo + "\n" + " ".join(task.scope),
                        "Исходники спецификации в checkout Tariffler — plans/tariffler",
                        "Срез реализации\n## E" + slices[0].strip(), "Примеры\n" + examples,
                        "Общий ABI ядра\n" + abi])


def do_launch(args, task, table, repo, directory):
    review = args.command == "review"
    brief = task_brief(task)
    brief_digest = hashlib.sha256(brief.encode()).hexdigest()
    if args.extra_grok and (not review or task.id != "E7.3"):
        raise ValueError("The additional Grok review belongs to E7.3")
    if args.feedback and review:
        raise ValueError("Send review findings to the implementation run")
    if args.start:
        require_dependencies(task, table, repo)
        if git(repo, "status", "--porcelain"):
            raise ValueError("Start from a clean worktree containing the task dependencies")
    head = revision(repo, "HEAD")
    history_path = state_root() / "runs" / (task.id + ".json")
    history = read(history_path) if history_path.exists() else {"base": head, "launches": []}
    transferred = None if history_path.exists() else published_review(task)
    feedback_file = args.feedback
    if transferred:
        if review:
            raise ValueError(f"Continue {task.id} with implement from the merged candidate on {transferred['branch']}")
        checkpoint = ROOT / transferred["receipt"]
        if feedback_file and Path(feedback_file).resolve() != checkpoint:
            raise ValueError(f"Expected the published SKM receipt at {checkpoint}")
        check_transferred_candidate(repo, checkpoint, transferred, head)
        history.update(base=transferred["base"], handoff=transferred)
        feedback_file = checkpoint
        print(f"Continuing {transferred['run']} · {transferred['reviewer']} {transferred['verdict']} · {checkpoint}", flush=True)
    base = revision(repo, args.base) if review else history["base"]
    if args.start:
        if receipt_path(task.id).exists():
            raise ValueError("Item already accepted")
        if review and (not history["launches"] or (not args.extra_grok and history["base"] != base)):
            raise ValueError("Review must cover the original implementation BASE")
        if review:
            require_tested_candidate(repo, task, history)
        if args.extra_grok and not any(r["role"] == "review" and r["lane"] == "primary" and r["head"] == head
                                       for r in history["launches"]):
            raise ValueError("Complete the primary E7.3 review before requesting Grok")
        allow_extra = getattr(args, "allow_extra", False)
        if feedback_file and not transferred:
            last_review = history["launches"][-1] if history["launches"] else {}
            if last_review.get("role") != "review":
                raise ValueError("Feedback must belong to the last review of the current candidate")
            if last_review["head"] != head:
                if not allow_extra:
                    raise ValueError("Feedback must belong to the last review of the current candidate")
                git(repo, "merge-base", "--is-ancestor", last_review["head"], head)
            expected = artifacts(Path(last_review["repo"]), last_review) / "review-receipt.json"
            if Path(feedback_file).resolve() != expected.resolve():
                published = published_review(task)
                if (not published or Path(feedback_file).resolve() != ROOT / published["receipt"]
                        or Path(feedback_file).read_bytes() != expected.read_bytes()):
                    raise ValueError(f"Expected the latest SKM findings at {expected}")
                feedback_file = expected
            cmd(["orch.py", "validate", "review-receipt", str(expected)], repo)
            feedback = read(expected)
            if feedback["run"] != last_review["run"] or feedback["candidate"]["head"] != last_review["head"]:
                raise ValueError("Feedback does not match the current candidate")
        if args.feedback and not allow_extra and sum(r["role"] == "implement" and r.get("brief_digest") == brief_digest
                                                     for r in history["launches"]) >= 3:
            raise ValueError("Correction already reviewed or in progress; report remaining findings to the owner")
        if history["launches"]:
            last = history["launches"][-1]
            state = json.loads(cmd(["orch.py", "conduct", "--project", last["repo"], "status",
                                    "--run", last["run"], "--json"], repo))
            if state.get("status") != "finished":
                if not (args.feedback and last["role"] == "review" and state.get("status") in ("blocked", "stopped")):
                    raise ValueError(f"Inspect/resume previous run {last['run']}: {state.get('status')}")
            if not review and not args.feedback:
                raise ValueError("A candidate exists; review it or pass its findings to Sol")
            if review and last["role"] == "review" and last["head"] == head and (
                    last["lane"] == ("extra" if args.extra_grok else "primary")):
                raise ValueError(f"This candidate already has review run {last['run']}")
    if review:
        git(repo, "merge-base", "--is-ancestor", base, head)
        if base == head:
            raise ValueError("Review needs a non-empty BASE..HEAD")
    extra = args.extra_grok
    lane = "extra" if extra else "primary"
    pinned = state_root() / "routes" / f"{task.id}-{lane}.json"
    initial_reviewer = history.get("handoff", {}).get("reviewer", task.reviewer)
    selected = read(pinned)["reviewer"] if pinned.exists() else ("Grok" if extra else initial_reviewer)
    goal = (f"{task.id} · {task.goal}\nПроверка: {task.check}. "
            f"Прочитай {PLAN / 'slices.md'} (раздел ABI и срез {task.id}), а также {PLAN / 'README.md'}, architecture.md, data-model.md, implementation-map.md и execution.md рядом с ним.")
    if review:
        goal += f"\nКонтекст проверки: V1 ({task.check}) уже пройден на текущем HEAD ({head}) с exit 0."
    goal += "\n\n" + brief
    if feedback_file:
        goal += "\nИсправь подтверждённые замечания из квитанции:\n" + Path(feedback_file).read_text()
    argv = ["orch.py", "input", "adhoc", "--goal", goal]
    if review:
        argv += ["--review", f"{base}..{head}", "--plan", "TARIFFLER", "--item", task.id,
                 "--check", f"V1=git diff --check {base}..{head}"]
    else:
        argv += ["--include", *task.scope, "--check", f"V1={task.check}"]
    source = directory / "input.json"
    input_id = write_input(source, argv, repo, task, review)
    policy = directory / "options.json"
    orch_config = directory / "orch.toml"
    orch_lines = [
        "schema_version = 1",
        "",
        "[orch.conductor]",
        "generate = []",
        "generate_check = []",
        "generated_paths = []",
    ]
    if review:
        orch_lines.append('provider = "codex"')
    orch_config.write_text("\n".join(orch_lines) + "\n")
    run = ["orch.py", "conduct", "--config", str(orch_config), "--project", str(repo), "run",
           "--input", str(source), "--options", str(policy)]
    if not review:
        run += ["--fence", "plan", "--commit"]
    def probe(name):
        save(policy, options(name))
        # SKM's generic dry-run does not load the file source's review provenance.
        # The full profile exposes the reviewer and triager routes for inspection.
        info = json.loads(cmd(run + ["--scenario", "full" if review else "solo", "--dry-run"], repo))
        needed = {"reviewer": REVIEWERS[name][:2], "triager": ("codex", EXECUTOR)} if review else {"executor": ("codex", EXECUTOR)}
        for role, identity in needed.items():
            route = info["routes"].get(role, {})
            if not info["available"].get(role) or (route.get("provider"), route.get("model")) != identity:
                return f"{role}: {info['unavailable'].get(role, 'route mismatch')}"
        return None
    problem = probe(selected)
    if problem and review and selected == "Neon" and not pinned.exists() and not history.get("handoff"):
        print(f"Neon unavailable ({problem}). Assigned alternative: Astra.", file=sys.stderr)
        selected = "Astra"
        problem = probe(selected)
    if problem:
        raise ValueError(problem)
    scenario = "review-only" if review else "solo"
    print(f"{task.id} {repo} · {scenario} · {selected if review else EXECUTOR} · BASE={base} HEAD={head}", flush=True)
    if not args.start:
        return
    launched = json.loads(cmd(run + ["--scenario", scenario, "--detach"], repo))
    if review:
        save(pinned, {"reviewer": selected})
    history["launches"].append({"run": launched["run_id"], "log": launched["log"], "input": input_id, "role": args.command,
                                "brief_digest": brief_digest,
                                "repo": str(repo), "head": head, "lane": lane})
    save(history_path, history)
    print(json.dumps(launched))


def accept(args, task, table, repo):
    require_dependencies(task, table, repo)
    proof_file = Path(args.receipt).resolve()
    cmd(["orch.py", "validate", "review-receipt", str(proof_file)], repo)
    proof = read(proof_file)
    head = revision(repo, "HEAD")
    base = revision(repo, args.base)
    history = read(state_root() / "runs" / (task.id + ".json"))
    matching = [r for r in history["launches"] if r["role"] == "review" and r["lane"] == "primary"]
    if not matching or base != history["base"]:
        raise ValueError("No primary review of the original implementation range")
    last = matching[-1]
    require_tested_candidate(repo, task, history)
    folder = artifacts(repo, last)
    if proof_file != (folder / "review-receipt.json").resolve() or proof["run"] != last["run"]:
        raise ValueError("Expected receipt from the latest primary SKM review of this item")
    evidence = read(folder / "evidence" / "V1.json")
    if (read(folder / "register.json")["status"] not in ("done", "done_with_deviations") or evidence.get("exit") != 0
            or evidence.get("check_id") != "V1" or evidence.get("procedure", {}).get("cmd") != f"git diff --check {base}..{head}"):
        raise ValueError("SKM has not registered a passing candidate check")
    pinned = read(state_root() / "routes" / f"{task.id}-primary.json")
    route = tuple(proof["reviewer"].get(key) for key in ("provider", "model", "effort"))
    if (proof["subject"] != "TARIFFLER." + task.id or proof["base"] != base or proof["candidate"]["head"] != head
            or base == head or proof["verdict"] != "GREEN" or any(proof["open"].values())
            or route != REVIEWERS[pinned["reviewer"]]):
        raise ValueError("Receipt must be GREEN for this item, primary route and current BASE..HEAD")
    git(repo, "merge-base", "--is-ancestor", base, head)
    if git(repo, "status", "--porcelain"):
        raise ValueError("Candidate worktree differs from reviewed commit")
    if args.ci_run:
        fields = "databaseId,conclusion,headSha,event,url,workflowName,jobs"
        run = json.loads(cmd(["gh", "run", "view", args.ci_run, "--json", fields], repo))
        if (run["headSha"] != head or run["conclusion"] != "success"
                or run["event"] not in ("push", "pull_request", "merge_group")
                or (task.repo == "Tariffler" and (run["workflowName"] != "Tariffler CI"
                    or not any(j["name"] == "Tariffler CI gate" and j["conclusion"] == "success" for j in run["jobs"])))):
            raise ValueError("CI receipt does not match the successful automatic workflow for this SHA")
        proof["ci"] = run["url"]
    else:
        proof["ci"] = "local"
    save(receipt_path(task.id), {"candidate": proof["candidate"], "base": base, "reviewer": proof["reviewer"],
                                "run": proof["run"], "receipt": str(proof_file), "ci": proof["ci"]})
    print(f"Accepted {task.id} at {head} ({proof['ci']})")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)
    sub.add_parser("check")
    sub.add_parser("brief").add_argument("item")
    sub.add_parser("ready")
    sub.add_parser("status").add_argument("item", nargs="?")
    for name in ("implement", "review", "accept"):
        p = sub.add_parser(name)
        p.add_argument("item")
        p.add_argument("--repo", type=Path)
        if name in ("review", "accept"):
            p.add_argument("--base", required=True)
        if name != "accept":
            p.add_argument("--start", action="store_true", help="start SKM; default only previews routes")
            p.add_argument("--feedback", type=Path)
            p.add_argument("--extra-grok", action="store_true")
            if name == "implement":
                p.add_argument("--allow-extra", action="store_true",
                               help="allow an owner-authorized extra correction cycle")
        else:
            p.add_argument("--receipt", required=True)
            source = p.add_mutually_exclusive_group(required=True)
            source.add_argument("--ci-run")
            source.add_argument("--local", action="store_true")
    args = parser.parse_args()
    table = tasks()
    if args.command == "check":
        for task in table.values():
            task_brief(task)
            published_review(task)
        print(f"7 phases, {len(table)} routed items with specifications and examples; graph OK")
        return
    if args.command == "brief":
        print(task_brief(table[args.item]))
        return
    if args.command == "ready":
        for t in table.values():
            if (not (state_root() / "runs" / (t.id + ".json")).exists()
                    and not receipt_path(t.id).exists() and all(receipt_path(d).exists() for d in t.deps)):
                restored = published_review(t)
                action = f"Continue {restored['verdict']} from {restored['branch']} (reviewed {restored['head']})" if restored else t.goal
                print(f"{t.id}\t{t.repo}\t{action}")
        return
    if args.command == "status":
        if args.item and args.item not in table:
            raise ValueError("Unknown item: " + args.item)
        for key in ([args.item] if args.item else table):
            history = state_root() / "runs" / (key + ".json")
            if history.exists():
                proof = receipt_path(key)
                print(json.dumps({"item": key, **read(history), "accepted": proof.exists(),
                                  "ci": read(proof)["ci"] if proof.exists() else None}, ensure_ascii=False))
            else:
                restored = published_review(table[key])
                if restored:
                    print(json.dumps({"item": key, "accepted": False, "handoff": restored}, ensure_ascii=False))
        return
    if args.item not in table:
        raise ValueError("Unknown item: " + args.item)
    task = table[args.item]
    repo = owners_repo(task, args.repo)
    if args.command != "accept" and not args.start:
        with tempfile.TemporaryDirectory() as tmp:
            do_launch(args, task, table, repo, Path(tmp))
        return
    root = state_root()
    root.mkdir(parents=True, exist_ok=True)
    with (root / (task.id + ".lock")).open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if args.command == "accept":
            accept(args, task, table, repo)
        else:
            drafts = root / "inputs"
            drafts.mkdir(exist_ok=True)
            do_launch(args, task, table, repo, Path(tempfile.mkdtemp(prefix=task.id + "-", dir=drafts)))


if __name__ == "__main__":
    try:
        main()
    except (ValueError, OSError, subprocess.CalledProcessError, KeyError) as e:
        sys.exit(str(e))
