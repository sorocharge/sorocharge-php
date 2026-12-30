//! `Sorocharge\SpendingPolicy`: core's payer-side spending limits.
//!
//! A payer (an AI agent, a wallet backend) checks a charge against its policy
//! *before* signing, so a 402 challenge asking for more than it agreed to pay,
//! in an asset it does not hold, or to a recipient it does not know, is
//! refused without the key ever being used. The rules and the check are
//! core's; this class only carries them across.

// Parameter names are PHP's: they are what callers use as named arguments.
#![allow(non_snake_case)]

use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use sorocharge_signer::PolicyViolation;

use crate::charge_params::{parse_address, parse_amount, parse_contract_address, ChargeParams};
use crate::errors::{guard, invalid_argument, BindResult, Failure};

/// An immutable set of spending rules. Each `allow*` call returns a new
/// policy, so a policy shared between requests can never be widened by one
/// of them.
#[php_class]
#[php(name = "Sorocharge\\SpendingPolicy")]
#[php(flags = ClassFlags::Final)]
pub struct SpendingPolicy {
    inner: sorocharge_signer::SpendingPolicy,
}

#[php_impl]
impl SpendingPolicy {
    /// A policy that allows nothing until assets are added with `allowAsset`.
    /// Recipients are unrestricted until `allowRecipient` is first called.
    pub fn deny_all() -> Self {
        Self {
            inner: sorocharge_signer::SpendingPolicy::deny_all(),
        }
    }

    /// A policy that allows any asset, amount and recipient. Only for tests
    /// and for callers that enforce limits somewhere else.
    pub fn permissive() -> Self {
        Self {
            inner: sorocharge_signer::SpendingPolicy::permissive(),
        }
    }

    /// Returns a copy that also allows payments in `$assetContract` (`C...`) of
    /// at most `$maxPerPayment` base units each, as a decimal string.
    ///
    /// @throws InvalidAddressException for an asset that is not a valid strkey.
    /// @throws \InvalidArgumentException for an asset that is not a contract
    ///     address, or a malformed or non-positive amount.
    pub fn allow_asset(&self, assetContract: &str, maxPerPayment: &str) -> BindResult<Self> {
        guard(|| {
            let asset = parse_contract_address("assetContract", assetContract)?;
            let max = parse_amount(maxPerPayment)?;
            if max == 0 {
                return Err(invalid_argument(
                    "maxPerPayment must be positive; leave the asset out to allow none of it",
                ));
            }
            Ok(Self {
                inner: self.inner.clone().allow_asset(asset, max),
            })
        })
    }

    /// Returns a copy that also allows payments to `$recipient`. The first
    /// call turns the recipient list on: from then on, only listed recipients
    /// pass.
    ///
    /// @throws InvalidAddressException
    pub fn allow_recipient(&self, recipient: &str) -> BindResult<Self> {
        guard(|| {
            let recipient = parse_address(recipient)?;
            Ok(Self {
                inner: self.inner.clone().allow_recipient(recipient),
            })
        })
    }

    /// Returns normally if `$params` is within this policy, and throws
    /// `PolicyViolationException` naming the first rule it breaks otherwise.
    /// Call it before `Sorocharge::signEntry`.
    ///
    /// @throws PolicyViolationException
    pub fn check(&self, params: &ChargeParams) -> BindResult<()> {
        guard(|| self.inner.check(&params.inner).map_err(violation))
    }
}

fn violation(err: PolicyViolation) -> Failure {
    Failure::named("Sorocharge\\PolicyViolationException", err.to_string())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.class::<SpendingPolicy>()
}
