<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Closure;

/**
 * One check a field makes, and everything a consumer needs to report it.
 *
 * A constraint used to be a bare callable keyed by name, which meant a result could say only
 * *that* something failed. Anything wanting to say more — which part of a structured value,
 * or what limit was missed — had to go back to the field and guess, by splitting the name on
 * dots or by reading `$field->{$name}`. Both are gone; the constraint states it.
 *
 * Some limits only exist once you know what was submitted — Money holds a minimum per currency,
 * Address a postcode pattern per country — so "the minimum" has no single answer until an amount
 * arrives naming one. {@see self::$boundFor} covers those. Declaring {@see self::$bound} alone
 * left them reporting null whenever more than one currency or country was allowed, so a message
 * could say a value was too small but not what it should have reached.
 */
final readonly class Constraint
{
	/** The part of a structured value this concerns, or null for the whole value — the check's. */
	public ?Part $part;

	/** The check's wire name: what a verdict reports under and a language pack is keyed by. */
	public string $name;

	/**
	 * @param Check $code what is checked, as a case of the field's own enum
	 * @param Closure(mixed): (bool|null) $check true passes, false fails, null skips
	 * @param string|int|float|bool|list<string|int>|null $bound the limit that applies, ready for
	 *        a message; null when there is nothing to interpolate, as for a PO-box check
	 * @param Closure(mixed): (string|int|float|bool|list<string|int>|null)|null $boundFor the bound
	 *        that applies to a *particular* value, for a limit that only exists once you know what
	 *        was submitted
	 */
	public function __construct(
		public Check $code,
		public Closure $check,
		public string|int|float|bool|array|null $bound = null,
		public ?Closure $boundFor = null,
		/**
		 * Whether the answer depends on *when* it is asked.
		 *
		 * "Has this card expired" is true or false depending on the calendar, and nothing about
		 * the field or the value changes between two readings that disagree. Every other
		 * constraint here is a question about the value alone.
		 *
		 * It matters in one place: an authored default is checked where it is written, which
		 * cannot hold for a question like this. A default valid the day the schema was built
		 * would start throwing years later with nothing having been edited — at boot, inside a
		 * constructor, with no request to blame. So these are exempt from that check and are
		 * judged per request like any submitted value.
		 */
		public bool $timeRelative = false,
	) {
		$this->part = $code->part();
		$this->name = (string) $code->value;
	}

	/**
	 * Whether this is the check asked about: the same case, or — for code that speaks the wire,
	 * like a language pack or a document — the same wire name.
	 *
	 * A case is matched by identity, so another field's check sharing the wire name is not this
	 * one: `Password\Check::MinLength` is not a check a text field makes.
	 */
	public function is(Check|string $check): bool
	{
		return $check instanceof Check ? $this->code === $check : $this->name === $check;
	}

	/**
	 * Runs the check and reports it, carrying the check and bound through so the caller does
	 * not have to know them.
	 */
	public function against(mixed $value): ConstraintValidationResult
	{
		$bound = $this->boundFor === null ? $this->bound : ($this->boundFor)($value);

		return match (($this->check)($value)) {
			true => ConstraintValidationResult::pass($this->code, $bound),
			false => ConstraintValidationResult::fail($this->code, $bound),
			default => ConstraintValidationResult::skip($this->code, $bound),
		};
	}

	/**
	 * Reported when the value never got far enough to be judged — it could not be read at all, so
	 * no constraint ran.
	 *
	 * Carries the *declared* bound only. A bound that depends on the submitted value cannot be
	 * resolved when there is no usable value to resolve it against, and inventing one would be
	 * worse than reporting none.
	 */
	public function skipped(): ConstraintValidationResult
	{
		return ConstraintValidationResult::skip($this->code, $this->bound);
	}

	/**
	 * Reported before anything is judged, for a form drawn ahead of a submission.
	 *
	 * Carries the declared bound for the reason {@see self::skipped()} does, and is worth
	 * reporting at all because of it: the bound is the limit a form shows beside the input —
	 * `minlength`, "up to 500 characters" — before there is anything to check.
	 */
	public function pending(): ConstraintValidationResult
	{
		return ConstraintValidationResult::pending($this->code, $this->bound);
	}
}
