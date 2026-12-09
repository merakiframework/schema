<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Json;
use Meraki\Schema\ValidationResult;
use Meraki\Schema\ValidationStatus;

/**
 * Whether a value could be read as the kind of thing a field holds, at all.
 *
 * This used to be reported as a constraint named `type`, which it never was. A constraint judges a
 * value the field already understands; this is the gate that decides whether any of them get to
 * run. Conflating them meant `getFailed()` returned a mix of "that is not a date" and "that date
 * is too early" — different kinds of answer, needing different messages — and it reserved the name
 * `type`, so no field could ever have a real constraint called that.
 *
 * It is still one of the results a {@see \Meraki\Schema\ResolvedField} holds, deliberately. Every
 * aggregate predicate — `anyFailed()`, `allPassed()`, `status` — derives from that list, so
 * keeping it there means none of them can forget the shape. Pulling it out into a property beside
 * the list would have left eight methods to remember to fold it back into, and the one that got
 * missed would have reported an unreadable value as fine.
 *
 * What it is *excluded* from is the constraint-facing API:
 * {@see \Meraki\Schema\ResolvedField::forConstraint()} and `$constraintNames` skip it, because it
 * is not one.
 *
 * ### Failing says which way it failed
 *
 * A failure carries a {@see ShapeProblem}: `Missing` when nothing was submitted for a field that
 * required something, `Unreadable` when something arrived that could not be read, `Incomplete`
 * when a value made of parts arrived without one it cannot be without, `Oversized` or
 * `Interrupted` when the port that read the request says something was sent and never arrived
 * whole ({@see Unreceived}). These need different sentences, and the only way to tell the first
 * two apart used to be inspecting `$given` at the call site.
 *
 * An incomplete shape also names the parts that did not arrive, and carries one
 * {@see Violation} for each: the `…Required` check a form shows beside the box.
 */
final class ShapeValidationResult implements ValidationResult, \JsonSerializable
{
	/**
	 * @param list<Part> $missingParts
	 * @param list<Violation> $violations
	 */
	private function __construct(
		public readonly ValidationStatus $status,
		/** Why it failed, or `null` when it did not. */
		public readonly ?ShapeProblem $problem = null,
		/**
		 * The parts a value cannot be without that did not arrive, in the order the value declares
		 * them. Empty unless the shape is {@see ShapeProblem::Incomplete}.
		 *
		 * @var list<Part>
		 */
		public readonly array $missingParts = [],
		/**
		 * One `…Required` check for each of {@see self::$missingParts}, in the same order: what a
		 * form says beside each box. Empty unless the shape is incomplete — a value missing or
		 * unreadable as a whole is one problem, and {@see self::$problem} says it.
		 *
		 * @var list<Violation>
		 */
		public readonly array $violations = [],
	) {
	}

	/** The value was read as this field's kind of thing. */
	public static function pass(): self
	{
		return new self(ValidationStatus::Passed);
	}

	/** Nothing arrived, nothing stood in for it, and the field required one. */
	public static function missing(): self
	{
		return new self(ValidationStatus::Failed, ShapeProblem::Missing);
	}

	/** Something arrived and could not be read as this field's kind of thing. */
	public static function unreadable(): self
	{
		return new self(ValidationStatus::Failed, ShapeProblem::Unreadable);
	}

	/**
	 * A value made of parts arrived without a part it cannot be without.
	 *
	 * Read off the input, which names the parts and the check reporting each one, so the two
	 * cannot disagree.
	 */
	public static function incomplete(Input $input): self
	{
		return new self(ValidationStatus::Failed, ShapeProblem::Incomplete, $input->missingParts, $input->violations);
	}

	/** Something was sent and never arrived whole, as the port that read the request says. */
	public static function unreceived(Unreceived $given): self
	{
		return new self(ValidationStatus::Failed, $given->problem);
	}

	/** Nothing arrived and the field said that was acceptable. */
	public static function skip(): self
	{
		return new self(ValidationStatus::Skipped);
	}

	/** Nothing has been checked yet — a field resolved for rendering rather than validated. */
	public static function pending(): self
	{
		return new self(ValidationStatus::Pending);
	}

	/**
	 * One word for the verdict and, when it failed, which way: `passed`, `pending`, `skipped`,
	 * `missing`, `unreadable`, `incomplete`, `oversized` or `interrupted`.
	 *
	 * The failures are written as themselves rather than as `failed` because a UI needs them apart
	 * more than it needs the word "failed" — "this is required" and "that is not a date" are
	 * different sentences. A failure always says which, so eight words cover every case.
	 */
	public function jsonSerialize(): string
	{
		return match ($this->problem) {
			ShapeProblem::Missing => 'missing',
			ShapeProblem::Unreadable => 'unreadable',
			ShapeProblem::Incomplete => 'incomplete',
			ShapeProblem::Oversized => 'oversized',
			ShapeProblem::Interrupted => 'interrupted',
			null => Json\Encode::status($this->status),
		};
	}

	public function passed(): bool
	{
		return $this->status->passed();
	}

	public function failed(): bool
	{
		return $this->status->failed();
	}

	public function skipped(): bool
	{
		return $this->status->skipped();
	}

	/**
	 * Whether the field required a value and got none.
	 *
	 * There is deliberately no `pending()` predicate to match the factory of that name: nothing
	 * asks it, and `$shape->status->pending()` says it without a fourth near-identical method.
	 */
	public function wasMissing(): bool
	{
		return $this->problem === ShapeProblem::Missing;
	}

	/** Whether something arrived that could not be read. */
	public function wasUnreadable(): bool
	{
		return $this->problem === ShapeProblem::Unreadable;
	}

	/** Whether a value made of parts arrived without a part it cannot be without. */
	public function wasIncomplete(): bool
	{
		return $this->problem === ShapeProblem::Incomplete;
	}
}
