<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\CreditCard;

use Meraki\Schema\Comparison\Comparable;
use Meraki\Schema\Comparison\Equality;
use Meraki\Schema\Comparison\Order;
use Meraki\Schema\Exception\IncomparableValues;
use Meraki\Schema\Field\OrderedPart;
use Brick\DateTime\DateTimeException;
use Brick\DateTime\LocalDate;

/**
 * A card's expiry on its own: what a rule about the `expiry` part compares.
 *
 * The day the card stops being good, which for a month is its last day. A rule is read the same
 * way, so `isAtLeast('2027-01')` asks whether the card lasts to the end of January 2027, and
 * `equals('2026-09')` is true of a card that expires in September 2026.
 *
 * {@see Value::$expiry} stays a `LocalDate`. This is what {@see Value::parts()} hands a rule — see
 * {@see \Meraki\Schema\Field\OrderedPart}.
 */
final readonly class Expiry implements OrderedPart
{
	public function __construct(
		public LocalDate $date,
	) {
	}

	/**
	 * Either spelling a card is read in: `YYYY-MM`, which is what `<input type="month">` submits,
	 * or a full date. A `LocalDate` is taken as it is.
	 *
	 * A month is its last day rather than its first, because a card expiring in `2026-09` is good
	 * until the end of September; taking the first would reject a valid card for up to thirty
	 * days. Anything else is null — unreadable input is something to report rather than raise
	 * about, because a card reads what a stranger typed through this too. {@see Value} does, so
	 * a rule and a card cannot disagree about what a spelling means.
	 */
	public static function tryFrom(mixed $expectation): ?static
	{
		if ($expectation instanceof self) {
			return $expectation;
		}

		if ($expectation instanceof LocalDate) {
			return new self($expectation);
		}

		if (!is_string($expectation)) {
			return null;
		}

		try {
			if (preg_match('/^(\d{4})-(\d{2})$/', $expectation, $parts) === 1) {
				return new self(LocalDate::of((int) $parts[1], (int) $parts[2], 1)->plusMonths(1)->minusDays(1));
			}

			return new self(LocalDate::parse($expectation));
		} catch (DateTimeException) {
			return null;
		}
	}

	public function equals(Equality $other): bool
	{
		return $other instanceof self && $this->date->isEqualTo($other->date);
	}

	/**
	 * @throws IncomparableValues if the other value is not an expiry
	 */
	public function compareTo(Comparable $other): Order
	{
		if (!$other instanceof self) {
			throw IncomparableValues::becauseTheyAreNotAlike('A card expiry', 'another card expiry');
		}

		return Order::of($this->date->compareTo($other->date));
	}

	/**
	 * ISO 8601, `2026-09-30`.
	 */
	public function __toString(): string
	{
		return (string) $this->date;
	}

	/** As text, the way a `LocalDate` is written. */
	public function jsonSerialize(): string
	{
		return (string) $this->date;
	}
}
