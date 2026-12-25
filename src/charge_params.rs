//! `Sorocharge\ChargeParams`: the PHP face of `sorocharge_signer::ChargeParams`.

// The constructor's parameter names are PHP's named-argument API
// (`new ChargeParams(amount: '1', ...)`), and ext-php-rs takes them verbatim
// from Rust. The macro re-emits them outside any narrower `allow` scope.
#![allow(non_snake_case)]

use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use sorocharge_signer::{Address, SorochargeError};
use stellar_xdr::ScAddress;

use crate::errors::{guard, invalid_argument, to_php, BindResult};

/// One SEP-41 transfer to build, sign, or verify an authorization entry for.
///
/// Immutable once constructed: every field is validated in the constructor
/// and exposed through read-only properties.
#[php_class]
#[php(name = "Sorocharge\\ChargeParams")]
#[php(flags = ClassFlags::Final)]
pub struct ChargeParams {
    pub(crate) inner: sorocharge_signer::ChargeParams,
}

#[php_impl]
impl ChargeParams {
    /// @param string $assetContract SEP-41 token contract address (`C...`).
    /// @param string $amount Transfer amount in the asset's base units, as a
    ///     canonical non-negative decimal integer string (e.g. `"10000000"`).
    ///     A string, never an `int`, because base-unit amounts can exceed
    ///     PHP's 64-bit integer range.
    /// @param string $payer Address authorizing the transfer (`G...` or `C...`).
    /// @param string $recipient Address receiving the transfer.
    /// @param int $validUntilLedger Last ledger sequence the authorization is
    ///     valid for (0 to 4294967295).
    /// @throws \InvalidArgumentException for a malformed amount or ledger, or
    ///     an asset that is not a contract address.
    /// @throws InvalidAddressException for an address that is not a valid strkey.
    pub fn __construct(
        assetContract: &str,
        amount: &str,
        payer: &str,
        recipient: &str,
        validUntilLedger: i64,
    ) -> BindResult<Self> {
        guard(|| {
            let asset_contract = parse_address(assetContract)?;
            if !matches!(asset_contract, ScAddress::Contract(_)) {
                return Err(invalid_argument(
                    "assetContract must be a contract address (C...)",
                ));
            }
            Ok(Self {
                inner: sorocharge_signer::ChargeParams {
                    asset_contract,
                    amount: parse_amount(amount)?,
                    payer: parse_address(payer)?,
                    recipient: parse_address(recipient)?,
                    valid_until_ledger: parse_ledger("validUntilLedger", validUntilLedger)?,
                },
            })
        })
    }

    /// The SEP-41 token contract address (`C...`).
    #[php(getter)]
    pub fn get_asset_contract(&self) -> String {
        self.inner.asset_contract.to_string()
    }

    /// The amount in base units, as a decimal string.
    #[php(getter)]
    pub fn get_amount(&self) -> String {
        self.inner.amount.to_string()
    }

    /// The address authorizing the transfer.
    #[php(getter)]
    pub fn get_payer(&self) -> String {
        self.inner.payer.to_string()
    }

    /// The address receiving the transfer.
    #[php(getter)]
    pub fn get_recipient(&self) -> String {
        self.inner.recipient.to_string()
    }

    /// The last ledger sequence the authorization is valid for.
    #[php(getter)]
    pub fn get_valid_until_ledger(&self) -> i64 {
        i64::from(self.inner.valid_until_ledger)
    }
}

/// Decodes a strkey with the same `stellar-xdr` parser core's types come from,
/// reporting failure as core's own `InvalidAddress` variant.
pub(crate) fn parse_address(strkey: &str) -> BindResult<Address> {
    strkey.parse::<ScAddress>().map_err(|_| {
        to_php(SorochargeError::InvalidAddress {
            strkey: strkey.to_string(),
        })
    })
}

/// Accepts only the canonical decimal form of a non-negative `i128`: ASCII
/// digits, no sign, no whitespace, no leading zeros. Rejecting rather than
/// normalizing (`" 10"`, `"+10"`, `"010"`, `"1e3"`, `"10.0"`) keeps a typo in
/// an amount from being silently reinterpreted as a different amount.
pub(crate) fn parse_amount(amount: &str) -> BindResult<i128> {
    let canonical = !amount.is_empty()
        && amount.bytes().all(|b| b.is_ascii_digit())
        && (amount == "0" || !amount.starts_with('0'));
    if !canonical {
        return Err(invalid_argument(format!(
            "amount must be a non-negative integer string without sign, \
             whitespace, or leading zeros; got {amount:?}"
        )));
    }
    amount
        .parse::<i128>()
        .map_err(|_| invalid_argument(format!("amount {amount} exceeds the i128 range")))
}

/// Narrows a PHP `int` to a ledger sequence number, rejecting anything
/// outside `u32` instead of wrapping.
pub(crate) fn parse_ledger(name: &str, ledger: i64) -> BindResult<u32> {
    u32::try_from(ledger).map_err(|_| {
        invalid_argument(format!(
            "{name} must be between 0 and {}, got {ledger}",
            u32::MAX
        ))
    })
}

/// Pure-Rust checks of the boundary conversions, with no PHP runtime.
#[cfg(test)]
mod tests {
    use super::*;
    use crate::errors::Failure;

    const ACCOUNT: &str = "GA2LJWIEGFLMW3OPBPVQUKKJW5KZZFANFPFW3PUMKOU3GATY4OTUMEE4";
    const OTHER_ACCOUNT: &str = "GAGVZMODPYFTULIVSY3RGFADIC5LF4LLSN37N4MFWGNZ57TYBXL2LQQX";
    const CONTRACT: &str = "CBM44TNMCPYIFJO4PSMDZA7IXKJRRNHA6EOWNWI3X4V47DDC7WQXXD3E";

    fn rejected<T>(result: BindResult<T>) -> Failure {
        match result {
            Ok(_) => panic!("must be rejected"),
            Err(failure) => failure,
        }
    }

    fn rejected_as_invalid_argument<T>(result: BindResult<T>) -> String {
        let failure = rejected(result);
        assert_eq!(failure.class(), "InvalidArgumentException");
        failure.message().to_string()
    }

    #[test]
    fn amount_accepts_canonical_integers() {
        for (input, value) in [
            ("0", 0_i128),
            ("1", 1),
            ("10", 10),
            ("10000000", 10_000_000),
            ("9223372036854775807", i128::from(i64::MAX)),
            // Past PHP_INT_MAX: the reason amounts are strings at all.
            ("9223372036854775808", i128::from(i64::MAX) + 1),
            ("18446744073709551616", 1_i128 << 64),
        ] {
            assert_eq!(parse_amount(input).expect(input), value, "{input}");
        }
    }

    #[test]
    fn amount_accepts_i128_max_exactly() {
        let max = i128::MAX.to_string();
        assert_eq!(parse_amount(&max).expect("i128::MAX"), i128::MAX);
    }

    #[test]
    fn amount_one_past_i128_max_is_rejected_not_wrapped() {
        // i128::MAX + 1 = 2^127; it must not parse as i128::MIN or saturate.
        let message =
            rejected_as_invalid_argument(parse_amount("170141183460469231731687303715884105728"));
        assert!(message.contains("exceeds the i128 range"), "{message}");
        // And a value past u128 too.
        rejected_as_invalid_argument(parse_amount(&"9".repeat(60)));
    }

    #[test]
    fn amount_rejects_every_non_canonical_form() {
        for input in [
            "",
            "-0",
            "-1",
            "+1",
            "+0",
            "00",
            "010",
            "0001",
            " 1",
            "1 ",
            "\t1",
            "1\n",
            "1_000",
            "1,000",
            "1.0",
            "10.",
            ".5",
            "1e3",
            "1E3",
            "0x10",
            "١",
            "１",
            "NaN",
            "inf",
            "-170141183460469231731687303715884105728",
        ] {
            let message = rejected_as_invalid_argument(parse_amount(input));
            assert!(message.contains("amount"), "{input:?}: {message}");
        }
    }

    #[test]
    fn amount_rejection_quotes_the_input() {
        let message = rejected_as_invalid_argument(parse_amount("010"));
        assert!(message.contains("\"010\""), "{message}");
    }

    #[test]
    fn ledger_accepts_the_whole_u32_range() {
        assert_eq!(parse_ledger("l", 0).expect("0"), 0);
        assert_eq!(parse_ledger("l", 1).expect("1"), 1);
        assert_eq!(
            parse_ledger("l", i64::from(u32::MAX)).expect("u32::MAX"),
            u32::MAX
        );
    }

    #[test]
    fn ledger_outside_u32_is_rejected_not_wrapped() {
        for ledger in [
            -1,
            i64::MIN,
            i64::from(u32::MAX) + 1,
            // Would truncate to 0 or 1 with `as u32`.
            1 << 32,
            (1 << 32) + 1,
            i64::MAX,
        ] {
            let message = rejected_as_invalid_argument(parse_ledger("validUntilLedger", ledger));
            assert!(message.starts_with("validUntilLedger must be"), "{message}");
            assert!(message.contains(&ledger.to_string()), "{message}");
        }
    }

    #[test]
    fn address_round_trips_accounts_and_contracts() {
        for strkey in [ACCOUNT, OTHER_ACCOUNT, CONTRACT] {
            assert_eq!(parse_address(strkey).expect(strkey).to_string(), strkey);
        }
        assert!(matches!(
            parse_address(ACCOUNT).expect("account"),
            ScAddress::Account(_)
        ));
        assert!(matches!(
            parse_address(CONTRACT).expect("contract"),
            ScAddress::Contract(_)
        ));
    }

    #[test]
    fn address_rejects_malformed_strkeys_as_invalid_address() {
        let mut bad_checksum = ACCOUNT.to_string();
        let last = bad_checksum.pop().expect("non-empty");
        bad_checksum.push(if last == 'A' { 'B' } else { 'A' });

        for input in [
            String::new(),
            "G".to_string(),
            bad_checksum,
            ACCOUNT.to_lowercase(),
            format!(" {ACCOUNT}"),
            format!("{ACCOUNT} "),
            ACCOUNT[..ACCOUNT.len() - 1].to_string(),
            // An S-prefixed (seed-style) string. Not a valid seed: changing the
            // version letter breaks the checksum, so this is a malformed strkey.
            "SA2LJWIEGFLMW3OPBPVQUKKJW5KZZFANFPFW3PUMKOU3GATY4OTUMEE4".to_string(),
        ] {
            let failure = parse_address(&input).expect_err(&input);
            assert_eq!(
                failure.class(),
                "Sorocharge\\InvalidAddressException",
                "{input:?}"
            );
        }
    }

    #[test]
    fn constructor_builds_core_params_field_for_field() {
        let params = ChargeParams::__construct(
            CONTRACT,
            "170141183460469231731687303715884105727",
            ACCOUNT,
            OTHER_ACCOUNT,
            i64::from(u32::MAX),
        )
        .expect("valid params");
        assert_eq!(params.get_asset_contract(), CONTRACT);
        assert_eq!(params.inner.amount, i128::MAX);
        assert_eq!(params.get_amount(), i128::MAX.to_string());
        assert_eq!(params.get_payer(), ACCOUNT);
        assert_eq!(params.get_recipient(), OTHER_ACCOUNT);
        assert_eq!(params.inner.valid_until_ledger, u32::MAX);
        assert_eq!(params.get_valid_until_ledger(), i64::from(u32::MAX));
    }

    #[test]
    fn constructor_rejects_an_account_as_the_asset() {
        let message = rejected_as_invalid_argument(ChargeParams::__construct(
            ACCOUNT,
            "1",
            ACCOUNT,
            OTHER_ACCOUNT,
            1,
        ));
        assert!(message.contains("assetContract"), "{message}");
    }

    #[test]
    fn constructor_reports_each_bad_field_with_its_own_class() {
        let bad_payer = rejected(ChargeParams::__construct(
            CONTRACT,
            "1",
            "nope",
            OTHER_ACCOUNT,
            1,
        ));
        assert_eq!(bad_payer.class(), "Sorocharge\\InvalidAddressException");

        let bad_recipient = rejected(ChargeParams::__construct(CONTRACT, "1", ACCOUNT, "nope", 1));
        assert_eq!(bad_recipient.class(), "Sorocharge\\InvalidAddressException");

        rejected_as_invalid_argument(ChargeParams::__construct(
            CONTRACT,
            "01",
            ACCOUNT,
            OTHER_ACCOUNT,
            1,
        ));
        rejected_as_invalid_argument(ChargeParams::__construct(
            CONTRACT,
            "1",
            ACCOUNT,
            OTHER_ACCOUNT,
            -1,
        ));
    }
}
