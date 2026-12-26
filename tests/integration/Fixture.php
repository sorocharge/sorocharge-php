<?php

declare(strict_types=1);

namespace Sorocharge\Tests;

use Sorocharge\ChargeParams;

/**
 * One of sorocharge-core's golden vectors, read through typed accessors.
 *
 * Every accessor checks that the JSON value has the type it promises and
 * throws, naming the fixture and the key, if it does not. A fixture whose
 * shape changes upstream therefore fails loudly here instead of reaching the
 * extension as a value of the wrong type, where a test that expects a
 * rejection could pass for the wrong reason.
 *
 * A fixture is immutable: with() returns a changed copy, so one test's edit
 * never leaks into another's.
 */
final class Fixture
{
    /** @param array<string, mixed> $data */
    private function __construct(
        public readonly string $name,
        private readonly array $data,
    ) {
    }

    public static function load(string $name): self
    {
        $path = __DIR__ . "/../fixtures/$name.json";
        $json = file_get_contents($path);
        if ($json === false) {
            throw new \RuntimeException("cannot read fixture $path");
        }
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new \UnexpectedValueException("fixture $name is not a JSON object");
        }
        $data = [];
        foreach ($decoded as $key => $value) {
            $data[(string) $key] = $value;
        }
        return new self($name, $data);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function string(string $key): string
    {
        $value = $this->value($key);
        if (!is_string($value)) {
            throw $this->wrongType($key, 'a string', $value);
        }
        return $value;
    }

    public function int(string $key): int
    {
        $value = $this->value($key);
        if (!is_int($value)) {
            throw $this->wrongType($key, 'an integer', $value);
        }
        return $value;
    }

    /** @return list<string> */
    public function stringList(string $key): array
    {
        $value = $this->value($key);
        if (!is_array($value) || !array_is_list($value)) {
            throw $this->wrongType($key, 'a list of strings', $value);
        }
        $strings = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw $this->wrongType($key, 'a list of strings', $value);
            }
            $strings[] = $item;
        }
        return $strings;
    }

    /**
     * A copy with one existing key replaced. Adding a key the fixture does
     * not have is refused, so a typo in a test's override cannot silently
     * leave the original value in place.
     *
     * @param string|int|list<string> $value
     */
    public function with(string $key, string|int|array $value): self
    {
        $this->value($key);
        $data = $this->data;
        $data[$key] = $value;
        return new self($this->name, $data);
    }

    public function assetContract(): string
    {
        return $this->string('asset_contract');
    }

    /** A base-unit amount, as the decimal string the extension takes. */
    public function amount(): string
    {
        return $this->string('amount');
    }

    public function payer(): string
    {
        return $this->string('payer');
    }

    public function recipient(): string
    {
        return $this->string('recipient');
    }

    public function validUntilLedger(): int
    {
        return $this->int('valid_until_ledger');
    }

    /** The credential's i64 nonce, as the decimal string core writes. */
    public function nonce(): string
    {
        return $this->string('nonce');
    }

    public function networkPassphrase(): string
    {
        return $this->string('network_passphrase');
    }

    public function unsignedEntryXdr(): string
    {
        return $this->string('unsigned_entry_xdr_base64');
    }

    public function signedEntryXdr(): string
    {
        return $this->string('signed_entry_xdr_base64');
    }

    /**
     * The delegate signers of a delegated fixture, or an empty list for a
     * fixture of another credential kind, which carries none.
     *
     * @return list<string>
     */
    public function delegateSigners(): array
    {
        return $this->has('delegate_signers') ? $this->stringList('delegate_signers') : [];
    }

    /** @return list<string> */
    public function diagnosticEvents(): array
    {
        return $this->stringList('diagnostic_events_xdr_base64');
    }

    /** The charge this fixture was generated for. */
    public function params(): ChargeParams
    {
        return new ChargeParams(
            $this->assetContract(),
            $this->amount(),
            $this->payer(),
            $this->recipient(),
            $this->validUntilLedger(),
        );
    }

    private function value(string $key): mixed
    {
        if (!array_key_exists($key, $this->data)) {
            throw new \OutOfBoundsException("fixture {$this->name} has no key '$key'");
        }
        return $this->data[$key];
    }

    private function wrongType(string $key, string $expected, mixed $actual): \UnexpectedValueException
    {
        return new \UnexpectedValueException(
            "fixture {$this->name}: '$key' should be $expected, got " . get_debug_type($actual),
        );
    }
}
