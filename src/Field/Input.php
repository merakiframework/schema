<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * What a field made of parts read from a record, part by part, before anyone knows whether it is
 * a value.
 *
 *     record ──► input ──► value ──► constraints
 *
 * Each part is read on its own, and canonicalised where a standard says two spellings are one
 * thing. A part that was not sent, or was sent as `null`, is `null` here. A part that was sent and
 * cannot be read is not held at all: reading raises {@see MalformedValue}, and the whole value is
 * unreadable, because somebody typed something and it was wrong.
 *
 * Then the input says whether its parts make a value. Every part the value cannot be without
 * ({@see Part::isEssential()}) has to be there; if one is not, it is named in
 * {@see self::$missingParts}, and the shape is *incomplete*.
 *
 * ### Why there is an input at all
 *
 * So that a value is never half of one. A value used to carry every part as nullable —
 * `Money\Value::$amount` was a `?BigDecimal` — and every constraint began by asking which half was
 * there. Now a value's essential parts cannot be null, half of one has a type of its own, and it
 * is this one.
 *
 * ### A rule about one part reads this
 *
 * "When the billing country is AU" has an answer while the street is still empty, so a
 * {@see \Meraki\Schema\PartScope} reads the part from here rather than from a value that may not
 * exist yet. A rule about the whole value reads the value, and does not hold for half of one.
 *
 * ### What an implementation promises
 *
 * - **{@see self::$value} is set exactly when {@see self::$missingParts} is empty.** The lifecycle
 *   refuses an input that misses nothing yet makes nothing, by raising
 *   {@see \Meraki\Schema\Exception\InconsistentInput}: an incomplete verdict with no part behind
 *   it would mark no box, and nobody filling in the form could get past it.
 * - **{@see self::$violations} says the same as {@see self::$missingParts}**, one `…Required`
 *   check for each part, in the same order — the sentence a form shows beside the box.
 * - **Nothing here reads the field's configuration, or asks what time it is.** That is the line
 *   between reading a value and judging it. It is what lets one input be read the same way for a
 *   default where the schema is written, for a trusted prefill, and on every request.
 * - **It is immutable, like a value.**
 *
 * A field reads an input by returning one from {@see Definition::parse()}. A field whose value is
 * one thing returns the value itself and never needs one; nor does a file, whose parts are filled
 * in by whatever received the upload rather than by a person, one box at a time.
 */
interface Input extends HasParts
{
	/**
	 * The parts the value cannot be without that did not arrive, in the order the value declares
	 * them. Empty when the parts make a value.
	 *
	 * @var list<Part>
	 */
	public array $missingParts { get; }

	/**
	 * One `…Required` check for each of {@see self::$missingParts}, in the same order.
	 *
	 * @var list<Violation>
	 */
	public array $violations { get; }

	/**
	 * The value these parts make, or `null` while a part it cannot be without is missing.
	 *
	 * An implementation narrows this to its own value class, `public ?Money\Value $value`. That is
	 * how {@see ValueClass} learns what a field holds without needing a request.
	 */
	public ?ParsedValue $value { get; }
}
