<?php
declare(strict_types=1);

namespace Meraki\Schema;

use Meraki\Schema\Exception\InvalidConstraint;
use Meraki\Schema\Exception\Unwritable;
use Meraki\Schema\Field\ConstraintValidationResult;
use Meraki\Schema\Rule\AppliedOutcome;
use Brick\DateTime\Instant;

/**
 * One field, resolved against one request.
 *
 * A {@see Field} describes what a field *is* and never changes once built. Everything that
 * belongs to a single request — the submitted value, the value actually validated, which
 * rules altered the field, and what the constraints said — lives here instead. That is
 * what makes a schema safe to share: nothing per-request is written back onto it.
 *
 * It *is* the field's validation result rather than holding one, so the predicates from
 * {@see AggregatedValidationResult} — `anyFailed()`, `getFailed()`, `status` — apply
 * directly.
 *
 * Not final, so a field with something extra to report can subclass it — see
 * {@see Field\Password\Result}, which adds the measured entropy of the submitted secret. The seam
 * is deliberately narrow: a subclass adds *readings*, never verdicts, which still come from
 * constraints. A field whose result has a different *shape* implements {@see FieldResult} instead,
 * the way {@see Field\Collection\Result} does.
 *
 * @extends AggregatedValidationResult<ValidationResult>
 */
class ResolvedField extends AggregatedValidationResult implements FieldResult
{
	/**
	 * @param Field $field the *effective* definition: the authored one, plus any change a
	 *        matching rule made. The authored version stays on the schema.
	 * @param mixed $given exactly what was submitted, unchanged. Re-rendering a rejected
	 *        form must echo this back rather than anything coerced, or the user is shown
	 *        something they did not type.
	 * @param Field\ParsedValue|null $value what the field made of the input — the parsed form of
	 *        whichever source won, or `null` when nothing valid could be read. Never the raw
	 *        input: that is `$given`, and having both mean it made the type unusable.
	 * @param list<AppliedOutcome> $appliedOutcomes which rules changed this field, and how.
	 * @param ValueSource $source where `$value` came from — submitted, prefilled for this one
	 *        user, the schema's own default, or nowhere.
	 * @param Instant|null $evaluatedAt the instant any time-relative constraint was judged
	 *        against, or null when this field has no clock because nothing about it depends on
	 *        the time. Recording it is what makes a verdict reproducible: re-asking the same
	 *        question of the same input at the same instant gives the same answer.
	 * @param ValidationResult ...$results empty until validation runs, which is why a merely
	 *        resolved field reports {@see ValidationStatus::Pending}.
	 *
	 *        Ordinarily a {@see Field\ShapeValidationResult} and one
	 *        {@see ConstraintValidationResult} per constraint. Typed wider than that so a subclass
	 *        can report its own kind alongside them — {@see Field\Collection\Result} adds one per
	 *        row — and have those count towards `anyFailed()` and `$status`, which is what makes a
	 *        collection whose third row failed report as a failed field.
	 *
	 *        Everything that reads a specific kind filters for it, so an extra kind passes through
	 *        {@see self::$shape}, {@see self::$constraintNames} and {@see self::forConstraint()}
	 *        without being mistaken for a constraint.
	 */
	public function __construct(
		public readonly Field $field,
		public readonly mixed $given,
		public readonly mixed $value,
		public readonly array $appliedOutcomes = [],
		public readonly ValueSource $source = ValueSource::Submitted,
		public readonly ?Instant $evaluatedAt = null,
		ValidationResult ...$results,
	) {
		parent::__construct(...$results);

		$this->assertResultsAreUnique();

		$this->messages = Message\Set::for($this, null);
	}

	/**
	 * What to tell somebody about this field, in the language the request asked for.
	 *
	 * Empty unless a {@see Message\Provider} was registered on the schema *and* the request named
	 * a language it has, which is why a field validated on its own always has nothing here: there
	 * is no schema to have carried a provider. That is the trade, and it is deliberate — a field
	 * is a definition, and a definition that knew about languages would be a definition that could
	 * not be serialised the same way twice.
	 *
	 * Always a set, never null, so reading it needs no guard. {@see Message\Set} explains which of
	 * the two shapes it takes and why the field rather than the failures decides.
	 */
	public protected(set) Message\Set $messages;

	/**
	 * The same field with its messages rendered in one language.
	 *
	 * Called by {@see Definition::validate()} once per field, after the verdicts are in, because
	 * nothing about a language may change a verdict. A result that never goes through here keeps
	 * the empty set it was built with.
	 *
	 * Rendering eagerly rather than holding the translator keeps the result a plain value: what it
	 * says is fixed at the moment it was judged, and cannot come out differently on a second read
	 * because somebody changed a pack in between.
	 */
	public function withMessagesFrom(?Message\Translator $translator): static
	{
		return clone($this, ['messages' => Message\Set::for($this, $translator)]);
	}

	/**
	 * Whether the value could be read as this field's kind of thing at all.
	 *
	 * Separate from the constraints because it is not one: it is the gate that decides whether they
	 * run. `Failed` means either that something arrived and could not be read, or that nothing
	 * arrived and the field required it; `Skipped` means nothing arrived and that was acceptable.
	 *
	 * `Pending` when validation has not run, which is also what an empty result reports.
	 *
	 * @see Field\ShapeValidationResult for why it still lives among the results
	 */
	public Field\ShapeValidationResult $shape {
		get {
			foreach ($this->results as $result) {
				if ($result instanceof Field\ShapeValidationResult) {
					return $result;
				}
			}

			return Field\ShapeValidationResult::pending();
		}
	}

	/**
	 * Just this field's constraint verdicts, as an aggregate of their own.
	 *
	 * The richer half of the pair. `$shape` answers one question and this answers the rest, so
	 * everything {@see AggregatedValidationResult} offers — `getFailed()`, `allPassed()`,
	 * `filter()`, iteration — works on the constraints alone rather than on constraints mixed with
	 * the shape and, for a collection, with a verdict per row:
	 *
	 *     $field->constraints->getFailed()->getFirst();   // the first constraint that failed
	 *     $field->constraints->allPassed();               // every check the field makes
	 *
	 * The common readings have shorthand on this object — {@see self::getFailedConstraints()},
	 * {@see self::forConstraint()} — so a caller reaches for this only when they want more.
	 */
	public Field\ConstraintResults $constraints {
		get => new Field\ConstraintResults(...array_values(array_filter(
			iterator_to_array($this->results),
			static fn(object $result): bool => $result instanceof ConstraintValidationResult,
		)));
	}

	/**
	 * Whether the value could not be read as this field's kind of thing.
	 *
	 * Shorthand for `$field->shape->wasUnreadable()`. The nesting is still there when you want the
	 * shape's own API; this is here because asking "was that readable" is the common case and
	 * should not cost two hops.
	 */
	public function wasUnreadable(): bool
	{
		return $this->shape->wasUnreadable();
	}

	/**
	 * Whether nothing was submitted for a field that required something.
	 *
	 * Shorthand for `$field->shape->wasMissing()`. Distinct from {@see self::wasUnreadable()}
	 * because "this is required" and "this is not a valid duration" are different sentences.
	 */
	public function wasMissing(): bool
	{
		return $this->shape->wasMissing();
	}

	/**
	 * Everything a form marks, in reading order: the parts an incomplete value did not arrive
	 * with, then each constraint that failed.
	 *
	 * @var list<Field\Violation>
	 */
	public array $violations {
		get => [
			...$this->shape->violations,
			...array_map(Field\Violation::from(...), $this->constraints->getFailed()->results),
		];
	}

	/**
	 * The constraints that failed. Shorthand for `$field->constraints->getFailed()`.
	 */
	public function getFailedConstraints(): Field\ConstraintResults
	{
		return $this->constraints->getFailed();
	}

	/**
	 * Every constraint name this reported under, in order.
	 *
	 * Useful for asserting what a field emits — and for checking that a name carries no trace of
	 * the field it came from, which is the whole point of a structured field owning its value
	 * rather than being a bag of sub-fields.
	 *
	 * The shape is not among them. It never was a constraint, and listing it here is what let
	 * `type` be mistaken for one.
	 *
	 * @var list<string>
	 */
	public array $constraintNames {
		get => array_values(array_map(
			static fn(ConstraintValidationResult $result): string => $result->name,
			array_filter(
				iterator_to_array($this->results),
				static fn(object $result): bool => $result instanceof ConstraintValidationResult,
			),
		));
	}

	/**
	 * The result for one constraint, by its check.
	 *
	 * In code, pass the case: `forConstraint(Text\Check::MinLength)`. A misspelt case does not
	 * compile, where a misspelt name is a `null` that looks exactly like a check the field does not
	 * make. The wire name is still taken, for code reading it from a pack or a document.
	 */
	public function forConstraint(Field\Check|string $check): ?ConstraintValidationResult
	{
		if ($check === '') {
			throw InvalidConstraint::lookedUpWithNoName();
		}

		foreach ($this->results as $result) {
			if ($result instanceof ConstraintValidationResult && $result->is($check)) {
				return $result;
			}
		}

		return null;
	}

	/**
	 * Whether a rule altered this field on this request, rather than the author writing it
	 * that way. A renderer needs to tell those apart: a field made optional by a rule that
	 * did not match should not be drawn as though the author made it optional.
	 */
	public function wasAlteredByRule(): bool
	{
		return $this->appliedOutcomes !== [];
	}

	/**
	 * Whether a rule ignored this field on this request: whatever was sent never reached it, and
	 * it was judged on nothing — required or not. A form leaves it out.
	 */
	public function wasIgnored(): bool
	{
		return Rule\Application::ignores($this->appliedOutcomes);
	}

	/**
	 * The same field judged on nothing: its shape and every constraint skipped.
	 *
	 * What a rule ignoring a field comes to. Judging it as empty instead failed a required field as
	 * missing — a failure nobody could fix, since anything typed into it was thrown away.
	 *
	 * @internal for the request lifecycle, which knows when a rule ignored the field
	 */
	public function notJudged(): self
	{
		return $this->withResults(Field\ShapeValidationResult::skip(), ...$this->field->constraints->allSkipped());
	}

	/**
	 * This field's entry in a resolution document.
	 *
	 * `field` is the effective definition, so a UI draws what the rules left rather than what the
	 * author wrote. `given` is what arrived — submitted or prefilled — with anything secret taken
	 * out by the field itself ({@see Field::redact()}); a field standing on its default has
	 * nothing given, and the default is on `field`.
	 *
	 * Every constraint is listed, with the limit it applied: a UI takes `minlength` from here,
	 * baselines included, which the definition document deliberately never carries. On a field
	 * resolved for drawing rather than validated, each one is pending.
	 *
	 * `ignored` says a rule took the field out of this request, so a form leaves it out without
	 * re-running the rules. Such a field is judged on nothing, so it never fails.
	 *
	 * A field whose value has parts says how present each one is under `parts`, so a form draws a
	 * box for every part it wants and none for a part it would throw away, without knowing any
	 * country's format. Null is a part whose presence waits on something not yet given — an
	 * address's country.
	 *
	 * A field with more to say adds to this rather than replacing it — a collection writes its rows
	 * under `items`, a password the tier its secret reached under `strength` — so every entry has
	 * these keys whatever field it is for.
	 *
	 * @return array<string, mixed>
	 * @throws Unwritable if the field, or what was given, has no form in a document
	 */
	public function jsonSerialize(): array
	{
		return [
			'field' => $this->field,
			'given' => Json\Encode::value($this->field->redact($this->given), "#/fields/{$this->field->name}/given"),
			'source' => $this->source->value,
			'status' => Json\Encode::status($this->status),
			'shape' => $this->shape,
			// Present exactly when the shape is incomplete, so a form marks each box it names.
			...($this->shape->wasIncomplete()
				? ['missingParts' => array_map(static fn(Field\Part $part): string => (string) $part->value, $this->shape->missingParts)]
				: []),
			'constraints' => $this->constraints->results,
			'messages' => $this->messages,
			'alteredByRule' => $this->wasAlteredByRule(),
			'ignored' => $this->wasIgnored(),
			...$this->partsEntry(),
		];
	}

	/**
	 * How present the part is on this request: required, optional or ignored, or null while that
	 * waits on something not yet given — an address's country.
	 *
	 * An essential part is always required. Otherwise a field that says how present its parts are
	 * ({@see Field\HasPartPresence}) answers for the value it made of this request, and a field
	 * that does not is not asked: every part of every value this library defines is one or the
	 * other.
	 */
	public function presenceOf(Field\Part $part): ?Field\Presence
	{
		if ($part->isEssential()) {
			return Field\Presence::Required;
		}

		$value = $this->value instanceof Field\ParsedValue ? $this->value : null;

		return $this->field instanceof Field\HasPartPresence ? $this->field->presenceOf($part, $value) : null;
	}

	/**
	 * @return array{parts?: object}
	 */
	private function partsEntry(): array
	{
		$parts = Field\ValueClass::partsOf($this->field);

		if ($parts === []) {
			return [];
		}

		$presence = [];

		foreach ($parts as $part) {
			$presence[(string) $part->value] = $this->presenceOf($part)?->value;
		}

		return ['parts' => (object) $presence];
	}

	/**
	 * The same field with constraint results attached. Resolution and validation are two
	 * steps, because a form is rendered before it is submitted.
	 */
	public function withResults(ValidationResult ...$results): self
	{
		return new self($this->field, $this->given, $this->value, $this->appliedOutcomes, $this->source, $this->evaluatedAt, ...$results);
	}

	private function assertResultsAreUnique(): void
	{
		$seen = [];

		foreach ($this->results as $result) {
			if (!$result instanceof ConstraintValidationResult) {
				continue;
			}

			if (isset($seen[$result->name])) {
				throw InvalidConstraint::nameIsUsedTwiceOnAField($result->name, (string) $this->field->name);
			}

			$seen[$result->name] = true;
		}
	}
}
