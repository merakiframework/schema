<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\File;

use Meraki\Schema\Comparison\Comparable;
use Meraki\Schema\Comparison\Equality;
use Meraki\Schema\Comparison\Order;
use Meraki\Schema\Exception\IncomparableValues;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\OrderedPart;

/**
 * A file's reported size on its own: what a rule about the `size` part compares.
 *
 * Equality on a bare `int` happened to work; the ordered verbs need a {@see Comparable}, so
 * `isAtMost(1048576)` against the part was accepted where it was written and never held.
 *
 * {@see Value::$size} stays an `int`. This is what {@see Value::parts()} hands a rule — see
 * {@see \Meraki\Schema\Field\OrderedPart}.
 */
final readonly class Size implements OrderedPart
{
	/**
	 * @param int<0, max> $bytes
	 * @throws MalformedValue if it is negative
	 */
	public function __construct(
		public int $bytes,
	) {
		if ($bytes < 0) {
			throw MalformedValue::of(self::class, "{$bytes} bytes is not a size");
		}
	}

	/**
	 * A whole number of bytes, nothing below none: an int or a string of digits, which is how
	 * {@see Value} reads a size, or a float with nothing after the point, which is how PHP writes
	 * `1e6`.
	 */
	public static function tryFrom(mixed $expectation): ?static
	{
		$bytes = match (true) {
			$expectation instanceof self => $expectation->bytes,
			is_int($expectation) => $expectation,
			is_string($expectation) && ctype_digit($expectation) => (int) $expectation,
			is_float($expectation) && floor($expectation) === $expectation && abs($expectation) <= PHP_INT_MAX => (int) $expectation,
			default => null,
		};

		return ($bytes === null || $bytes < 0) ? null : new self($bytes);
	}

	public function equals(Equality $other): bool
	{
		return $other instanceof self && $this->bytes === $other->bytes;
	}

	/**
	 * @throws IncomparableValues if the other value is not a size
	 */
	public function compareTo(Comparable $other): Order
	{
		if (!$other instanceof self) {
			throw IncomparableValues::becauseTheyAreNotAlike('A file size', 'another file size');
		}

		return Order::of($this->bytes <=> $other->bytes);
	}

	/**
	 * The number of bytes, so a rule matching text against the part has text to match.
	 */
	public function __toString(): string
	{
		return (string) $this->bytes;
	}

	/** As a number, the way an `int` is written. */
	public function jsonSerialize(): int
	{
		return $this->bytes;
	}
}
