<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule\Outcome;

use Meraki\Schema\Exception\InvalidRule;
use Meraki\Schema\Field;
use Meraki\Schema\FieldScope;
use Meraki\Schema\Json;
use Meraki\Schema\Rule\Outcome;

/**
 * Puts a field into the state the author configured, by applying the same changes they made.
 *
 * The outcome behind `then($field->makeRequired()->mustBeAccepted())`. The author calls the
 * field's own withers, which is why the whole thing is type-safe with no machinery: `$insurance`
 * is a `Boolean`, so `mustBeAccepted()` is on it and `minLengthOf()` is not, and their editor
 * knows both. Nothing here had to be taught about `Boolean`.
 *
 * ### It stores the difference, not the field
 *
 * The obvious implementation — keep the modified field and swap it in — loses under composition.
 * Two rules both targeting one field would each replace it wholesale, so whichever ran last would
 * silently undo the other. So the modified copy is compared against the authored one *when the
 * rule is added*, and what survives is the set of properties that changed.
 *
 * Those compose: two rules touching one field merge their changes rather than clobbering. They
 * also serialise as data a JavaScript implementation can apply, which a stored field object would
 * not, and they read back — `$applied->outcome->changes` says exactly what a rule did.
 *
 * A map keyed by name — Money's minimum per currency — composes the same way one level down. Its
 * change is stored as a {@see MergePatch} of the entries that differ and laid over the map as it
 * stands, so a rule raising the AUD minimum and another raising the USD one both hold. Storing the
 * whole map let whichever ran last put the other's entry back as authored. A list is still
 * replaced whole: its entries have no names to merge by.
 *
 * ### Why comparing by identity is right
 *
 * {@see Field\Definition::with()} clones, so a property no wither touched is the *same instance*
 * in both copies and `!==` is false for it. A property a wither replaced is a new value, and
 * `!==` is true. That holds for objects and scalars alike, and it needs no per-field knowledge —
 * which is the whole reason this works for a field type nobody here has heard of.
 *
 * Derived state is skipped: `constraints` is rebuilt from the properties rather than being one of
 * them, and `name` is what identifies the field rather than something a rule may change.
 */
final readonly class Reconfigure implements Outcome
{
	/** Properties that are not configuration, and so are never part of a difference. */
	private const DERIVED = ['name', 'constraints'];

	/**
	 * @param array<string, mixed> $changes the properties that differ, and what they became; for
	 *        a map keyed by name, a {@see MergePatch} of the entries that differ
	 */
	private function __construct(
		private FieldScope $scope,
		public array $changes,
	) {
	}

	/**
	 * Reads what an author did to a field by comparing the result against the original.
	 *
	 * @throws InvalidRule if the two are not the same field, or if nothing changed
	 */
	public static function from(Field $authored, Field $modified): self
	{
		if ((string) $authored->name !== (string) $modified->name) {
			throw InvalidRule::outcomeDescribesTwoFields((string) $authored->name, (string) $modified->name);
		}

		if ($authored::class !== $modified::class) {
			throw InvalidRule::outcomeChangesTheKindOfField(
				(string) $authored->name,
				$authored::class,
				$modified::class,
			);
		}

		// Identity, not equality. A wither always clones, so the very same instance means no
		// wither was called — `then($field)` on its own, which evaluates a condition and does
		// nothing with the answer.
		//
		// An empty *difference* is a different thing and is allowed: `else($guardian->makeOptional())`
		// where the author already made it optional restores a state rather than changing one, and
		// saying so explicitly is how the else-branch stays readable next to its then-branch. It
		// also stops being a no-op the moment another rule touches the same field.
		if ($authored === $modified) {
			throw InvalidRule::outcomeWasHandedAnUnchangedField((string) $authored->name);
		}

		return new self(FieldScope::of($authored->name), self::difference($authored, $modified));
	}

	public function applyTo(Field $field): Field
	{
		$current = get_object_vars($field);
		$changes = [];

		foreach ($this->changes as $property => $value) {
			$changes[$property] = $value instanceof MergePatch
				? $value->over(is_array($current[$property] ?? null) ? $current[$property] : [])
				: $value;
		}

		return $field->reconfiguredWith($changes);
	}

	public function getScope(): FieldScope
	{
		return $this->scope;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function difference(Field $authored, Field $modified): array
	{
		$before = get_object_vars($authored);
		$after = get_object_vars($modified);
		$changes = [];

		foreach ($after as $property => $value) {
			if (in_array($property, self::DERIVED, true)) {
				continue;
			}

			$was = $before[$property] ?? null;

			if (array_key_exists($property, $before) && $was === $value) {
				continue;
			}

			if (!MergePatch::fits($was, $value)) {
				$changes[$property] = $value;

				continue;
			}

			$patch = MergePatch::between($was, $value);

			// The same entries in another order, which some withers produce: no change.
			if (!$patch->isEmpty()) {
				$changes[$property] = $patch;
			}
		}

		return $changes;
	}

	/**
	 * Each change written the way the field writes that property, so a reader replays it through
	 * the same wither — a map's as a JSON Merge Patch, the entries that differ with null for one
	 * taken out. An empty set of changes is still an object, `{}`.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array
	{
		$changes = [];

		foreach ($this->changes as $property => $value) {
			$changes[$property] = Json\Encode::value($value, "changes/{$property}");
		}

		return ['action' => 'reconfigure', 'field' => (string) $this->scope, 'changes' => (object) $changes];
	}
}
