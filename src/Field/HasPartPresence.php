<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * A field whose value has parts that are each required, optional or ignored, and that lets its
 * author say which.
 *
 * The three words a field has, said of each part: see docs/REQUIRED-OPTIONAL-IGNORED.md. How
 * present a part is comes from, in order:
 *
 * 1. **Whether it is essential.** An essential part ({@see Part::isEssential()}) is always
 *    required, and is not the author's to change.
 * 2. **What the author, or a rule, said**, held in {@see self::$partPresence}.
 * 3. **What the kind of value gives it.** For an address that is the country's own format, so it
 *    may not be known until a country is.
 *
 * A field whose every part is essential — an amount of money, a phone number, a file — has nothing
 * to say here and does not implement this; each of its parts is required.
 *
 * @template T of Part
 */
interface HasPartPresence
{
	/**
	 * What the author, and any rule, said. A part not in it takes the default.
	 *
	 * @var PartPresence<T>
	 */
	public PartPresence $partPresence { get; }

	/**
	 * How present the part is, for the value given or before any value is.
	 *
	 * Null when that depends on something nobody has said yet — an address's country, while the
	 * field allows more than one and none was submitted. A resolution writes that as null.
	 *
	 * @param T $part
	 * @param ParsedValue|null $value the value submitted, or null before there is one
	 * @throws \Meraki\Schema\Exception\InvalidConfiguration if the part is not one of this value's
	 */
	public function presenceOf(Part $part, ?ParsedValue $value = null): ?Presence;
}
