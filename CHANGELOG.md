# Changelog

Notable changes to `sorocharge-php`. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
uses [semantic versioning](https://semver.org/). Before `1.0.0`, a minor
bump may break the API.

## [Unreleased]

Brings the binding up to `sorocharge-core` 0.2.0. Since 0.1.2, core's signer
crate added five public functions and the `SpendingPolicy` and
`VerifiedCharge` types. This release wraps all of them except `parse_address`
(which `ChargeParams` already uses) and the HTTP retry helper, and checks the
binding against core's own golden vectors.

### Added

- `Sorocharge::verifyDelegatedThreshold($entry, $expected, $currentLedger,
  $networkPassphrase, $signerWeights, $threshold)`, binding core's
  `verify_delegated_threshold`: checks that the delegate signatures which
  verify carry at least `$threshold` weight, as a multisig account contract
  would, before fees are spent submitting. Closes #21. The weight table is
  refused if its weights could overflow `u32` when added, which guards
  against sorocharge-core#464 from this side.
- `Sorocharge\SpendingPolicy` (`denyAll`, `permissive`, `allowAsset`,
  `allowRecipient`, `check`) and `PolicyViolationException`, binding core's
  payer-side spending policy. An agent paying for API calls can refuse a
  charge in the wrong asset, over its per-payment limit, or to an unknown
  recipient before its key is used. Immutable: each `allow*` returns a new
  policy.
- `Sorocharge\VerifiedCharge`: `verifyEntry` now returns the payer, nonce,
  expiry, credential kind and delegates it checked, so a facilitator can
  record the nonce for replay protection without decoding the XDR a second
  time.
- `UnsignedEntry::signatureExpirationLedger()` and
  `SignedEntry::signatureExpirationLedger()`. Closes #4, which waited on
  core exposing it.
- `Sorocharge::caip2ForPassphrase()` and `Sorocharge::networkIdHash()`: the
  CAIP-2 ids (`stellar:testnet`, `stellar:pubnet`) that x402 and MPP put on
  the wire, from the same mapping core's protocol crates use.
- Exceptions for core 0.2.0's four new errors:
  `UnsupportedSignerAddressException`, `NonceGenerationFailedException`,
  `AmountNonPositiveException` and `UnsupportedNetworkException`.
- `tests/integration/CoreConformanceTest.php` runs every signer-level golden
  vector in core through the PHP API: builds match `@stellar/stellar-sdk`
  byte for byte apart from the random nonce, SDK-signed entries verify and
  report their own nonce and expiry, fail on the other network, and meet
  their delegate threshold, and recorded testnet mint, burn and transfer
  events pass or fail exactly as in core.
- `scripts/sync_core_fixtures.py` copies those vectors from the exact core
  commit `Cargo.lock` pins and records their hashes; CI fails on drift.
- `scripts/check_error_mapping.py` fails CI if core has an error variant
  without its own PHP class, mapping, test hook and test. Core's error enum
  became `#[non_exhaustive]`, so the compiler no longer catches this.
- `examples/x402-payer-guard.php`: an agent that pays a fair x402 charge and
  refuses an inflated or misdirected one before signing. Runs with no
  network or keys, and the suite runs it.
- Exceptions for the six errors core main added after `d1b4af4`:
  `PayerEqualsRecipientException`, `PayerAsDelegateException`,
  `NestedDelegatesUnsupportedException`, `UnsortedDelegateSignersException`,
  `UnsignedEntryException` and `InvalidSecretSeedException`.
- 81 tests (115 to 196).

### Changed

- **Core pin:** `sorocharge-signer` v0.1.2 to the 0.2.0 workspace, and
  `stellar-xdr` 28.0.0 to 30.0.0 to match it. Pinned to core commit
  `7da96f5` (core main on 2026-12-24) because core has not tagged `v0.2.0`
  yet; the pin moves to the tag before this is released.
- **Possibly breaking:** a charge whose payer and recipient are the same
  address is refused with `PayerEqualsRecipientException`, by both
  `buildChargeEntry` and `verifyEntry` (where it is checked right after the
  invocation shape, before the asset). A delegated entry listing the payer
  among its own delegates is refused with `PayerAsDelegateException`.
- **Possibly breaking:** signing with a contract (`C...`) or muxed address
  now throws `UnsupportedSignerAddressException` instead of
  `SigningFailedException`. Both still extend `SorochargeException`.
- **Possibly breaking:** a zero amount is now refused when an entry is
  built (`AmountNonPositiveException`), not only when it is verified.
- `verifyEntry` returns `VerifiedCharge` instead of `void`. Code that
  ignores the return value is unaffected.
- An error variant added in a later core, and not yet mapped here, surfaces
  as `InternalErrorException` instead of failing to compile; the CI check
  above catches it first.

### Fixed

- That fallback used to name the abstract `SorochargeException`, which
  cannot be thrown, so an unmapped core error reached PHP as a bare `\Error`
  that `catch (SorochargeException)` missed.

## [0.2.1] — 2026-11-04

### Fixed

- The release workflow built no `macos-x86_64` binary. It pinned the
  `macos-13` runner, which GitHub retired on 4 December 2025; the five Intel
  macOS jobs were never assigned a runner and sat in `queued` rather than
  failing, so the run reported nothing wrong. Now `macos-15-intel`, which is
  the current standard Intel label. Found by cutting 0.2.0: that tag built 15
  of its 20 binaries and so was never released, and 0.2.1 is the first tag to
  publish the full set.
- The three jobs that do not build the extension no longer follow
  `ubuntu-latest` either. Nothing was broken by it, but an unpinned label lets
  a GitHub-side image rollout change what a green build means with no commit
  in between, which is exactly how the Ubuntu 26 breakage below reached `main`.

## [0.2.0] — 2026-11-04

### Added

- `Sorocharge::verifyTransferEffects(array $events, ChargeParams $expected)`,
  binding the core's `verify_transfer_effects`. `verifyEntry` proves the payer
  authorized a charge; it cannot prove that submitting the transaction moves
  only that charge. This reads the diagnostic events from a simulation and
  rejects any balance movement that is not the expected transfer — an extra
  mint, burn, clawback, a second transfer, or a balance event from another
  contract. Callers who build, fee-sponsor or submit transactions should run
  it before submitting.

  This also makes `SimulationEventsMalformedException`,
  `UnexpectedBalanceChangeException` and `ExpectedTransferMissingException`
  reachable. All three shipped in 0.1.0 but nothing could throw them.
- Prebuilt extension binaries. `.github/workflows/release.yml` builds for PHP
  8.1–8.5 across `linux-x86_64`, `linux-aarch64`, `macos-x86_64` and
  `macos-aarch64` and drafts a release with `SHA256SUMS`. Each binary must
  load, expose all four native functions, contain no test hooks, and pass the
  suite before it is uploaded.
- `scripts/install.sh`: checks prerequisites before building, verifies the
  built extension loads in the PHP on `PATH`, and prints the exact
  `extension=` line and drop-in ini directory.
- `CONTRIBUTING.md`, `SECURITY.md` and `CODE_OF_CONDUCT.md`, plus issue
  forms, a pull-request checklist and Dependabot for Cargo and Actions.
- `docs/`: a facilitator guide covering simulate-then-submit, and a threat
  model describing what each check does and does not prove.
- CI now also builds and tests on macOS, which the README has always claimed
  as a supported platform.
- Static analysis of the PHP layer with PHPStan at its strictest level,
  against the extension's own stubs.

### Changed

- The install instructions no longer tell you to run
  `composer require sorocharge/sorocharge`. That has never worked: the package
  is not on Packagist. The README now gives the VCS-repository recipe, which
  does, and says that publication is still pending.
- Tests that call `Sorocharge\Internal\*` carry
  `#[Group('needs-test-hooks')]`, so the release pipeline can run the suite
  against a hook-free binary. `tests/bootstrap.php` takes
  `SOROCHARGE_RELEASE_BINARY=1` to expect their absence, and fails if the
  hooks are present anyway.

### Fixed

- CI pins `ubuntu-24.04` instead of following `ubuntu-latest`. That label has
  migrated to Ubuntu 26, whose default clang is llvm-21, and bindgen cannot
  parse llvm-21's x86 SSE intrinsics headers against the PHP headers — every
  Linux job failed with "Unable to generate bindings for PHP" before reaching
  a test. A build that compiles against the system clang should name its
  image rather than follow a moving label.
- `testFatalErrorInClosureStopsTheScriptCleanly` no longer asserts a specific
  fatal-error exit code. PHP reports one as 255 on most builds and as 1 on
  others, which says nothing about the behaviour under test.
- The same test guards its shutdown-function assertion by version. PHP runs
  shutdown functions after a memory-limit abort from 8.2; on 8.1 it does not.
  Measured on both Linux and macOS across 8.1–8.5, so it tracks the engine
  version, not the platform.

Both test fixes were only reachable through CI: the suite had never run on
PHP 8.1 on either platform, or on macOS at all, before this release.

## [0.1.0] — 2026-10-20

First release: the signer, bound for PHP.

### Added

- `Sorocharge\ChargeParams`, immutable and validated, with amounts as
  canonical non-negative integer strings — never PHP `int`, which loses
  precision above `PHP_INT_MAX`.
- `Sorocharge::buildChargeEntry()` for all three CAP-71 credential shapes:
  `legacy`, `v2` (`AddressV2`) and `delegated`.
- `Sorocharge::signEntry()`, taking a PHP closure as the signer so the private
  key never passes through this library. Signing runs in two passes so the
  closure is never called from inside the core's stack frames, and fails
  closed if the preimage differs between them.
- `Sorocharge::verifyEntry()`, throwing the exception for the first failing
  check in the core's order.
- `UnsignedEntry::toXdr()`, `SignedEntry::toXdr()`, `SignedEntry::fromXdr()`.
- One exception class per `SorochargeError` variant, all under the abstract
  `Sorocharge\SorochargeException`. The mapping is exhaustive with no wildcard
  arm, so a new core variant fails to compile until it is mapped. Input this
  layer rejects before the core sees it throws SPL's
  `\InvalidArgumentException` instead.
- A Rust panic surfaces as `InternalErrorException` rather than crashing PHP,
  proven by a test that deliberately triggers one.
- Hand-written IDE stubs, kept honest by a reflection test that compares them
  against the loaded extension.
- Runnable examples: a plain Composer script and a Laravel middleware.
- CI across PHP 8.1–8.5 with `fmt`, `clippy -D warnings`, and the suite run
  against the real compiled extension, plus a malware and supply-chain scan.

[Unreleased]: https://github.com/sorocharge/sorocharge-php/compare/v0.2.1...HEAD
[0.2.1]: https://github.com/sorocharge/sorocharge-php/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/sorocharge/sorocharge-php/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/sorocharge/sorocharge-php/releases/tag/v0.1.0
