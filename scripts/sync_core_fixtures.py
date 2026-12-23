#!/usr/bin/env python3
"""Copies sorocharge-core's golden vectors into tests/fixtures/, from the exact core pin.

The suite tests this binding against the same reference-SDK fixtures core
tests itself against, so "the PHP package and the Rust engine agree" is a
checked claim, not a hope. The fixtures must therefore come from the core
commit Cargo.lock actually builds, never from a newer or older one.

    composer core:sync    # copy, and rewrite the manifest
    composer core:check   # CI: fail if anything drifted (also runs check_error_mapping.py)

Both pipe `cargo metadata --format-version 1 --locked` into this script.

The manifest, tests/fixtures/CORE_FIXTURES.sha256, records the core revision
and a SHA-256 per file. --check fails if a fixture was edited by hand, if one
is missing, or if the core pin moved without a re-sync.
"""

from __future__ import annotations

import hashlib
import json
import pathlib
import shutil
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
DEST = ROOT / "tests" / "fixtures"
MANIFEST = DEST / "CORE_FIXTURES.sha256"

# The signer-level fixtures: everything this binding can build, sign, verify
# or check effects against. The x402/MPP wire fixtures are not copied, because
# nothing here binds those crates yet (sorocharge-php#5).
FIXTURES = [
    "address_v2_contract_payer.json",
    "address_v2_transfer.json",
    "address_v2_transfer_signed.json",
    "delegated_transfer.json",
    "delegated_transfer_many_signers.json",
    "delegated_transfer_signed.json",
    "legacy_transfer.json",
    "legacy_transfer_max_amount.json",
    "legacy_transfer_min_amount.json",
    "legacy_transfer_signed.json",
    "sac_issuer_burn_events.json",
    "sac_issuer_mint_events.json",
    "sac_native_transfer_events.json",
]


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


def core_checkout() -> tuple[pathlib.Path, str]:
    meta = read_metadata()
    for package in meta.get("packages", []):
        if package["name"] == "sorocharge-signer":
            source = package["source"] or ""
            rev = source.rsplit("#", 1)[-1] if "#" in source else "unknown"
            # .../crates/sorocharge-signer/Cargo.toml -> repository root
            root = pathlib.Path(package["manifest_path"]).parents[2]
            return root / "tests" / "golden_vectors" / "fixtures", rev
    sys.exit("sorocharge-signer is not a dependency of this crate")


def sha256(path: pathlib.Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def manifest_text(rev: str) -> str:
    lines = [f"# sorocharge-core {rev} tests/golden_vectors/fixtures/"]
    lines += [f"{sha256(DEST / name)}  {name}" for name in FIXTURES]
    return "\n".join(lines) + "\n"


def main(argv: list[str]) -> int:
    source, rev = core_checkout()
    check = "--check" in argv
    problems = []
    for name in FIXTURES:
        upstream = source / name
        local = DEST / name
        if not upstream.is_file():
            problems.append(f"{name}: not in core {rev}")
            continue
        if check:
            if not local.is_file():
                problems.append(f"{name}: missing from tests/fixtures/")
            elif sha256(local) != sha256(upstream):
                problems.append(f"{name}: differs from core {rev}")
        else:
            shutil.copyfile(upstream, local)
    if check:
        if not MANIFEST.is_file() or MANIFEST.read_text() != manifest_text(rev):
            problems.append("CORE_FIXTURES.sha256 does not match the files and the core pin")
        if problems:
            print("Fixtures are out of step with the pinned sorocharge-core:", file=sys.stderr)
            for problem in problems:
                print(f"  - {problem}", file=sys.stderr)
            print("Run: composer core:sync", file=sys.stderr)
            return 1
        print(f"All {len(FIXTURES)} fixtures match sorocharge-core {rev}.")
        return 0
    if problems:
        for problem in problems:
            print(problem, file=sys.stderr)
        return 1
    MANIFEST.write_text(manifest_text(rev))
    print(f"Copied {len(FIXTURES)} fixtures from sorocharge-core {rev}.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
