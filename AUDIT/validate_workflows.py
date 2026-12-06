import sys
from pathlib import Path

import yaml

ROOT = Path(r"C:\MY_ERP")
ACTION = ROOT / "release" / "venturex-deploy-action" / "action.yml"

errors = []

for path in sorted((ROOT / ".github" / "workflows").glob("*.yml")):
    try:
        yaml.safe_load(path.read_text(encoding="utf-8"))
        print(f"WORKFLOW_YAML_OK={path.name}")
    except Exception as exc:  # noqa: BLE001
        errors.append(f"{path.name}: {exc}")

for path in sorted((ROOT / "release" / "venturex-deploy-action" / ".github" / "workflows").glob("*.yml")):
    try:
        yaml.safe_load(path.read_text(encoding="utf-8"))
        print(f"ACTION_WORKFLOW_YAML_OK={path.name}")
    except Exception as exc:  # noqa: BLE001
        errors.append(f"{path.name}: {exc}")

try:
    action = yaml.safe_load(ACTION.read_text(encoding="utf-8"))
except Exception as exc:  # noqa: BLE001
    errors.append(f"action.yml: {exc}")
    action = {}

if action:
    name = action.get("name", "")
    description = action.get("description", "")
    author = action.get("author", "")
    runs = action.get("runs", {})
    branding = action.get("branding", {})

    if not isinstance(name, str) or not name.strip() or len(name) > 100:
        errors.append("action name invalid")
    if not isinstance(description, str) or not description.strip() or len(description) > 125:
        errors.append("action description invalid")
    if not isinstance(author, str) or not author.strip():
        errors.append("action author invalid")
    if runs.get("using") != "composite":
        errors.append(f"runs.using invalid: {runs.get('using')}")
    if not runs.get("steps"):
        errors.append("composite action has no steps")
    if branding.get("icon") != "package":
        errors.append(f"branding.icon invalid: {branding.get('icon')}")
    if branding.get("color") != "blue":
        errors.append(f"branding.color invalid: {branding.get('color')}")

    print(f"ACTION_NAME_LEN={len(name)}")
    print(f"ACTION_DESCRIPTION_LEN={len(description)}")
    print(f"ACTION_RUNS_USING={runs.get('using')}")
    print(f"ACTION_INPUTS={len(action.get('inputs', {}))}")
    print(f"ACTION_BRANDING={branding.get('icon')}/{branding.get('color')}")

if errors:
    for error in errors:
        print(f"VALIDATION_ERROR={error}")
    sys.exit(1)

print("ALL_WORKFLOW_AND_MARKETPLACE_VALIDATIONS_PASSED")
