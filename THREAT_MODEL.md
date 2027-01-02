# Threat model: the PHP binding layer

This document covers the threats specific to `sorocharge-php`: a native PHP
extension, written in Rust with `ext-php-rs`, that sits between a PHP process
and [`sorocharge-core`](https://github.com/sorocharge/sorocharge-core).

It does **not** repeat the signing-engine threats — a malicious payer, a
malicious or compromised payee or facilitator, replay, the meaning of each
verification check. Those belong to the core and are covered by core's
[THREAT_MODEL.md](https://github.com/sorocharge/sorocharge-core/blob/main/THREAT_MODEL.md).
For what a passing `verifyEntry` or `verifyTransferEffects` entitles a caller
to conclude, read [docs/threat-model.md](docs/threat-model.md).

What is left for this repository is narrower, but easy to get wrong: a Rust
library running inside the Zend engine's address space, converting PHP values
into money amounts and back, and calling PHP code from the middle of a signing
operation. Each section below names a threat, says how this layer defends
against it, where that defence is tested, and what is not defended.

## Assets

- **The integrity of a verification result.** A check that failed must never
  return normally. A caller reads a normal return as "paid".
- **The exact amount, asset, payer, recipient and ledger bound** a PHP caller
  passed, arriving at core unchanged.
- **The PHP process.** Memory safety and the engine's own control flow: a
  crash, a corrupted heap or a fatal error that turns into something
  catchable are all failures of this layer.
- **Key material the caller holds.** This library never sees a private key,
  but it does see the signing preimage and the signature the caller's closure
  returns, and must not leak either.
- **The shipped binary** matching its source, without test-only code.

## Trust boundaries

| Boundary | Untrusted side |
|---|---|
| PHP → Rust arguments | Every argument of every exported function. PHP's type juggling means a declared `string` can arrive from a caller who passed something else and let the facade coerce it. |
| Wire → `SignedEntry::fromXdr` | The base64 XDR a payee receives from a payer. Attacker-controlled by definition. |
| Rust → PHP signing closure | The closure is the caller's code. It can throw, return garbage, exhaust memory, or exit. |
| Rust → PHP autoloader | Throwing an exception looks up its class, which may run Composer's autoloader: arbitrary PHP, in the middle of a native call. |
| Contributor → `main` | Every pull request. See "Supply chain" below. |

## 1. A Rust panic unwinding into the Zend engine

**Threat.** Unwinding a Rust panic through C frames is undefined behaviour.
In practice it is a crash at best; at worst the engine continues with
corrupted state. A panic can come from a bug in this crate, in core, in
`stellar-xdr`, or from an arithmetic or indexing edge case reached only by
hostile input.

**Defences.**

- Every exported function and fallible method wraps its body in
  `errors::guard` (`src/errors.rs`), which runs it under `catch_unwind` and
  turns a caught panic into `Sorocharge\InternalErrorException`, a subclass of
  `SorochargeException`. A caller's `catch (SorochargeException $e)` catches
  it; nothing unwinds past the binding.
- `ext-php-rs` 0.16 also stops a panic at its own handler boundary, as a
  second line. It surfaces that as a bare `\Error`, which is why `guard` is
  still applied everywhere.
- `Cargo.toml` sets `panic = "unwind"` for release builds. With `"abort"`,
  `catch_unwind` cannot catch anything and a panic kills the PHP worker.

**Tested.** `ExceptionHierarchyTest` calls `Sorocharge\Internal\trigger_panic`,
which panics inside `guard`, and asserts `InternalErrorException` is thrown.
That hook exists only in builds with the `test-hooks` feature (see section 7).

**Not defended.** Getters that cannot fail (`ChargeParams::getAmount` and the
like, `VerifiedCharge`'s accessors) are not wrapped in `guard`. A panic there
would be caught by `ext-php-rs`'s handler and surface as `\Error` rather than
`InternalErrorException`. An abort — a double panic, a stack overflow, an
allocation failure in Rust — is not a panic and cannot be caught by anything;
it ends the process.

## 2. Calling PHP from inside core: the signing closure

**Threat.** `Sorocharge::signEntry` takes a PHP callable. The naïve binding
passes it to core as a `Signer` and lets core call it. Then the closure runs
while core's stack frames, which own heap values, are live. If the closure
triggers a PHP fatal error, the engine *bails out* with a `longjmp` straight
over those Rust frames: their destructors never run, locks are never
released, and the process continues on a stack Rust believes is still in use.

**Defences.** `src/signer.rs` never calls PHP from inside core:

1. **Pass one** gives core a `CapturePreimage` signer, which records the
   preimage core asks it to sign and returns a dummy signature. Core's frames
   return; the dummy result is dropped.
2. The closure is then called from this crate's own frame, inside
   `ext-php-rs`'s `try_catch`, so a bailout lands there instead of jumping
   over anything.
3. **Pass two** gives core a `FixedSignature` signer holding the closure's
   signature. It refuses to sign if core asks for a preimage that differs from
   the one captured in pass one (`SigningFailedException`: "signing preimage
   changed between passes"), so a signature is never attached to bytes the
   closure did not see.
4. If the closure bailed out, `sign_entry` lets every Rust value it created
   drop first, and only then resumes the bailout. The script stops exactly as
   it would without the extension: not a crash, and not a catchable exception.

If the closure throws, its exception is left pending and reaches the caller
unchanged. If it returns anything other than a 64-byte string, the result is
`SigningFailedException`.

**Tested.** `SignEntryTest`:

- `testFatalErrorInClosureStopsTheScriptCleanly` runs a child PHP process
  with `memory_limit=32M` and a closure that allocates 256 MiB. It asserts
  the process dies of the memory limit, that the fatal error was not caught,
  and that execution did not continue past it. This is the PHP memory-limit
  exhaustion case: the Zend allocator's limit is enforced by a bailout, so it
  exercises exactly the path above.
- `testClosureExceptionReachesTheCallerUnchanged` and
  `testRejectsClosureReturningSomethingOtherThan64Bytes` cover the other
  outcomes.
- `testSignatureRoundTripsThroughVerifyEntry` proves pass two attaches a
  signature that core then verifies, for every credential kind.

**Not defended.** The closure runs with the full power of the PHP process.
What it does with the preimage — log it, send it somewhere — is the caller's
code, and out of this library's reach.

## 3. The exception class lookup runs PHP

**Threat.** The exception classes live in `php/src/` as ordinary PHP, so
throwing one means finding its class entry, which may invoke the Composer
autoloader. Running arbitrary PHP while this crate's Rust values are still on
the stack reopens the problem in section 2. Running it while the closure's own
exception is still pending can lose that exception.

**Defences.** A binding returns a `Failure` that only *names* the class
(`src/errors.rs`). `ext-php-rs` converts it into an exception after the
binding has returned and its values have been dropped. If an exception is
already pending, the lookup is skipped entirely. If the class cannot be found
(the Composer package is not installed), the failure is still thrown, as
`\Error`, with the original message and a note about the missing package —
never swallowed, and never turned into a normal return.

## 4. A check failing without an exception

**Threat.** The worst outcome for a payment library is a verification that
fails and returns normally, or a core error mapped to the wrong class so a
caller's specific `catch` misses it.

**Defences.**

- Every binding returns `BindResult<T>`. A core `Err` becomes a PHP exception;
  there is no code path that converts one into `null`, `false` or a return
  code.
- `errors::to_php` maps every `SorochargeError` variant core defines to its
  own subclass. Core's enum is `#[non_exhaustive]`, so the compiler cannot
  prove the match is complete: a variant added by a later core falls back to
  the base `SorochargeException` (still a failure, still caught by a generic
  `catch`). `scripts/check_error_mapping.py` runs in the required
  `core-parity` CI job and fails if the pinned core has a variant that is not
  mapped explicitly.

**Tested.** `ExceptionHierarchyTest` drives every variant through
`Sorocharge\Internal\throw_core_error` and asserts its exact class.
`VerifyEntryTest` has one test per verification failure mode, through the
public API. `CoreConformanceTest` checks the binding against core's golden
vectors, which `core-parity` confirms are byte-identical to the pinned core's.

## 5. Amounts, ledgers and addresses crossing the boundary

**Threat.** PHP's `int` is 64-bit and silently becomes a `float` past
`PHP_INT_MAX`; base-unit Stellar amounts are `i128`. Lenient parsing turns a
typo into a different amount (`"010"`, `" 10"`, `"1e3"`). A PHP `int` ledger
narrowed to `u32` can wrap. Each of these would send core a charge the caller
did not mean.

**Defences.**

- Amounts are strings everywhere. `charge_params::parse_amount` accepts only
  the canonical decimal form — ASCII digits, no sign, no whitespace, no
  leading zero — and rejects anything else, or anything past `i128::MAX`,
  with `\InvalidArgumentException`. It never normalises.
- Ledger numbers go through `parse_ledger`, which rejects anything outside
  `u32` instead of wrapping.
- Addresses are parsed by the same `stellar-xdr` strkey parser core's types
  come from, so this layer cannot accept an address core would read
  differently.
- The network passphrase is a required argument of every function that signs
  or verifies, and an empty one is rejected. There is no default network.

**Tested.** `ChargeParamsTest` (non-canonical and out-of-range amounts,
ledgers), `SpendingPolicyTest` (limits past `PHP_INT_MAX`), and the
empty-passphrase tests in `SignEntryTest` and `VerifyEntryTest`.

## 6. Hostile input to the decoders

**Threat.** `SignedEntry::fromXdr` and `verifyTransferEffects` decode XDR
that an attacker wrote. A length prefix claiming gigabytes, or deep nesting,
could exhaust memory inside Rust — where PHP's `memory_limit` does not apply,
because Rust allocates with the system allocator, not the Zend one.

**Defences.** `fromXdr` decodes with `Limits::len(input length)`, so the
decoder refuses to read more than the input actually contains. Decode
failures are `XdrEncodingFailedException`, not a panic. Event decoding in
`verifyTransferEffects` is core's, under core's limits.

**Not defended, by design.** `fromXdr` accepts anything that decodes,
including an entry with no signature at all; only `verifyEntry` proves
anything (SECURITY.md, "Things that are not bugs"). Whether it should use
core's stricter `try_from_xdr` is open in #58. Memory that Rust allocates is
not counted against PHP's `memory_limit`, so process-level limits (container
memory, FPM `pm.max_children`) are the backstop against a very large input
the caller chose to accept.

## 7. Test-only code in a shipped binary

**Threat.** `Sorocharge\Internal\trigger_panic` and `throw_core_error` exist
so the suite can reach failure paths. In production they would let any PHP
code fabricate a `SorochargeException` of any class, or deliberately panic
the extension.

**Defences.** `src/test_hooks.rs` is compiled only with the `test-hooks`
Cargo feature. The release workflow builds without it, checks that
`Sorocharge\Internal\trigger_panic` does not exist in each binary before
upload, and runs the suite against that binary with the `needs-test-hooks`
group excluded. `tests/bootstrap.php` refuses to run the full suite against a
build *without* the hooks, so a missing hook fails loudly rather than
skipping.

## 8. Loading the wrong binary

**Threat.** PHP keeps the first module of a given name and only warns about
a second. A developer or CI job with the extension in `php.ini` and a
freshly-built copy passed with `-d extension=` silently tests the old one.

**Defences.** `scripts/test.sh` refuses to run if `sorocharge` is already
loaded from `php.ini`. Release binaries ship with `SHA256SUMS`, and building
from source with `scripts/install.sh` needs no trust in the release pipeline
at all (SECURITY.md, "Verifying what you run").

## 9. Supply chain and malicious contributors

**Threat.** An attacker who can open a pull request, or compromises a
contributor's account or toolchain, tries to land code that steals keys or
funds from whoever embeds this extension. This is observed, not hypothetical:
the PolinRider campaign targeted a sibling Stellar repository by appending
obfuscated payloads to readable files. A native extension is an attractive
target because its code runs inside every PHP worker that loads it.

**Defences.**

- `scripts/malware_scan.py` runs on every pull request as the required
  `malware-scan` check: known indicators from `security/malware_iocs.json`,
  plus generic heuristics for process spawning and dynamic code execution,
  long encoded blobs, minified lines appended to readable files, and
  exfiltration-shaped network references. A pre-vetted exception (the child
  process in `SignEntryTest`, above) lives in `security/scan_allowlist.json`.
- Any change to the scanner or its data files fails the scan outright, so a
  pull request cannot loosen the gate that judges it.
- ClamAV runs in the same job. Its install is retried and fails the job if it
  never succeeds; only the signature *update* is best-effort.
- Merging requires a maintainer's approval of the pull request's latest
  commit, applied by `scripts/merge_gate.py` running from `main`, never from
  the pull request ([docs/merge-gate.md](docs/merge-gate.md)). A pull request
  that changes `.github/workflows/` is never merged automatically.
- Dependencies are pinned: `ext-php-rs` and `stellar-xdr` to exact versions,
  core to an exact commit or tag, with `Cargo.lock` committed; the
  `core-parity` checks resolve dependencies with `--locked`.
- Signing and XDR logic exist only in core. A contributor cannot add a second,
  unaudited signing path here without it being out of scope on its face
  (CONTRIBUTING.md).

**Not defended.** A compromise of core itself, of `ext-php-rs`, of
`stellar-xdr`, or of a maintainer account. The scanner is heuristic: it
raises the cost of hiding a payload, it does not prove there is none.

## Known gaps

| Gap | Tracked |
|---|---|
| Core is pinned to a commit, not a tag, until core publishes `v0.2.0`. No release may be cut in the meantime. | #59 |
| `fromXdr` uses core's permissive decoder. | #58 |
| Native objects: refusing dynamic properties, cloning and serialization. | #69, #70 |
| The macOS build and suite do not block a merge, because runners are often unavailable. | #61 |
| Windows is not supported or tested. | #8 |

## Related

- [sorocharge-core's THREAT_MODEL.md](https://github.com/sorocharge/sorocharge-core/blob/main/THREAT_MODEL.md)
  — the signing-engine threats this document deliberately does not repeat.
- [docs/threat-model.md](docs/threat-model.md) — what each verification check
  does and does not prove, for the caller.
- [SECURITY.md](SECURITY.md) — how to report a vulnerability, and what is
  deliberate rather than a bug.
