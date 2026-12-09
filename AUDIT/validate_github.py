"""Local GitHub/Marketplace readiness validator for VentureX.

Checks YAML/JSON syntax, workflow least-privilege permissions, issue-template
schema, action.yml Marketplace metadata, governance files, .gitignore secret
exclusions, relative Markdown links and APP_DEBUG defaults.

Never reads secret values; only checks file names and literal defaults.
"""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path
from urllib.parse import unquote

import yaml

ROOT = Path(r"C:\MY_ERP")
ERRORS: list[str] = []
WARNINGS: list[str] = []
CHECKS = 0

SKIP_DIRS = {
    ".git", "vendor", "node_modules", "public", "storage", "bootstrap",
    "release_dist", "AUDIT", "target", ".cargo",
}
VALID_COLORS = {"white", "yellow", "blue", "green", "orange", "red", "purple", "gray-dark"}
VALID_ICONS = {
    "activity", "airplay", "alert-circle", "alert-octagon", "alert-triangle",
    "archive", "arrow-down", "arrow-left", "arrow-right", "arrow-up", "at-sign",
    "award", "bar-chart", "battery", "bell", "book", "bookmark", "box",
    "briefcase", "calendar", "camera", "check", "check-circle", "check-square",
    "chevron-down", "chevron-left", "chevron-right", "chevron-up", "circle",
    "clipboard", "clock", "cloud", "code", "coffee", "command", "compass",
    "copy", "cpu", "credit-card", "crop", "crosshair", "database", "delete",
    "disc", "dollar-sign", "download", "edit", "eye", "eye-off", "facebook",
    "fast-forward", "feather", "file", "file-minus", "file-plus", "file-text",
    "film", "filter", "flag", "folder", "folder-minus", "folder-plus", "gift",
    "git-branch", "git-commit", "git-merge", "git-pull-request", "github",
    "globe", "grid", "hard-drive", "hash", "headphones", "heart", "help-circle",
    "home", "image", "inbox", "info", "instagram", "key", "layers", "layout",
    "life-buoy", "link", "link-2", "list", "lock", "log-in", "log-out", "mail",
    "map", "map-pin", "maximize", "menu", "message-circle", "message-square",
    "mic", "minimize", "minus", "monitor", "moon", "more-horizontal",
    "more-vertical", "mouse-pointer", "move", "music", "navigation", "octagon",
    "package", "paperclip", "pause", "pen-tool", "percent", "phone", "play",
    "plus", "plus-circle", "power", "printer", "radio", "refresh-ccw",
    "refresh-cw", "repeat", "rewind", "rotate-ccw", "rotate-cw", "rss", "save",
    "scissors", "search", "send", "server", "settings", "share", "shield",
    "shield-check", "shopping-bag", "shopping-cart", "shuffle", "sidebar",
    "skip-back", "skip-forward", "slash", "sliders", "smartphone", "smile",
    "speaker", "square", "star", "stop-circle", "sun", "sunrise", "sunset",
    "tablet", "tag", "target", "terminal", "thermometer", "thumbs-down",
    "thumbs-up", "toggle-left", "toggle-right", "tool", "trash", "trash-2",
    "trello", "trending-down", "trending-up", "truck", "tv", "type", "umbrella",
    "underline", "unlock", "upload", "upload-cloud", "user", "user-check",
    "user-minus", "user-plus", "user-x", "users", "video", "video-off",
    "voicemail", "volume", "volume-1", "volume-2", "volume-x", "watch",
    "wifi", "wifi-off", "wind", "x", "x-circle", "x-square", "zap", "zoom-in",
    "zoom-out",
}


def check(condition: bool, message: str) -> None:
    global CHECKS
    CHECKS += 1
    if not condition:
        ERRORS.append(message)


def warn(condition: bool, message: str) -> None:
    if not condition:
        WARNINGS.append(message)


def iter_files(suffixes: tuple[str, ...]) -> list[Path]:
    found: list[Path] = []
    for path in ROOT.rglob("*"):
        if not path.is_file() or path.suffix.lower() not in suffixes:
            continue
        if any(part in SKIP_DIRS for part in path.relative_to(ROOT).parts[:-1]):
            continue
        found.append(path)
    return found


def validate_yaml() -> None:
    global CHECKS
    for path in iter_files((".yml", ".yaml")):
        try:
            with path.open("r", encoding="utf-8") as handle:
                data = yaml.safe_load(handle)
        except Exception as exc:  # noqa: BLE001
            ERRORS.append(f"YAML syntax: {path.relative_to(ROOT)}: {exc}")
            continue
        CHECKS += 1

        relative = path.relative_to(ROOT).as_posix()
        if ".github/workflows/" in relative and isinstance(data, dict):
            check(isinstance(data.get("permissions"), dict), f"Workflow missing permissions block: {relative}")

        if ".github/ISSUE_TEMPLATE/" in relative and path.name in {"bug_report.yml", "feature_request.yml"}:
            check(isinstance(data, dict) and all(k in data for k in ("name", "description", "title", "labels", "body")),
                  f"Issue template schema incomplete: {relative}")


def validate_json() -> None:
    global CHECKS
    for path in iter_files((".json",)):
        if path.name.endswith(".lock.json"):
            continue
        try:
            with path.open("r", encoding="utf-8") as handle:
                json.load(handle)
        except Exception as exc:  # noqa: BLE001
            ERRORS.append(f"JSON syntax: {path.relative_to(ROOT)}: {exc}")
        else:
            CHECKS += 1


def validate_action() -> None:
    candidates = [ROOT / "action.yml", ROOT / "action.yaml", ROOT / "release" / "venturex-deploy-action" / "action.yml"]
    action = next((path for path in candidates if path.exists()), None)
    if action is None:
        WARNINGS.append("No GitHub Action metadata found in the primary repository (expected for a SaaS app repo).")
        return

    with action.open("r", encoding="utf-8") as handle:
        data = yaml.safe_load(handle) or {}
    relative = action.relative_to(ROOT).as_posix()

    for key in ("name", "description", "runs"):
        check(bool(data.get(key)), f"Action metadata missing required field '{key}': {relative}")
    check(len(str(data.get("name", ""))) <= 64, f"Action name exceeds 64 characters: {relative}")
    check(bool(data.get("author")) or relative.startswith("release/"), f"Action author missing: {relative}")

    runs = data.get("runs") or {}
    if isinstance(runs, dict):
        using = str(runs.get("using", ""))
        check(using in {"node20", "node24", "docker", "composite"}, f"Unsupported action runtime '{using}': {relative}")

    branding = data.get("branding") or {}
    if isinstance(branding, dict) and branding:
        icon = str(branding.get("icon", ""))
        color = str(branding.get("color", "")).lower()
        check(icon in VALID_ICONS, f"Invalid Marketplace icon '{icon}': {relative}")
        check(color in VALID_COLORS, f"Invalid Marketplace color '{color}': {relative}")
    else:
        WARNINGS.append(f"Action has no Marketplace branding block: {relative}")


def validate_action_repo_details() -> None:
    global CHECKS
    repo_dir = ROOT / "release" / "venturex-deploy-action"
    action = repo_dir / "action.yml"
    if not action.exists():
        return

    with action.open("r", encoding="utf-8") as handle:
        data = yaml.safe_load(handle) or {}
    inputs = data.get("inputs") or {}
    required = [
        name for name, config in inputs.items()
        if isinstance(config, dict) and config.get("required") is True
    ]

    readme_path = repo_dir / "README.md"
    readme = readme_path.read_text(encoding="utf-8", errors="replace") if readme_path.exists() else ""
    for name in required:
        check(
            re.search(rf"(?m)^\s+{re.escape(name)}:\s", readme) is not None,
            f"Action README missing required input '{name}'",
        )

    def _version_key(path: Path) -> tuple[int, int, int]:
        match = re.search(r"v(\d+)\.(\d+)\.(\d+)", path.name)
        return tuple(int(part) for part in match.groups()) if match else (0, 0, 0)

    release_note_files = sorted(
        repo_dir.glob("RELEASE_NOTES_v*.md"), key=_version_key, reverse=True
    )
    latest_tag = "v1.3.2"
    if release_note_files:
        match = re.search(r"v(\d+\.\d+\.\d+)", release_note_files[0].name)
        if match:
            latest_tag = f"v{match.group(1)}"

    check(
        f"venturex-deploy-action@{latest_tag}" in readme,
        f"Action README must use the latest published {latest_tag} tag",
    )
    referenced_tags = set(
        re.findall(r"venturex-deploy-action@(v\d+\.\d+\.\d+)", readme)
    )
    check(
        referenced_tags == {latest_tag},
        f"Action README tag references must all equal {latest_tag}; found {sorted(referenced_tags)}",
    )
    check(
        re.search(r"venturex-deploy-action@v1(?![.\w])", readme) is None,
        "Action README still references non-existent floating @v1 tag",
    )
    check("Ubuntu 20.04+" not in readme, "Action README still claims unsupported Ubuntu 20.04+ support")

    notes_path = repo_dir / "RELEASE_NOTES_v1.3.0_CORRECTED.md"
    check(notes_path.is_file() and notes_path.stat().st_size > 0, "Corrected v1.3.0 release notes missing or empty")
    if notes_path.exists():
        notes = notes_path.read_text(encoding="utf-8", errors="replace")
        check("@v1.3.0" in notes, "Corrected release notes must reference v1.3.0")
        check(re.search(r"@v1(?![.\w])", notes) is None, "Corrected release notes contain bare @v1 tag")
        check(
            re.search(r"(?m)^\s+(host|username|key):\s", notes) is None,
            "Corrected release notes still contain obsolete input names",
        )
        for name in required:
            check(f"{name}:" in notes, f"Corrected release notes missing required input '{name}'")

    config_text = (ROOT / ".github/ISSUE_TEMPLATE/config.yml").read_text(encoding="utf-8", errors="replace")
    check(
        "/discussions" not in config_text,
        "Issue-template contact link points to Discussions but the repository has Discussions disabled",
    )


def validate_governance() -> None:
    required = [
        "LICENSE", "README.md", "SECURITY.md", "CONTRIBUTING.md", "CODE_OF_CONDUCT.md",
        "CHANGELOG.md", "PRIVACY.md", "TERMS.md",
        ".github/CODEOWNERS", ".github/dependabot.yml", ".github/PULL_REQUEST_TEMPLATE.md",
        ".github/ISSUE_TEMPLATE/bug_report.yml", ".github/ISSUE_TEMPLATE/feature_request.yml",
        ".github/ISSUE_TEMPLATE/config.yml", "docs/POSTMORTEM_TEMPLATE.md",
    ]
    for item in required:
        path = ROOT / item
        check(path.is_file() and path.stat().st_size > 0, f"Missing or empty governance file: {item}")

    env_example = (ROOT / ".env.example").read_text(encoding="utf-8", errors="replace")
    check("APP_ENV=production" in env_example, ".env.example must default to APP_ENV=production")
    check("APP_DEBUG=false" in env_example, ".env.example must default to APP_DEBUG=false")
    check(not re.search(r"^APP_DEBUG=true\s*$", env_example, re.M), ".env.example contains APP_DEBUG=true")

    gitignore = (ROOT / ".gitignore").read_text(encoding="utf-8", errors="replace")
    for pattern in (".env", ".env.*", "!.env.example", "/vendor", "/node_modules", "storage/*.key", "*.sqlite", "*.log"):
        check(pattern in gitignore, f".gitignore missing exclusion: {pattern}")

    try:
        tracked = subprocess.run(
            ["git", "ls-files"], cwd=ROOT, capture_output=True, text=True, check=True
        ).stdout.splitlines()
    except Exception as exc:  # noqa: BLE001
        ERRORS.append(f"Unable to inspect tracked files: {exc}")
        return

    for name in tracked:
        normalized = name.replace("\\", "/")
        check(
            normalized not in {".env", ".env.local", ".env.production"}
            and not normalized.endswith(".pem")
            and not normalized.endswith(".key"),
            f"Potential secret file is tracked: {name}",
        )


def validate_links() -> None:
    link_pattern = re.compile(r"\]\(([^)]+)\)")
    for path in iter_files((".md",)):
        text = path.read_text(encoding="utf-8", errors="replace")
        for target in link_pattern.findall(text):
            target = target.split()[0].strip("<>")
            if not target or target.startswith(("http://", "https://", "mailto:", "#", "git@")):
                continue
            clean = unquote(target.split("#", 1)[0])
            if not clean:
                continue
            resolved = (path.parent / clean).resolve()
            try:
                resolved.relative_to(ROOT)
            except ValueError:
                ERRORS.append(f"Relative link escapes repository: {path.relative_to(ROOT)} -> {target}")
                continue
            check(resolved.exists(), f"Broken relative link: {path.relative_to(ROOT)} -> {target}")


def validate_debug_defaults() -> None:
    for path in iter_files((".yml", ".yaml", ".json", ".example")):
        text = path.read_text(encoding="utf-8", errors="replace")
        if re.search(r"APP_DEBUG\s*[:=]\s*['\"]?true", text, re.I):
            ERRORS.append(f"APP_DEBUG=true literal found: {path.relative_to(ROOT)}")


def main() -> int:
    validate_yaml()
    validate_json()
    validate_action()
    validate_action_repo_details()
    validate_governance()
    validate_links()
    validate_debug_defaults()

    out = ROOT / "AUDIT" / "evidence" / "github_validation.txt"
    out.parent.mkdir(parents=True, exist_ok=True)
    lines = [
        f"Checks executed: {CHECKS}",
        f"Errors: {len(ERRORS)}",
        f"Warnings: {len(WARNINGS)}",
        "Errors:",
        *[f"- {item}" for item in ERRORS],
        "Warnings:",
        *[f"- {item}" for item in WARNINGS],
    ]
    out.write_text("\n".join(lines) + "\n", encoding="utf-8")
    print("\n".join(lines))
    return 1 if ERRORS else 0


if __name__ == "__main__":
    raise SystemExit(main())
