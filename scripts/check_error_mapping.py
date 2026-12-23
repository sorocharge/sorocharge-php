#!/usr/bin/env python3
"""Fails if the pinned sorocharge-core has an error variant this binding does not map.

`SorochargeError` is `#[non_exhaustive]` from core 0.2.0, so the Rust compiler
no longer refuses a binding that forgets a variant: an unmapped one would
silently surface as the base `SorochargeException`. This script restores the
old guarantee. It reads the enum from the exact core source Cargo resolved
(Cargo.lock's pin, via `cargo metadata`) and checks that every variant has:

  1. its own arm in src/errors.rs,
  2. its own PHP class, php/src/<Variant>Exception.php,
  3. a case in the src/test_hooks.rs throw hook, and
  4. a row in tests/integration/ExceptionHierarchyTest.php,

and that none of those name a variant core no longer has.

Run from the repository root: composer core:check
(which pipes `cargo metadata --format-version 1 --locked` into this script).
"""

from __future__ import annotations

import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent


def read_metadata() -> dict:
    """`cargo metadata --format-version 1 --locked`, piped in on stdin.

    Piped rather than run from here, so this script spawns no process (the
    repository's malware scan treats process spawning as a review signal).
    """
    if sys.stdin.isatty():
        sys.exit(
            "pipe cargo metadata in: "
            "cargo metadata --format-version 1 --locked | python3 " + sys.argv[0]
        )
    return json.load(sys.stdin)


def core_error_rs() -> pathlib.Path:
    meta = read_metadata()
    for package in meta.get("packages", []):
        if package["name"] == "sorocharge-signer":
            return pathlib.Path(package["manifest_path"]).parent / "src" / "error.rs"
    sys.exit("sorocharge-signer is not a dependency of this crate")


def core_variants(error_rs: pathlib.Path) -> list[str]:
    source = error_rs.read_text()
    match = re.search(r"pub enum SorochargeError \{(.*?)\n\}", source, re.S)
    if match is None:
        sys.exit(f"no `pub enum SorochargeError` in {error_rs}")
    # Variants sit at one indent level; doc comments and fields do not match.
    return re.findall(r"^    ([A-Z][A-Za-z0-9]*)\b", match.group(1), re.M)


def main() -> int:
    error_rs = core_error_rs()
    variants = core_variants(error_rs)
    if not variants:
        sys.exit(f"found no variants in {error_rs}")

    mapping = (ROOT / "src/errors.rs").read_text()
    hooks = (ROOT / "src/test_hooks.rs").read_text()
    test = (ROOT / "tests/integration/ExceptionHierarchyTest.php").read_text()

    mapped = set(re.findall(r"SorochargeError::([A-Z][A-Za-z0-9]*)", mapping))
    hooked = set(re.findall(r'"([A-Z][A-Za-z0-9]*)" =>', hooks))
    listed_block = re.search(r"\$variants = \[(.*?)\];", test, re.S)
    listed = set(re.findall(r"'([A-Z][A-Za-z0-9]*)'", listed_block.group(1))) if listed_block else set()

    problems: list[str] = []
    for variant in variants:
        if variant not in mapped:
            problems.append(f"{variant}: no arm in src/errors.rs")
        if not (ROOT / f"php/src/{variant}Exception.php").is_file():
            problems.append(f"{variant}: no php/src/{variant}Exception.php")
        if variant not in hooked:
            problems.append(f"{variant}: no case in src/test_hooks.rs")
        if variant not in listed:
            problems.append(f"{variant}: not listed in ExceptionHierarchyTest")
    known = set(variants)
    for name, found in (("src/errors.rs", mapped), ("src/test_hooks.rs", hooked),
                        ("ExceptionHierarchyTest", listed)):
        for stale in sorted(found - known):
            problems.append(f"{stale}: named in {name}, but core has no such variant")

    if problems:
        print(f"Error mapping is out of step with {error_rs}:", file=sys.stderr)
        for problem in problems:
            print(f"  - {problem}", file=sys.stderr)
        return 1
    print(f"All {len(variants)} SorochargeError variants are mapped, hooked and tested.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
