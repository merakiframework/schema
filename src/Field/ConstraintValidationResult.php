<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Json;
use Meraki\Schema\ValidationResult;
use Meraki\Schema\ValidationStatus;

/**
 * What one constraint said about one value.
 *
 * It carries three things, and the second two exist so that nothing downstream has to go
 * looking:
 *
 * - `$part` says which part of a structured value failed, so a renderer can attach the
 *   error to the right input. It used to be encoded in the name — `billing.postal_code.format`
 *   — and read back out with `strrpos()`, which made the field's own name part of every
 *   constraint it emitted and left no way to express "this is about the whole value".
 * - `$bound` is the limit that applied. A message provider used to reach for it with
 *   `$field->{$constraint->name}`, a dynamic property read that static analysis cannot type
 *   and that renders "Array" for a bound held as a map. Carrying it here also makes a
 *   computed bound reportable at all — a per-country postal format has no property to point
 *   at.
 */
final class ConstraintValidationResult implements ValidationResult, \JsonSerializable
{
	/**
	 * @param string $name what was checked, e.g. `minLength`
	 * @param Part|null $part the part of a structured value this concerns, e.g.
	 *        `Address\Part::PostalCode`;
	 *        null when it concerns the whole value
	 * @param string|int|float|bool|list<string|int>|null $bound the limit that applied, ready to
	 *        put in a message; null when there is nothing to interpolate
	 */
	public function __construct(
		public readonly ValidationStatus $status,
		public readonly string $name,
		public readonly ?Part $part = null,
		public readonly string|int|float|bool|array|null $bound = null,
	) {
	}

	/**
	 * @param string|int|float|bool|list<string|int>|null $bound
	 */
	public static function pass(
		string $name,
		?Part $part = null,
		string|int|float|bool|array|null $bound = null,
	): self {
		return new self(ValidationStatus::Passed, $name, $part, $bound);
	}

	/**
	 * @param string|int|float|bool|list<string|int>|null $bound
	 */
	public static function fail(
		string $name,
		?Part $part = null,
		string|int|float|bool|array|null $bound = null,
	): self {
		return new self(ValidationStatus::Failed, $name, $part, $bound);
	}

	/**
	 * @param string|int|float|bool|list<string|int>|null $bound
	 */
	public static function skip(
		string $name,
		?Part $part = null,
		string|int|float|bool|array|null $bound = null,
	): self {
		return new self(ValidationStatus::Skipped, $name, $part, $bound);
	}

	/**
	 * Not judged yet: a field resolved to draw a form, carrying the limit it will apply.
	 *
	 * @param string|int|float|bool|list<string|int>|null $bound
	 */
	public static function pending(
		string $name,
		?Part $part = null,
		string|int|float|bool|array|null $bound = null,
	): self {
		return new self(ValidationStatus::Pending, $name, $part, $bound);
	}

	/**
	 * `{"name": …, "status": …}`, with `part` and `bound` when there is one.
	 *
	 * Absent rather than null, so a reader asks one question — is it there — and never has to
	 * tell "no limit" from "a limit of nothing". A bound of `0` or `false` is a limit and is
	 * written.
	 *
	 * @return array{name: string, status: string, part?: string, bound?: string|int|float|bool|list<string|int>}
	 */
	public function jsonSerialize(): array
	{
		$written = ['name' => $this->name, 'status' => Json\Encode::status($this->status)];

		if ($this->part !== null) {
			$written['part'] = (string) $this->part->value;
		}

		if ($this->bound !== null) {
			$written['bound'] = $this->bound;
		}

		return $written;
	}

	public function passed(): bool
	{
		return $this->status === ValidationStatus::Passed;
	}

	public function failed(): bool
	{
		return $this->status === ValidationStatus::Failed;
	}

	public function skipped(): bool
	{
		return $this->status === ValidationStatus::Skipped;
	}
}
