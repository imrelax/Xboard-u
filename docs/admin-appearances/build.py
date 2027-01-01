"""Build the current Aurora theme using only the Python standard library."""
from hashlib import sha256
from pathlib import Path
from zipfile import ZipFile, ZipInfo
import json
import re


ROOT = Path(__file__).resolve().parent
FILES = ("config.json", "style.css", "assets/day.webp", "assets/night.webp", "assets/login.jpg")
SCRIPTS = ("theme.js", "lib/drops.js", "lib/rain.js", "lib/flight.js")


def unique_keys(pairs):
    data = dict(pairs)
    if len(data) != len(pairs):
        raise ValueError("Duplicate example configuration key")
    return data


def version(config: dict) -> str:
    value = config.get("version")
    if not isinstance(value, str) or not re.fullmatch(r"(?:0|[1-9]\d{0,3})(?:\.(?:0|[1-9]\d{0,3})){2}", value):
        raise ValueError("Unexpected example version")
    return value


def write_package(package: Path, config: bytes, scripts: dict) -> None:
    # Stored entries, fixed metadata and LF text are reproducible across platforms.
    with ZipFile(package, "w") as archive:
        for name in FILES + tuple(scripts):
            source = scripts.get(name, ROOT / "Aurora" / name)
            data = config if name == "config.json" else source.read_bytes()
            if name.endswith((".json", ".css", ".js")):
                data = data.replace(b"\r\n", b"\n")
            entry = ZipInfo("Aurora/" + name, (2026, 1, 1, 0, 0, 0))
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, data)
    if package.stat().st_size > 2 * 1024 * 1024:
        raise ValueError(f"{package.name} exceeds the 2 MiB example budget")


def build(directory: Path, *, test_fixtures: bool = False) -> None:
    directory = directory.resolve()
    if test_fixtures:
        repo = ROOT.parents[1]
        if directory == repo or repo in directory.parents:
            raise ValueError("Build test fixtures in a fresh directory outside the repository")
    source = ROOT / "Aurora"
    original = (source / "config.json").read_bytes()
    base = json.loads(original, object_pairs_hook=unique_keys)
    if base["id"] != "aurora" or "configs" in base or "effects" in base:
        raise ValueError("Keep the original Aurora configuration unchanged")
    settings = json.loads((ROOT / "aurora-settings.json").read_bytes(), object_pairs_hook=unique_keys)
    if set(settings) != {"version", "configs"} or not isinstance(settings["configs"], list) or not settings["configs"]:
        raise ValueError("The settings overlay must contain only version and a nonempty configs list")
    if tuple(map(int, version(settings).split("."))) <= tuple(map(int, version(base).split("."))):
        raise ValueError("The settings example requires a higher version")

    motion = json.loads((ROOT / "aurora-motion/config.json").read_bytes(), object_pairs_hook=unique_keys)
    if set(motion) != {"version", "description"}:
        raise ValueError("The motion overlay only changes version and description")
    if tuple(map(int, version(motion).split("."))) <= tuple(map(int, version(settings).split("."))):
        raise ValueError("The motion example requires a higher version")

    controls = json.loads((ROOT / "aurora-controls/config.json").read_bytes(), object_pairs_hook=unique_keys)
    if set(controls) != {"version", "description", "configs"} or not isinstance(controls["configs"], list):
        raise ValueError("Expected the script settings overlay")
    if tuple(map(int, version(controls).split("."))) <= tuple(map(int, version(motion).split("."))):
        raise ValueError("The configurable animation example requires a higher version")

    merged = {**base, **settings}
    latest = {**merged, **controls, "configs": settings["configs"] + controls["configs"]}
    # Keep 1.3.0 reproducible and share the unchanged lens and menu animation modules.
    scripts = {name: ROOT / "aurora-motion" / name for name in SCRIPTS}
    updated = {**scripts, **{name: ROOT / "aurora-controls" / name for name in ("theme.js", "lib/rain.js")}}
    targets = [(latest, updated)]
    if test_fixtures:
        targets = [(base, {}), (merged, {}), ({**merged, **motion}, scripts)]
    directory.mkdir(exist_ok=not test_fixtures, parents=True)
    lines = []
    for config, modules in targets:
        name = f"aurora-{version(config)}.zip"
        package = directory / name
        data = original if config is base else (json.dumps(config, ensure_ascii=False, indent=2) + "\n").encode("utf-8")
        write_package(package, data, modules)
        lines.append(f"{sha256(package.read_bytes()).hexdigest()}  {name}\n")
    sums = "".join(lines)
    (directory / "SHA256SUMS").write_bytes(sums.encode("ascii"))
    print(sums, end="")


if __name__ == "__main__":
    import argparse
    parser = argparse.ArgumentParser(description=__doc__)
    destination = parser.add_mutually_exclusive_group()
    destination.add_argument("--output", type=Path, default=ROOT / "packages",
                             help="Output directory for the current release")
    destination.add_argument("--test-fixtures", type=Path, metavar="DIR",
                             help="Rebuild older versions only for upgrade tests in a new directory outside the repository")
    args = parser.parse_args()
    build(args.test_fixtures or args.output, test_fixtures=args.test_fixtures is not None)
