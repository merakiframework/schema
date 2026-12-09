<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * One thing wrong with what was submitted for a field, said once, against the part it concerns.
 *
 * Two places find one. A constraint fails, and its verdict becomes a violation. Or a value made of
 * parts arrives without one it cannot be without — money with no amount — and the shape is
 * *incomplete*, with one violation for each part that did not arrive. A form marks a box the same
 * way whichever found it, and a language pack words it under the same key: `amountRequired` is
 * `amountRequired` whoever reports it.
 *
 * A verdict and a violation are different things. A {@see ConstraintValidationResult} is what one
 * constraint said, passed and skipped included. A violation is only ever something wrong, carrying
 * what somebody needs to be told: what, where, and the limit that applied.
 *
 * A value that is missing altogether, or cannot be read at all, is not here. That is one problem
 * with the whole value rather than a box to mark, and {@see ShapeValidationResult::$problem} says
 * it on its own.
 *
 * Deliberately not here: what was submitted. It is on the result as `$given`, unchanged, and
 * copying it onto every violation would put card numbers into the objects most likely to end up
 * in a log.
 */
final readonly class Violation
{
	/** The part this is about, or null when it concerns the value as a whole. Read from the check. */
	public ?Part $part;

	/** The check as the wire carries it — the key a language pack writes a message under. */
	public string $name;

	/**
	 * @param Check $code what was wrong, as a case of the field's own enum
	 * @param string|int|float|bool|list<string|int>|null $bound the limit that applied, ready for a
	 *        message; null when there is nothing to interpolate
	 */
	public function __construct(
		public Check $code,
		public string|int|float|bool|array|null $bound = null,
	) {
		$this->part = $code->part();
		$this->name = (string) $code->value;
	}

	/**
	 * What a failed constraint's verdict says was wrong.
	 */
	public static function from(ConstraintValidationResult $failed): self
	{
		return new self($failed->code, $failed->bound);
	}

	/**
	 * Whether this is the given check: a case by identity, a string by the name it reports under.
	 */
	public function is(Check|string $check): bool
	{
		return $check instanceof Check ? $this->code === $check : $this->name === $check;
	}
}
