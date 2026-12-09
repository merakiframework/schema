<?php
declare(strict_types=1);

namespace Meraki\Schema;

use Meraki\Schema\Exception\Unwritable;

/**
 * One field's outcome for one request, whatever shape that outcome takes.
 *
 * {@see ResolvedField} is the usual one — a value and a verdict per constraint. A field whose
 * value has structure reports something richer: {@see Field\Collection\Result} carries the
 * collection's own verdicts *and* a result per item, so a failure can say which item failed.
 *
 * This exists so {@see SchemaValidationResult::forField()} can find a field's outcome by name without
 * knowing which shape it is. The version before it tested for each concrete result class in turn,
 * which meant every new structured type had to be added to that list before it could be looked up.
 */
interface FieldResult extends ValidationResult, \JsonSerializable
{
	/**
	 * The field this is the outcome for — the *effective* definition, including any change a
	 * matching rule made.
	 */
	public Field $field { get; }

	/**
	 * Whether the value could be read as this field's kind of thing at all.
	 *
	 * Declared here because it is the one verdict every shape of result already carries and the
	 * only one that means the same thing across all of them: a collection's shape is "was that a
	 * list", an atomic field's is "was that a duration", and both are the gate deciding whether
	 * the constraints ran. Everything else differs — a collection reports per item, a password
	 * reports measured entropy — and belongs to the concrete result.
	 *
	 * It was already on both implementations. Declaring it lets a caller ask the question without
	 * testing for each concrete class in turn, which is the thing this interface exists to stop.
	 */
	public Field\ShapeValidationResult $shape { get; }

	/**
	 * This field's constraint verdicts, without the shape mixed in.
	 *
	 * The pair is deliberate: `$shape` and `$constraints` each hold one kind of answer and each
	 * offer the full aggregate API, while the shorthands below cover the readings almost everyone
	 * wants. Simple where it is simple; the richer object is one property away when it is not.
	 */
	public Field\ConstraintResults $constraints { get; }

	/** Shorthand for `$shape->wasUnreadable()`. */
	public function wasUnreadable(): bool;

	/** Shorthand for `$shape->wasMissing()`. */
	public function wasMissing(): bool;

	/** Shorthand for `$constraints->getFailed()`. */
	public function getFailedConstraints(): Field\ConstraintResults;

	/**
	 * Everything a form marks, in reading order: the parts a value made of parts arrived without,
	 * then each constraint that failed.
	 *
	 * One list whichever found the problem, so a box is marked the same way either way. A value
	 * missing or unreadable as a whole is not here — that is one problem with the whole value, and
	 * {@see self::$shape} says it.
	 *
	 * @var list<Field\Violation>
	 */
	public array $violations { get; }

	/**
	 * What to tell somebody about this field, in the language the request asked for.
	 *
	 * The whole of the messaging surface. Everything a language pack produces arrives here and
	 * nowhere else, which is what lets messages be optional without any of the rest of the library
	 * knowing they exist: with no provider registered the set is empty, and every other property on
	 * this interface answers exactly as it did before.
	 *
	 * @see Message\Set for the two shapes it takes, and why a field with named parts always gets
	 *      the parted one even when only the whole value failed
	 */
	public Message\Set $messages { get; }

	/**
	 * The same outcome with its messages rendered in one language.
	 *
	 * Plumbing rather than something a consumer calls: {@see Definition::validate()} resolves the
	 * request's language once and hands the translator to each result. It is on the interface
	 * because a result shape somebody else wrote has to be reachable the same way — a
	 * {@see Field\Collection\Result} passes it down to every row, and one that quietly did not
	 * would produce a form where the outer errors were translated and the inner ones were blank.
	 */
	public function withMessagesFrom(?Message\Translator $translator): static;

	/**
	 * This field's entry in a resolution document: the field as the rules left it, what was given
	 * with any secret taken out, where it came from, the shape and every constraint's verdict with
	 * its limit, the messages, and whether a rule changed the field.
	 *
	 * On the interface for the reason {@see self::withMessagesFrom()} is: a result shape somebody
	 * else wrote has to be writable the same way, or a schema holding one could not be written.
	 *
	 * @return array<string, mixed>
	 * @throws Unwritable if the field, or what was given, has no form in a document
	 */
	public function jsonSerialize(): array;
}
