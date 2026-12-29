//! Verification: the native functions behind `Sorocharge::verifyEntry` and
//! `Sorocharge::verifyDelegatedThreshold`, and the `Sorocharge\VerifiedCharge`
//! result.

use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use ext_php_rs::types::ZendHashTable;
use sorocharge_signer::{Address, CredentialKind};

use crate::charge_params::{parse_address, parse_ledger, ChargeParams};
use crate::errors::{guard, internal_error, invalid_argument, to_php, BindResult};
use crate::signer::SignedEntry;

/// What `Sorocharge::verifyEntry` checked, read from the entry it verified.
///
/// Returned only by a verification that passed, so a facilitator can record
/// the nonce, expiry and payer it actually checked instead of decoding the
/// same XDR a second time and risking a parse that disagrees with the first.
/// PHP cannot construct one.
#[php_class]
#[php(name = "Sorocharge\\VerifiedCharge")]
#[php(flags = ClassFlags::Final.union(ClassFlags::NoDynamicProperties))]
pub struct VerifiedCharge {
    payer: String,
    nonce: i64,
    signature_expiration_ledger: u32,
    credential_kind: &'static str,
    delegates: Vec<String>,
}

#[php_impl]
impl VerifiedCharge {
    /// The authorizing address. It matched the expected payer and the
    /// transfer's `from`.
    #[php(getter)]
    pub fn get_payer(&self) -> String {
        self.payer.clone()
    }

    /// The credential's anti-replay nonce, as bound into the signed preimage.
    /// A facilitator that accepts the same (payer, nonce) pair twice is
    /// accepting a replay, so record it.
    #[php(getter)]
    pub fn get_nonce(&self) -> i64 {
        self.nonce
    }

    /// The ledger at which the entry's signature expires, as bound into the
    /// signed preimage.
    #[php(getter)]
    pub fn get_signature_expiration_ledger(&self) -> i64 {
        i64::from(self.signature_expiration_ledger)
    }

    /// `'legacy'`, `'v2'` or `'delegated'`, the same names
    /// `Sorocharge::buildChargeEntry` takes.
    #[php(getter)]
    pub fn get_credential_kind(&self) -> String {
        self.credential_kind.to_string()
    }

    /// For a delegated entry, the delegate addresses its credential lists, in
    /// order; an empty list for every other kind.
    #[php(getter)]
    pub fn get_delegates(&self) -> Vec<String> {
        self.delegates.clone()
    }
}

impl VerifiedCharge {
    fn from_core(verified: sorocharge_signer::VerifiedCharge) -> BindResult<Self> {
        let (credential_kind, delegates) = match verified.credential_kind {
            CredentialKind::Legacy => ("legacy", Vec::new()),
            CredentialKind::AddressV2 => ("v2", Vec::new()),
            CredentialKind::Delegated { signers } => (
                "delegated",
                signers.iter().map(ToString::to_string).collect(),
            ),
            // `CredentialKind` is `#[non_exhaustive]`. A shape a later core
            // adds is reported as a bug here, never mislabelled as one of the
            // three above.
            _ => {
                return Err(internal_error(
                    "verify_entry returned a credential kind this binding does not know",
                ))
            }
        };
        Ok(Self {
            payer: verified.payer.to_string(),
            nonce: verified.nonce,
            signature_expiration_ledger: verified.signature_expiration_ledger,
            credential_kind,
            delegates,
        })
    }
}

fn require_passphrase(network_passphrase: &str) -> BindResult<()> {
    if network_passphrase.is_empty() {
        return Err(invalid_argument("networkPassphrase must not be empty"));
    }
    Ok(())
}

/// Native implementation of `Sorocharge::verifyEntry`: returns what was
/// checked only if every one of core's checks passes, otherwise throws the
/// exception for the first one that fails.
#[php_function]
#[php(name = "Sorocharge\\Native\\verify_entry")]
pub fn verify_entry(
    entry: &SignedEntry,
    expected: &ChargeParams,
    current_ledger: i64,
    network_passphrase: &str,
) -> BindResult<VerifiedCharge> {
    guard(|| {
        require_passphrase(network_passphrase)?;
        let current_ledger = parse_ledger("currentLedger", current_ledger)?;
        let verified = sorocharge_signer::verify_entry(
            &entry.inner,
            &expected.inner,
            current_ledger,
            network_passphrase,
        )
        .map_err(to_php)?;
        VerifiedCharge::from_core(verified)
    })
}

/// Native implementation of `Sorocharge::verifyDelegatedThreshold`.
///
/// `$signerWeights` maps each delegate's `G...` address to its integer
/// weight. Each weight must fit `u32`, and so must their sum: core adds the
/// weights of the valid signatures in `u32` (sorocharge-core#464), so a
/// weight table that could overflow is refused here before core sees it.
#[php_function]
#[php(name = "Sorocharge\\Native\\verify_delegated_threshold")]
pub fn verify_delegated_threshold(
    entry: &SignedEntry,
    expected: &ChargeParams,
    current_ledger: i64,
    network_passphrase: &str,
    signer_weights: &ZendHashTable,
    threshold: i64,
) -> BindResult<()> {
    guard(|| {
        require_passphrase(network_passphrase)?;
        let current_ledger = parse_ledger("currentLedger", current_ledger)?;
        let threshold = u32::try_from(threshold)
            .ok()
            .filter(|t| *t > 0)
            .ok_or_else(|| invalid_argument("threshold must be between 1 and 4294967295"))?;
        let weights = parse_weights(signer_weights)?;
        sorocharge_signer::verify_delegated_threshold(
            &entry.inner,
            &expected.inner,
            current_ledger,
            network_passphrase,
            &weights,
            threshold,
        )
        .map_err(to_php)
    })
}

fn parse_weights(table: &ZendHashTable) -> BindResult<Vec<(Address, u32)>> {
    if table.is_empty() {
        return Err(invalid_argument(
            "signerWeights must name at least one delegate",
        ));
    }
    let mut weights = Vec::with_capacity(table.len());
    let mut total: u64 = 0;
    for (key, value) in table {
        // PHP turns a numeric-string key into an integer key, and a list has
        // only integer keys: neither is a delegate address.
        let ext_php_rs::types::ArrayKey::String(address) = key else {
            return Err(invalid_argument(
                "signerWeights must map delegate addresses (strings) to weights",
            ));
        };
        let weight = value
            .long()
            .and_then(|w| u32::try_from(w).ok())
            .ok_or_else(|| {
                invalid_argument(format!(
                    "the weight for {address} must be an integer between 0 and 4294967295"
                ))
            })?;
        total += u64::from(weight);
        weights.push((parse_address(&address)?, weight));
    }
    if total > u64::from(u32::MAX) {
        return Err(invalid_argument(
            "the weights in signerWeights must add up to at most 4294967295",
        ));
    }
    Ok(weights)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .class::<VerifiedCharge>()
        .function(wrap_function!(verify_entry))
        .function(wrap_function!(verify_delegated_threshold))
}
