//! Network identifiers: the native functions behind
//! `Sorocharge::caip2ForPassphrase` and `Sorocharge::networkIdHash`.
//!
//! x402 and MPP name a Stellar network by its CAIP-2 id (`stellar:testnet`),
//! while signing binds an entry to the network passphrase. Both mappings come
//! from core, so a PHP server reading a 402 challenge and the engine signing
//! the entry can never disagree about which network is meant.

use ext_php_rs::prelude::*;

use crate::errors::{guard, to_php, BindResult};

/// Native implementation of `Sorocharge::caip2ForPassphrase`.
#[php_function]
#[php(name = "Sorocharge\\Native\\caip2_for_passphrase")]
pub fn caip2_for_passphrase(network_passphrase: &str) -> BindResult<String> {
    guard(|| {
        sorocharge_signer::caip2_for_passphrase(network_passphrase)
            .map(str::to_owned)
            .map_err(to_php)
    })
}

/// Native implementation of `Sorocharge::networkIdHash`: the raw 32-byte
/// SHA-256 of the passphrase, which is Stellar's `network_id`.
#[php_function]
#[php(name = "Sorocharge\\Native\\network_id_hash")]
pub fn network_id_hash(network_passphrase: &str) -> BindResult<ext_php_rs::binary::Binary<u8>> {
    guard(|| {
        Ok(ext_php_rs::binary::Binary::from(
            sorocharge_signer::network_id_hash(network_passphrase).to_vec(),
        ))
    })
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(caip2_for_passphrase))
        .function(wrap_function!(network_id_hash))
}
