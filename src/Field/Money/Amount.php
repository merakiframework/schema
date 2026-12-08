<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Money;

use Meraki\Schema\Comparison\Comparable;
use Meraki\Schema\Comparison\Equality;
use Meraki\Schema\Comparison\Order;
use Meraki\Schema\Exception\IncomparableValues;
use Meraki\Schema\Field\OrderedPart;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\MathException;

/**
 * Money's amount on its own: what a rule about the `amount` part compares.
 *
 * {@see Value::$amount} stays a `BigDecimal`, which is what arithmetic wants. This is what
 * {@see Value::parts()} hands a rule, and what the rule's expectation is read into, so
 * `isAtLeast(10)` compares two amounts — see {@see \Meraki\Schema\Field\OrderedPart}.
 *
 * ### Without its currency
 *
 * Deliberately. A rule about the amount part asks about the number, whatever it is a number of —
 * naming the part is what says so. A question about both halves is a question about the whole
 * {@see Value}, which refuses to rank two currencies.
 */
final readonly class Amount implements OrderedPart
{
	public function __construct(
		/** At whatever scale it was written with. */
		public BigDecimal $amount,
	) {
	}

	/**
	 * Read the way {@see Value} reads an amount: an int, a float or a numeric string. A
	 * `BigDecimal` is taken as it is.
	 */
	public static function tryFrom(mixed $expectation): ?static
	{
		if ($expectation instanceof self) {
			return $expectation;
		}

		if (!$expectation instanceof BigNumber && !is_int($expectation) && !is_float($expectation) && !is_string($expectation)) {
			return null;
		}

		try {
			return new self(BigDecimal::of($expectation));
		} catch (MathException) {
			return null;
		}
	}

	/**
	 * Numerically, so `12.50` and `12.5` are one amount. Trailing zeros are how it was written.
	 */
	public function equals(Equality $other): bool
	{
		return $other instanceof self && $this->amount->isEqualTo($other->amount);
	}

	/**
	 * @throws IncomparableValues if the other value is not an amount
	 */
	public function compareTo(Comparable $other): Order
	{
		if (!$other instanceof self) {
			throw IncomparableValues::becauseTheyAreNotAlike('An amount', 'another amount');
		}

		return Order::of($this->amount->compareTo($other->amount));
	}

	/**
	 * The number as written, so a rule matching text against the part has text to match.
	 *
	 * Unlike {@see Value}, which has none: a figure without its currency is not money, and
	 * printing one is not rendering money for a locale.
	 */
	public function __toString(): string
	{
		return (string) $this->amount;
	}

	/** As text, the way a `BigDecimal` is written. */
	public function jsonSerialize(): string
	{
		return (string) $this->amount;
	}
}
