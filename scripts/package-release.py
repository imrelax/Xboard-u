#!/usr/bin/env python3
"""Build release assets from tracked files, including vendored admin assets."""
import hashlib
import pathlib
import re
import subprocess
import sys
import tarfile

root = pathlib.Path(__file__).resolve().parent.parent
version, destination = sys.argv[1:]
if not re.fullmatch(r"v\d+\.\d+\.\d+(?:-rc\d+)?", version):
    raise SystemExit("Expected vX.Y.Z or vX.Y.Z-rcN")
out = pathlib.Path(destination).resolve()
if out == root or root in out.parents:
    raise SystemExit("Release output must be outside the source directory")
out.mkdir(parents=True, exist_ok=True)
if any(out.iterdir()):
    raise SystemExit("Release output must be empty")
for source, name in [("install.sh", "install.sh"), ("compose.sample.yaml", "compose.yaml"),
                     ("compose.host.sample.yaml", "compose.host.yaml"),
                     ("compose.xboard-u.yaml", "compose.xboard-u.yaml"), ("LICENSE", "LICENSE")]:
    content = (root / source).read_text(encoding="utf-8")
    content = re.sub(r"ghcr\.io/(?:toto0912|imrelax)/xboard-u:[\w.-]+", f"ghcr.io/imrelax/xboard-u:{version}", content)
    (out / name).write_text(content, encoding="utf-8", newline="\n")

def tracked(directory):
    return subprocess.check_output(["git", "-C", str(directory), "ls-files", "-z"]).decode().split("\0")[:-1]

paths = tracked(root)
loon_template = "resources/rules/default.loon.conf"
if loon_template not in paths or not (root / loon_template).read_text(encoding="utf-8").strip():
    raise SystemExit("Missing packaged Loon default template")
with tarfile.open(out / "xboard-u-source.tar.gz", "w:gz") as archive:
    for path in sorted(paths):
        if path.startswith(("theme/Xboard/assets/", "public/assets/admin/", "public/theme/Xboard/")):
            continue
        # Do not follow symlinks, include untracked runtime files, or traverse dirs.
        archive.add(root / path, arcname=f"xboard-u/{path}", recursive=False)
checksums = [f"{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.name}\n"
             for p in sorted(out.iterdir())]
(out / "SHA256SUMS.txt").write_text("".join(checksums), encoding="utf-8", newline="\n")
print(f"Packaged {len(paths)} tracked source files and {len(checksums)} assets")
