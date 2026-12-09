<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Money;

use Meraki\Schema\Exception\BrokenInputContract;
use Meraki\Schema\Field;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\Violation;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * An amount of money as it was submitted, whether or not it is one yet: the currency and the
 * amount, each as read, and the {@see Value} they make once both are there.
 *
 * | The part | Missing when | Unreadable when |
 * | --- | --- | --- |
 * | currency | not sent, or sent as `null` | sent, and not three letters |
 * | amount | not sent, or sent as `null` | sent, and not a number |
 *
 * A missing half makes the shape *incomplete*, naming it. An unreadable one makes the whole value
 * unreadable — somebody typed something, and it was wrong — and raises here as
 * {@see MalformedValue}, which the lifecycle reports. Whether the currency is one this field
 * takes, and whether the amount is in range, are the field's constraints, asked of a whole value.
 */
final readonly class Input implements Field\Input
{
	/** Three letters, upper-cased because ISO 4217 defines the codes that way; `null` when not sent. */
	public ?string $currency;

	/** The amount at the scale it was written with; `null` when not sent. */
	public ?BigDecimal $amount;

	/** Money, once both halves are there. */
	public ?Value $value;

	/** @var list<Part> */
	public array $missingParts;

	/** @var list<Violation> */
	public array $violations;

	private function __construct(?string $currency, ?BigDecimal $amount)
	{
		$missing = [];

		if ($currency === null) {
			$missing[] = Part::Currency;
		}

		if ($amount === null) {
			$missing[] = Part::Amount;
		}

		$this->currency = $currency;
		$this->amount = $amount;
		$this->missingParts = $missing;
		$this->violations = array_map(
			static fn(Part $part): Violation => new Violation($part === Part::Currency ? Check::CurrencyRequired : Check::AmountRequired),
			$missing,
		);
		$this->value = ($currency !== null && $amount !== null) ? new Value($currency, $amount) : null;
	}

	/**
	 * Reads the record a field takes.
	 *
	 * @param object{currency?: string|null, amount?: string|int|float|null} $money
	 * @throws BrokenInputContract if it carries a key money does not have
	 * @throws MalformedValue if a half that was sent cannot be read
	 */
	public static function from(object $money): self
	{
		$parts = get_object_vars($money);
		$unknown = array_diff(array_keys($parts), Part::names());

		// Raised, not reported. A key nobody declared is a port writing to the wrong contract,
		// and `ammount` is wrong on every request for every user — see
		// {@see \Meraki\Schema\Exception\BrokenInputContract} for why that is not a shape failure.
		if ($unknown !== []) {
			throw BrokenInputContract::recordHasKeysItDoesNotAccept(Value::class, array_values($unknown), Part::names());
		}

		$currency = $parts['currency'] ?? null;
		$amount = $parts['amount'] ?? null;

		// A half that was *sent* and holds nothing is unreadable, not absent. `''` was a decision
		// somebody made, and reading it as "no amount" would make a blank box the same as one
		// never shown.
		if ($currency !== null) {
			$currency = is_string($currency)
				? (self::currencyIn($currency) ?? throw MalformedValue::of(Value::class, sprintf(
					'"%s" is not an ISO 4217 currency code; three letters were expected',
					$currency,
				)))
				: throw MalformedValue::of(Value::class, 'a currency is a string');
		}

		if ($amount !== null) {
			$amount = (is_int($amount) || is_float($amount) || is_string($amount))
				? (self::amountIn($amount) ?? throw MalformedValue::of(Value::class, sprintf('"%s" is not an amount', $amount)))
				: throw MalformedValue::of(Value::class, 'an amount is a number or a string');
		}

		return new self($currency, $amount);
	}

	/**
	 * The input a whole amount would have been read from, so a field handed its own value reads it
	 * the way it reads anything else.
	 */
	public static function of(Value $money): self
	{
		return new self($money->currency, $money->amount);
	}

	/**
	 * The code, upper-cased, or null when it is not three letters.
	 *
	 * Not trimmed: `'AUD '` is not a code, and repairing it is the port's job.
	 *
	 * @internal shared with {@see Value}, which holds a code to the same rule
	 */
	public static function currencyIn(string $given): ?string
	{
		$code = strtoupper($given);

		return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : null;
	}

	/**
	 * The number, or null when it is not one. A float is read through its string form, which is
	 * what a person typing it would have written; a blank string is not a number.
	 *
	 * @internal shared with {@see Value::of()}
	 */
	public static function amountIn(int|float|string $given): ?BigDecimal
	{
		try {
			return BigDecimal::of($given);
		} catch (MathException) {
			return null;
		}
	}

	/** @return class-string<Part> */
	public static function partType(): string
	{
		return Part::class;
	}

	/**
	 * The amount as an {@see Amount}, which a rule can compare and order; a bare `BigDecimal` it
	 * could do neither with.
	 *
	 * @return array<string, mixed>
	 */
	public function parts(): array
	{
		return [
			'currency' => $this->currency,
			'amount' => $this->amount === null ? null : new Amount($this->amount),
		];
	}

	/**
	 * The currency as it is stored: a rule written `equals('aud')` is about AUD. An amount is
	 * ordered, so a rule reads its expectation as an {@see Amount} without asking here.
	 */
	public function canonicalPartValue(Field\Part $part, mixed $expected): mixed
	{
		return ($part === Part::Currency && is_string($expected)) ? strtoupper($expected) : $expected;
	}
}
