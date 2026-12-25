//! How a Rust failure becomes a PHP exception.
//!
//! The exception classes themselves are plain PHP, in `php/src/`, so callers
//! can construct, extend, and mock them like any other exception (classes a
//! native extension registers cannot be instantiated from PHP). This module
//! only decides *which* class: [`to_php`] maps every `SorochargeError`
//! variant to its own subclass, and [`guard`] turns a caught panic into
//! `InternalErrorException` so no unwind ever reaches the Zend engine.
//!
//! A binding returns a [`Failure`], which names the class but does not look
//! it up. ext-php-rs converts it into a `PhpException` after the binding has
//! returned, so the lookup (which may run the Composer autoloader) never
//! executes while this crate's own Rust values are still on the stack.

use std::any::Any;
use std::panic::{catch_unwind, AssertUnwindSafe};

use ext_php_rs::exception::PhpException;
use ext_php_rs::zend::{ce, ClassEntry, ExecutorGlobals};
use sorocharge_signer::SorochargeError;

/// The result type every binding returns.
pub type BindResult<T> = Result<T, Failure>;

/// A failure on its way to PHP: the exception class to throw, and its message.
#[derive(Debug)]
pub struct Failure {
    class: &'static str,
    message: String,
}

impl Failure {
    /// A failure surfacing as the named PHP exception class, for errors that
    /// are not a `SorochargeError` (a spending-policy violation).
    pub fn named(class: &'static str, message: impl Into<String>) -> Self {
        Self::new(class, message)
    }

    fn new(class: &'static str, message: impl Into<String>) -> Self {
        Self {
            class,
            message: message.into(),
        }
    }
}

impl From<Failure> for PhpException {
    fn from(failure: Failure) -> Self {
        // An exception the PHP signing closure threw is still pending. It
        // propagates unchanged, and throwing over it is a no-op, so skip the
        // lookup rather than run an autoloader with an exception in flight.
        if ExecutorGlobals::pending_exception_class().is_some() {
            return PhpException::from_message(failure.message);
        }
        match ClassEntry::try_find(failure.class) {
            Some(class) if class.instance_of(ce::throwable()) => {
                PhpException::new(failure.message, 0, class)
            }
            _ => PhpException::new(
                format!(
                    "{} (and the exception class {} could not be loaded: install the \
                     sorocharge/sorocharge Composer package and include its autoloader)",
                    failure.message, failure.class
                ),
                0,
                ce::error(),
            ),
        }
    }
}

/// Maps a core error to its exception class. Every variant core 0.2.0 defines
/// has its own subclass; see the note on the last arm for later variants.
pub fn to_php(err: SorochargeError) -> Failure {
    let class = match &err {
        SorochargeError::InvalidAddress { .. } => "Sorocharge\\InvalidAddressException",
        SorochargeError::UnsupportedCredentialType => {
            "Sorocharge\\UnsupportedCredentialTypeException"
        }
        SorochargeError::EmptyDelegateSigners => "Sorocharge\\EmptyDelegateSignersException",
        SorochargeError::DuplicateDelegateSigner => "Sorocharge\\DuplicateDelegateSignerException",
        SorochargeError::ExpiredEntry { .. } => "Sorocharge\\ExpiredEntryException",
        SorochargeError::ExpirationExceedsAllowance { .. } => {
            "Sorocharge\\ExpirationExceedsAllowanceException"
        }
        SorochargeError::UnexpectedInvocationShape => {
            "Sorocharge\\UnexpectedInvocationShapeException"
        }
        SorochargeError::AssetMismatch => "Sorocharge\\AssetMismatchException",
        SorochargeError::PayerMismatch => "Sorocharge\\PayerMismatchException",
        SorochargeError::AmountMismatch => "Sorocharge\\AmountMismatchException",
        SorochargeError::RecipientMismatch => "Sorocharge\\RecipientMismatchException",
        SorochargeError::InvalidSignature => "Sorocharge\\InvalidSignatureException",
        SorochargeError::NoMatchingCredentialNode => {
            "Sorocharge\\NoMatchingCredentialNodeException"
        }
        // Raised only by verify_transfer_effects.
        SorochargeError::SimulationEventsMalformed { .. } => {
            "Sorocharge\\SimulationEventsMalformedException"
        }
        SorochargeError::UnexpectedBalanceChange { .. } => {
            "Sorocharge\\UnexpectedBalanceChangeException"
        }
        SorochargeError::ExpectedTransferMissing => "Sorocharge\\ExpectedTransferMissingException",
        SorochargeError::SigningFailed { .. } => "Sorocharge\\SigningFailedException",
        SorochargeError::XdrEncodingFailed { .. } => "Sorocharge\\XdrEncodingFailedException",
        SorochargeError::UnsupportedSignerAddress { .. } => {
            "Sorocharge\\UnsupportedSignerAddressException"
        }
        SorochargeError::NonceGenerationFailed { .. } => {
            "Sorocharge\\NonceGenerationFailedException"
        }
        SorochargeError::AmountNonPositive => "Sorocharge\\AmountNonPositiveException",
        SorochargeError::UnsupportedNetwork { .. } => "Sorocharge\\UnsupportedNetworkException",
        // `SorochargeError` is `#[non_exhaustive]` in core since 0.2.0, so the
        // compiler can no longer prove every variant is listed above. A
        // variant added in a later core falls back to the base class rather
        // than failing to build; `scripts/check_error_mapping.py` (run in CI)
        // fails if the pinned core has a variant that is not mapped here.
        _ => "Sorocharge\\SorochargeException",
    };
    Failure::new(class, err.to_string())
}

/// SPL's `\InvalidArgumentException`, for input this layer rejects before
/// reaching `sorocharge-core`: a malformed amount, an out-of-range ledger, an
/// unknown credential kind, or delegates where none are allowed. That is a
/// caller's programming error, not a payment-check failure, so it stays
/// outside the `SorochargeException` hierarchy.
pub fn invalid_argument(message: impl Into<String>) -> Failure {
    Failure::new("InvalidArgumentException", message)
}

/// `InternalErrorException`, for a failure that is a bug in this extension or
/// the engine, never a property of the caller's input.
pub fn internal_error(detail: &str) -> Failure {
    Failure::new(
        "Sorocharge\\InternalErrorException",
        format!("internal error: {detail}"),
    )
}

/// Runs a binding body, converting a panic into `InternalErrorException`.
///
/// ext-php-rs 0.16 already stops panics at the handler boundary, but turns
/// them into a bare `\Error` that `catch (SorochargeException)` misses. Every
/// exported function wraps its body in this so the panic surfaces inside the
/// documented hierarchy; the ext-php-rs handler remains a second line.
pub fn guard<T>(body: impl FnOnce() -> BindResult<T>) -> BindResult<T> {
    catch_unwind(AssertUnwindSafe(body)).unwrap_or_else(|payload| {
        Err(internal_error(&format!(
            "Rust panic: {}",
            panic_message(payload.as_ref())
        )))
    })
}

fn panic_message(payload: &(dyn Any + Send)) -> &str {
    payload
        .downcast_ref::<&str>()
        .copied()
        .or_else(|| payload.downcast_ref::<String>().map(String::as_str))
        .unwrap_or("non-string panic payload")
}

#[cfg(test)]
impl Failure {
    /// The PHP class this failure will be thrown as.
    pub(crate) fn class(&self) -> &'static str {
        self.class
    }

    /// The exception message.
    pub(crate) fn message(&self) -> &str {
        &self.message
    }
}

/// Pure-Rust checks of the error mapping, with no PHP runtime. The PHPUnit
/// suite proves the same mapping end to end through `throw_core_error`; these
/// fail faster and name the variant, and the file checks catch a class string
/// in `to_php` that has no matching class in `php/src/`.
#[cfg(test)]
mod tests {
    use std::collections::HashSet;
    use std::path::PathBuf;

    use super::*;

    /// Every `SorochargeError` variant of the pinned core. When the core pin
    /// moves and adds a variant, add it here as well as in `to_php`:
    /// `every_exception_class_in_php_src_is_reachable` fails until you do.
    fn all_variants() -> Vec<SorochargeError> {
        let s = || "detail".to_string();
        vec![
            SorochargeError::InvalidAddress { strkey: s() },
            SorochargeError::UnsupportedCredentialType,
            SorochargeError::EmptyDelegateSigners,
            SorochargeError::DuplicateDelegateSigner,
            SorochargeError::ExpiredEntry {
                valid_until_ledger: 1,
                current_ledger: 2,
            },
            SorochargeError::ExpirationExceedsAllowance {
                signature_expiration_ledger: 3,
                allowed_until_ledger: 2,
            },
            SorochargeError::UnexpectedInvocationShape,
            SorochargeError::AssetMismatch,
            SorochargeError::PayerMismatch,
            SorochargeError::AmountMismatch,
            SorochargeError::RecipientMismatch,
            SorochargeError::InvalidSignature,
            SorochargeError::NoMatchingCredentialNode,
            SorochargeError::SimulationEventsMalformed { reason: s() },
            SorochargeError::UnexpectedBalanceChange { reason: s() },
            SorochargeError::ExpectedTransferMissing,
            SorochargeError::SigningFailed { reason: s() },
            SorochargeError::UnsupportedSignerAddress { address: s() },
            SorochargeError::XdrEncodingFailed { reason: s() },
            SorochargeError::NonceGenerationFailed { reason: s() },
            SorochargeError::AmountNonPositive,
            SorochargeError::UnsupportedNetwork { network: s() },
        ]
    }

    /// `InvalidAddress { strkey: .. }` -> `InvalidAddress`.
    fn variant_name(err: &SorochargeError) -> String {
        format!("{err:?}")
            .split(|c: char| !c.is_ascii_alphanumeric())
            .next()
            .unwrap_or_default()
            .to_string()
    }

    fn php_src(short_name: &str) -> PathBuf {
        PathBuf::from(env!("CARGO_MANIFEST_DIR"))
            .join("php/src")
            .join(format!("{short_name}.php"))
    }

    fn short_name(class: &str) -> &str {
        class
            .strip_prefix("Sorocharge\\")
            .unwrap_or_else(|| panic!("{class} is outside the Sorocharge namespace"))
    }

    #[test]
    fn each_variant_maps_to_the_class_named_after_it() {
        for err in all_variants() {
            let expected = format!("Sorocharge\\{}Exception", variant_name(&err));
            assert_eq!(to_php(err.clone()).class(), expected, "{err:?}");
        }
    }

    #[test]
    fn no_two_variants_share_a_class() {
        let mut seen = HashSet::new();
        for err in all_variants() {
            let class = to_php(err.clone()).class();
            assert!(
                seen.insert(class),
                "{class} is mapped twice (again by {err:?})"
            );
        }
    }

    #[test]
    fn the_message_is_cores_display_text_unchanged() {
        for err in all_variants() {
            assert_eq!(to_php(err.clone()).message(), err.to_string(), "{err:?}");
        }
    }

    #[test]
    fn values_a_variant_carries_reach_the_message() {
        let expired = to_php(SorochargeError::ExpiredEntry {
            valid_until_ledger: 4_294_967_295,
            current_ledger: 7,
        });
        assert!(expired.message().contains("4294967295"));
        assert!(expired.message().contains('7'));

        let address = "GNOTAVALIDSTRKEY";
        let invalid = to_php(SorochargeError::InvalidAddress {
            strkey: address.to_string(),
        });
        assert!(invalid.message().contains(address));
    }

    #[test]
    fn each_mapped_class_exists_in_php_src_as_a_final_subclass() {
        for err in all_variants() {
            let class = to_php(err.clone()).class();
            let short = short_name(class);
            let path = php_src(short);
            let source = std::fs::read_to_string(&path)
                .unwrap_or_else(|e| panic!("{class}: cannot read {}: {e}", path.display()));
            assert!(
                source.contains("namespace Sorocharge;"),
                "{} is not in the Sorocharge namespace",
                path.display()
            );
            assert!(
                source.contains(&format!("final class {short} extends SorochargeException")),
                "{} does not declare final class {short} extends SorochargeException",
                path.display()
            );
        }
    }

    #[test]
    fn every_exception_class_in_php_src_is_reachable() {
        // Thrown by something other than `to_php`, or never thrown at all.
        let not_from_to_php = [
            "SorochargeException",      // abstract base
            "InternalErrorException",   // guard() and internal_error()
            "PolicyViolationException", // policy.rs, via Failure::named
        ];
        let mapped: HashSet<String> = all_variants()
            .into_iter()
            .map(|err| short_name(to_php(err).class()).to_string())
            .collect();
        let dir = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("php/src");
        for entry in std::fs::read_dir(&dir).expect("php/src is readable") {
            let name = entry.expect("dir entry").file_name();
            let name = name.to_string_lossy();
            let Some(class) = name.strip_suffix(".php") else {
                continue;
            };
            if !class.ends_with("Exception") || not_from_to_php.contains(&class) {
                continue;
            }
            assert!(
                mapped.contains(class),
                "php/src/{name} is not produced by any variant in all_variants(); \
                 map its variant in to_php and list it in all_variants"
            );
        }
    }

    #[test]
    fn invalid_argument_is_spl_and_outside_the_hierarchy() {
        let failure = invalid_argument("bad amount");
        assert_eq!(failure.class(), "InvalidArgumentException");
        assert_eq!(failure.message(), "bad amount");
    }

    #[test]
    fn internal_error_is_internal_error_exception() {
        let failure = internal_error("oops");
        assert_eq!(failure.class(), "Sorocharge\\InternalErrorException");
        assert_eq!(failure.message(), "internal error: oops");
    }

    #[test]
    fn named_keeps_class_and_message() {
        let failure = Failure::named("Sorocharge\\PolicyViolationException", "over cap");
        assert_eq!(failure.class(), "Sorocharge\\PolicyViolationException");
        assert_eq!(failure.message(), "over cap");
    }

    #[test]
    fn guard_passes_ok_through() {
        assert_eq!(guard(|| Ok(42)).expect("ok"), 42);
    }

    #[test]
    fn guard_passes_an_error_through_unchanged() {
        let failure =
            guard::<()>(|| Err(to_php(SorochargeError::AmountMismatch))).expect_err("err");
        assert_eq!(failure.class(), "Sorocharge\\AmountMismatchException");
        assert_eq!(
            failure.message(),
            SorochargeError::AmountMismatch.to_string()
        );
    }

    #[test]
    fn guard_turns_a_str_panic_into_internal_error() {
        let failure = guard::<()>(|| panic!("boom")).expect_err("panic caught");
        assert_eq!(failure.class(), "Sorocharge\\InternalErrorException");
        assert_eq!(failure.message(), "internal error: Rust panic: boom");
    }

    #[test]
    fn guard_turns_a_formatted_panic_into_internal_error() {
        let n = 3;
        let failure = guard::<()>(|| panic!("boom {n}")).expect_err("panic caught");
        assert_eq!(failure.class(), "Sorocharge\\InternalErrorException");
        assert_eq!(failure.message(), "internal error: Rust panic: boom 3");
    }

    #[test]
    fn guard_turns_a_non_string_panic_into_internal_error() {
        let failure = guard::<()>(|| std::panic::panic_any(7_u8)).expect_err("panic caught");
        assert_eq!(failure.class(), "Sorocharge\\InternalErrorException");
        assert_eq!(
            failure.message(),
            "internal error: Rust panic: non-string panic payload"
        );
    }
}
