# Fixtures

Copied verbatim from `sorocharge-core`'s `tests/golden_vectors/fixtures/`, at
the exact commit `Cargo.lock` pins, by `scripts/sync_core_fixtures.py`. Core
generates them with the pinned `@stellar/stellar-sdk` from fixed, never-funded
seeds, and records the `sac_*` events from real testnet transactions.

`CORE_FIXTURES.sha256` names the core commit and the hash of every file. CI
runs `python3 scripts/sync_core_fixtures.py --check`, which fails if a file was
edited here, is missing, or was copied from a different core commit. When the
pin moves, run the script without `--check` instead of editing anything.
