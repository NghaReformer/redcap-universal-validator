#!/usr/bin/env python3
"""Build the generated parts of the redcap-validation-architect agent skill.

    python3 tools/build_skill.py           write skills/redcap-validation-architect/
    python3 tools/build_skill.py --check   exit 1 when the committed copy is stale

The skill's hand-written files (SKILL.md and references/*.md without a
"Generated" banner) are never touched. Generated here, from the module itself:

  references/tags/*.md       one file per action tag (larger tags split in
                             two), cut from docs/action_tag_validation_examples.md:
                             the tag's section, its cookbook recipes and its
                             parameter table
  references/guide/*.md      the guide's shared sections (rules for every tag,
                             conditions, combining, events and instances,
                             messages in several languages, refusals, the
                             Configure dialog, shared parameters, cheat sheet)
  references/module/*.md     install and settings, testing, the Validation
                             scan and the audit (from docs/ and README.md)
  references/INDEX.md        what each generated file holds, with its headings
  scripts/engine/            the PHP classes and data the scripts load, copied
                             from php/ and data/references, with LICENSE and VERSION
  VERSION                    the module version the skill was built from

Standard library only.
"""
import filecmp
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SKILL = ROOT / "skills" / "redcap-validation-architect"
GUIDE = ROOT / "docs" / "action_tag_validation_examples.md"
GUIDE_URL = "https://github.com/NghaReformer/redcap-universal-validator/blob/main/docs/action_tag_validation_examples.md"
REPO_URL = "https://github.com/NghaReformer/redcap-universal-validator/blob/main/"

TAGS = ["UVALIDATE", "UVASSERT", "UVREQUIRED", "UVUNIQUE", "UVCHOICES", "UVWINDOW", "UVEXISTS",
        "UVRANGE", "UVDELTA", "UVWRITEONCE", "UVJUSTIFY", "UVCOUNTER", "UVCONFIRM"]

# A tag's section is split at the first "### " heading that starts with one of
# these, into <tag>.md and <tag>-<suffix>.md.
SPLITS = {
    "UVALIDATE": ("### Several formats on one field", "alternates"),
    "UVEXISTS": ("### Level 6", "return-where"),
    "UVRANGE": ("### Level 5", "growth"),
}

SHARED = [  # (file, title, [top-level guide headings, in order])
    ("every-tag.md", "Rules that apply to every tag", ["The tags at a glance", "Rules that apply to every tag"]),
    ("conditions.md", "The when condition language", ["The `when` condition language"]),
    ("combining.md", "Combining and branching tags", ["Combining tags on one field", "Branching — several tags of the same kind"]),
    ("events-and-instances.md", "Validation across events and repeating instruments",
     ["Validation across events and repeating instruments"]),
    ("messages-i18n.md", "Messages in several languages", ["Messages in several languages"]),
    ("refusals.md", "Tags the module refuses", ["Tags the module refuses"]),
    ("configure-dialog.md", "The Configure dialog", ["The Configure dialog, setting by setting"]),
    ("cheat-sheet.md", "Copy-paste cheat sheet", ["Copy-paste cheat sheet"]),
]

MODULE_DOCS = [  # (file, title, source, README heading range or None for the whole file)
    ("install-and-settings.md", "Install and configure", "docs/INSTALL.md", None),
    ("testing.md", "Testing on a REDCap instance", "docs/TESTING.md", None),
    ("event-instance-references.md", "Event and instance references", "docs/EVENT-INSTANCE-REFERENCES.md", None),
    ("scan-and-audit.md", "The Validation scan and the post-save audit", "README.md",
     ("## The Validation scan", "## Check-character methods")),
    ("how-it-works.md", "How the module works (browser, audit, value index)", "README.md",
     ("## How it works", "## Verification")),
]


def module_version():
    text = (ROOT / "CHANGELOG.md").read_text(encoding="utf-8")
    for line in text.splitlines():
        m = re.match(r"## (\d+\.\d+\.\d+\S*)", line)
        if m:
            return m.group(1)
    raise SystemExit("CHANGELOG.md has no version heading")


def sections(lines, level):
    """Split lines into [(heading, [lines])] at headings of exactly this level."""
    mark = "#" * level + " "
    out, cur, in_fence = [], None, False
    for line in lines:
        if line.lstrip().startswith("```"):
            in_fence = not in_fence
        if not in_fence and line.startswith(mark):
            cur = (line[len(mark):].strip(), [line])
            out.append(cur)
        elif cur is not None:
            cur[1].append(line)
    return out


def relink(text, source_url):
    """Point in-page anchors at the full document on GitHub, so links keep working."""
    return re.sub(r"\]\(#", "](" + source_url + "#", text)


def banner(title, source, version):
    return (f"# {title}\n\n"
            f"> Generated by `tools/build_skill.py` from `{source}` of the Universal REDCap Validation "
            f"Toolkit {version}. Do not edit: change the source and rebuild. Every tag example here is "
            f"parsed by the module's own test suite.\n\n")


def headings_of(text):
    return [l.strip() for l in text.splitlines() if re.match(r"#{2,3} ", l)]


# Reference files longer than this get a list of their sections at the top,
# so an agent that previews only the first lines still sees what the file
# holds (the skill-authoring guidance asks for this past 100 lines).
CONTENTS_AFTER_LINES = 100


def with_contents(text):
    """Insert a "Contents" list of the ## and ### headings after the banner."""
    lines = text.splitlines()
    if len(lines) <= CONTENTS_AFTER_LINES:
        return text
    heads, fence = [], False
    for l in lines:
        if l.lstrip().startswith("```"):
            fence = not fence
        elif not fence and re.match(r"#{2,3} ", l):
            depth = len(l) - len(l.lstrip("#"))
            heads.append(("  " if depth == 3 else "") + "- " + l.lstrip("#").strip())
    if len(heads) < 2:
        # one long section: list its bold lead-ins ("**Step 1 — open it.**")
        # or, in a cheat sheet, the "# ── @TAG — what ──" comment lines
        heads, fence = [], False
        for l in lines:
            if l.lstrip().startswith("```"):
                fence = not fence
                continue
            # a lead-in ends in "." or ":" inside the bold, or is followed by " ("
            m = re.match(r"# ─+ (.+?) ─", l) if fence else re.match(r"\*\*(.+?[.:])\*\*|\*\*(.+?)\*\* \(", l)
            if m:
                heads.append("- " + (m.group(1) or m.group(2)).rstrip(" .:"))
    if len(heads) < 2:
        return text
    # after the title and the generated-by note: the first "## " line
    at = next((i for i, l in enumerate(lines) if re.match(r"#{2,3} ", l)), None)
    if at is None:
        return text
    block = ["## Contents", ""] + heads + [""]
    return "\n".join(lines[:at] + block + lines[at:]) + ("\n" if text.endswith("\n") else "")


def build(dest: Path):
    version = module_version()
    guide_lines = GUIDE.read_text(encoding="utf-8").splitlines()
    top = sections(guide_lines, 2)
    by_title = {}
    for title, body in top:
        by_title.setdefault(title, []).append(body)

    def tag_sections(tag):
        return [body for title, body in top if title.startswith(f"`@{tag}`")]

    cookbook = next(body for title, body in top if title == "Examples cookbook")
    recipes = {t: b for t, b in sections(cookbook, 3)}
    params = next(body for title, body in top if title == "Parameter reference tables")
    param_secs = sections(params, 3)
    param_by = {t: b for t, b in param_secs}

    gen = {}  # relative path -> text
    index_rows = []

    for tag in TAGS:
        body = []
        for s in tag_sections(tag):
            body.extend(s)
        if not body:
            raise SystemExit(f"the guide has no section for @{tag}")
        parts = [(tag.lower(), body)]
        if tag in SPLITS:
            prefix, suffix = SPLITS[tag]
            cut = next((i for i, l in enumerate(body) if l.startswith(prefix)), None)
            if cut is None:
                raise SystemExit(f"@{tag}: no heading starting {prefix!r} to split at")
            # the tag's own "Semantics worth knowing" and key table stay with the first file
            rest = body[cut:]
            tail_start = next((i for i, l in enumerate(rest) if l.startswith("### Semantics worth knowing")), len(rest))
            first = body[:cut] + rest[tail_start:]
            second = [f"## `@{tag}` — continued"] + [""] + rest[:tail_start]
            parts = [(tag.lower(), first), (f"{tag.lower()}-{suffix}", second)]
        for i, (name, lines) in enumerate(parts):
            text = "\n".join(lines).rstrip() + "\n"
            if i == 0:
                rec = recipes.get(f"`@{tag}` recipes")
                if rec:
                    text += "\n## Recipes\n\n" + "\n".join(rec[1:]).strip() + "\n"
                par = param_by.get(f"`@{tag}`")
                if par:
                    text += "\n## Parameter table\n\n" + "\n".join(par[1:]).strip() + "\n"
                if len(parts) > 1:
                    text += f"\n> More of `@{tag}`: see `{parts[1][0]}.md`.\n"
            title = f"@{tag}" + ("" if i == 0 else " (continued)")
            full = banner(title, "docs/action_tag_validation_examples.md", version) + relink(text, GUIDE_URL)
            gen[f"references/tags/{name}.md"] = full
            index_rows.append((f"references/tags/{name}.md", full))

    combo = recipes.get("Combination recipes")
    for fname, title, heads in SHARED:
        chunks = []
        for h in heads:
            bodies = by_title.get(h)
            if not bodies:
                raise SystemExit(f"the guide has no section {h!r}")
            for b in bodies:
                chunks.append("\n".join(b).rstrip())
        if fname == "combining.md" and combo:
            chunks.append("## Combination recipes\n\n" + "\n".join(combo[1:]).strip())
        text = "\n\n".join(chunks) + "\n"
        full = banner(title, "docs/action_tag_validation_examples.md", version) + relink(text, GUIDE_URL)
        gen[f"references/guide/{fname}"] = full
        index_rows.append((f"references/guide/{fname}", full))

    # shared parameter tables (everything under Parameter reference tables that is not a tag's own)
    shared_params = [b for t, b in param_secs if not t.startswith("`@")]
    text = "\n\n".join("\n".join(b).rstrip() for b in shared_params) + "\n"
    full = banner("Shared parameters, limits and algorithms", "docs/action_tag_validation_examples.md", version) + relink(text, GUIDE_URL)
    gen["references/guide/parameters.md"] = full
    index_rows.append(("references/guide/parameters.md", full))

    for fname, title, src, rng in MODULE_DOCS:
        lines = (ROOT / src).read_text(encoding="utf-8").splitlines()
        if rng:
            a = next(i for i, l in enumerate(lines) if l.startswith(rng[0]))
            b = next(i for i, l in enumerate(lines) if i > a and l.startswith(rng[1]))
            lines = lines[a:b]
        else:
            lines = [l for i, l in enumerate(lines) if not (i == 0 and l.startswith("# "))]
        text = "\n".join(lines).strip() + "\n"
        full = banner(title, src, version) + relink(text, REPO_URL + src)
        gen[f"references/module/{fname}"] = full
        index_rows.append((f"references/module/{fname}", full))

    # field types each tag accepts, straight from php/modes.json
    import json as _json
    modes = _json.loads((ROOT / "php" / "modes.json").read_text(encoding="utf-8"))["modes"]
    rows = ["| Tag | Field types it accepts | Text validation it needs | Refusal text on other types |",
            "| --- | --- | --- | --- |"]
    for m in modes:
        e = m["eligibility"]
        need = ""
        if "textValidations" in e:
            need = "none, or a number validation (integer, number, number with decimals or comma decimal): `" + e["textValidations"].replace("|", "\\|") + "`"
        if m["tag"] == "@UVWINDOW":
            need = "date, datetime or datetime with seconds"
        rows.append(f"| `{m['tag']}` | {', '.join(e['fieldTypes'])} | {need} | {e['annotationWhy'].replace('|', '/')} |")
    text = ("Read from `php/modes.json`, the module's single source for which field types each tag accepts. "
            "`uv_lint_dictionary.php` applies the same table.\n\n" + "\n".join(rows) + "\n")
    full = banner("Field types each tag accepts", "php/modes.json", version) + text
    gen["references/guide/field-types.md"] = full
    index_rows.append(("references/guide/field-types.md", full))

    idx = [f"# Index of generated references\n",
           f"> Generated by `tools/build_skill.py` for module {version}. Each entry lists the file's size and "
           f"its section headings, so you can open only what you need (grep for a heading).\n"]
    for path, text in index_rows:
        kb = len(text.encode("utf-8")) / 1024
        hs = [h.lstrip("#").strip() for h in headings_of(text)]
        idx.append(f"- **`{path}`** ({kb:.0f} KB): " + "; ".join(hs[:40]) + ("; ..." if len(hs) > 40 else ""))
    gen["references/INDEX.md"] = "\n".join(idx)
    gen["VERSION"] = version + "\n"

    for rel, text in gen.items():
        if rel.endswith(".md") and rel != "references/INDEX.md":
            text = with_contents(text)
        p = dest / rel
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(text, encoding="utf-8", newline="\n")

    # the engine: the PHP the scripts load, found by tracing a run of the docs
    # examples test, plus every data file under php/ and the growth references
    eng = dest / "scripts" / "engine"
    if eng.exists():
        shutil.rmtree(eng)
    (eng / "php").mkdir(parents=True)
    trace = subprocess.run(
        ["php", "-d", "auto_prepend_file=" + str(ROOT / "tools" / "skill_trace_prepend.php"),
         str(ROOT / "tests" / "docs_examples_php.php")],
        cwd=ROOT, capture_output=True, text=True)
    files = sorted(set(str(Path(l[4:])) for l in trace.stderr.splitlines() if l.startswith("INC ")))
    # compare as paths, not strings: PHP reports "\" separators on Windows.
    # Only php/ itself; php/Scan/ is the database scan, which the skill does not run.
    php_files = [f for f in files if Path(f).parent == ROOT / "php"]
    if len(php_files) < 8:
        raise SystemExit("tracing the engine found too few PHP files:\n" + trace.stdout[-2000:] + trace.stderr[-2000:])
    for extra in ("ModeRegistry.php", "TemporalValue.php", "TemporalLogic.php"):
        p = str(ROOT / "php" / extra)
        if p not in php_files:
            php_files.append(p)
    for f in sorted(php_files):
        shutil.copy2(f, eng / "php" / Path(f).name)
    for f in sorted((ROOT / "php").glob("*.json")):
        shutil.copy2(f, eng / "php" / f.name)
    shutil.copytree(ROOT / "php" / "messages", eng / "php" / "messages")
    refs = eng / "data" / "references"
    refs.mkdir(parents=True)
    shutil.copy2(ROOT / "data" / "references" / "index.json", refs / "index.json")
    shutil.copytree(ROOT / "data" / "references" / "who", refs / "who")
    shutil.copytree(ROOT / "data" / "references" / "examples", refs / "examples")
    shutil.copy2(ROOT / "LICENSE", eng / "LICENSE")
    (eng / "VERSION").write_text(version + "\n", encoding="utf-8", newline="\n")
    (eng / "README.md").write_text(
        "# Bundled engine\n\nA copy of the Universal REDCap Validation Toolkit's own parser and verdict classes "
        f"(module {version}, MIT licence, see LICENSE), written by `tools/build_skill.py`. The skill's scripts load it "
        "so their answers are the module's answers. Do not edit; rebuild from the module.\n",
        encoding="utf-8", newline="\n")
    return gen, version


def generated_paths(root: Path):
    out = set()
    for p in root.rglob("*"):
        if p.is_file():
            rel = p.relative_to(root).as_posix()
            if rel.startswith(("references/tags/", "references/guide/", "references/module/", "scripts/engine/")) \
                    or rel in ("references/INDEX.md", "VERSION"):
                out.add(rel)
    return out


def main():
    check = "--check" in sys.argv[1:]
    if not check:
        for sub in ("references/tags", "references/guide", "references/module"):
            if (SKILL / sub).exists():
                shutil.rmtree(SKILL / sub)
        _, version = build(SKILL)
        print(f"built skills/redcap-validation-architect for module {version}")
        return 0
    with tempfile.TemporaryDirectory() as tmp:
        tmp = Path(tmp)
        build(tmp)
        want, have = generated_paths(tmp), generated_paths(SKILL)
        stale = sorted(want ^ have)
        stale += sorted(r for r in want & have if not filecmp.cmp(tmp / r, SKILL / r, shallow=False))
        if stale:
            print("skills/redcap-validation-architect is stale; run python3 tools/build_skill.py and commit:")
            for r in stale[:40]:
                print("  " + r)
            return 1
    print("skills/redcap-validation-architect is up to date")
    return 0


if __name__ == "__main__":
    sys.exit(main())
