#!/usr/bin/env python3
"""Build the two installable packages from src/ into build/.

  mobipaid.ocmod.zip                   OpenCart 4, for Extensions > Installer.
                                       OpenCart 4 uses the file name as the extension code: do not rename it.
  mobipaid-opencart3-<version>.zip     OpenCart 3, to copy into the store.

Usage: python .github/scripts/build-packages.py
"""

import json
import re
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SRC = ROOT / "src"
BUILD = ROOT / "build"


def write_zip(target, entries):
    with zipfile.ZipFile(target, "w", zipfile.ZIP_DEFLATED) as archive:
        for name, path in entries:
            archive.write(path, name)
    print(f"{target.relative_to(ROOT).as_posix()} ({len(entries)} files)")


def files(folder, prefix=""):
    return [(prefix + p.relative_to(folder).as_posix(), p) for p in sorted(folder.rglob("*")) if p.is_file()]


version = json.loads((SRC / "opencart4/install.json").read_text(encoding="utf-8"))["version"]
for api in ("opencart3/catalog/controller/mobipaid/mobipaidapi.php", "opencart4/system/library/api.php"):
    found = re.search(r"VERSION = '([^']+)'", (SRC / api).read_text(encoding="utf-8")).group(1)
    if found != version:
        raise SystemExit(f"Version mismatch: install.json has {version}, src/{api} has {found}")

BUILD.mkdir(exist_ok=True)
extras = [("LICENSE", ROOT / "LICENSE"), ("changelog.md", ROOT / "changelog.md")]
write_zip(BUILD / "mobipaid.ocmod.zip", files(SRC / "opencart4") + extras[:1])
write_zip(
    BUILD / f"mobipaid-opencart3-{version}.zip",
    files(SRC / "opencart3", "upload/") + extras + [("INSTALL.txt", ROOT / "docs/readme.txt")],
)
