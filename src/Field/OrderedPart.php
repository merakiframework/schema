<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Comparison\Comparable;
use JsonSerializable;
use Stringable;

/**
 * One part of a value as a rule compares it, for a part that has an order: money's amount, a
 * card's expiry, a file's size.
 *
 * A part scope resolves to what {@see HasParts::parts()} holds for the part, and a bare
 * `BigDecimal`, `LocalDate` or `int` is not something a rule can compare: equality asks an object
 * that is not this library's and gets `false`, and the ordered verbs need a {@see Comparable}. So
 * `when(PartScope::of('price', Money\Part::Amount))->isAtLeast(10)` used to be accepted where it
 * was written and never hold (B11). A part that has an order is handed to a rule as one of these
 * instead, and the rule's expectation is read into the same type, so the rule compares two
 * amounts.
 *
 * Which type a part is compared as is declared by the part, {@see Part::orderedAs()}, so it is
 * known before any request: an expectation the part could never hold is refused where the rule is
 * written.
 *
 * Each is written in a document as the bare value it holds, through `jsonSerialize()`, so nothing
 * a resolution writes changes; and each prints as text, for the textual verbs.
 *
 * Its own type per field rather than a number's or a date's value, which belong to other fields —
 * sibling field types share no code (docs/DEVELOPER.md).
 */
interface OrderedPart extends Comparable, JsonSerializable, Stringable
{
	/**
	 * A rule's expectation read as this part, the way the value reads the part from input, or
	 * null when it could never be one. Another of these is handed back as it is.
	 *
	 * Total: it never raises, because an expectation that cannot be read is something to refuse
	 * where the rule is written, with a sentence saying why.
	 */
	public static function tryFrom(mixed $expectation): ?static;
}
