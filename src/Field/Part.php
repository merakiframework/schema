<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use BackedEnum;

/**
 * One named part of a structured value: an amount's currency, an address's postcode.
 *
 * Each kind of value names its parts with a string-backed enum, `Address\Part::PostalCode`, and a
 * case's value is the part's name as it arrives and as it is reported: `postal_code`. That is the
 * key submitted input uses, the segment a {@see \Meraki\Schema\PartScope} path holds, and the
 * `part.*` key a language pack words. So code names a part with a case, which an IDE completes and
 * static analysis checks, and anything stored or sent names it with the case's value.
 *
 * Only an enum can implement this, because it extends {@see \BackedEnum}.
 *
 * The enum is the one place a part is described. Whether it holds a list is a fact about the part
 * rather than about any field, so it is declared here and read from here.
 */
interface Part extends BackedEnum
{
	/**
	 * Whether this part holds a list of entries rather than one.
	 *
	 * An address's street is one of up to three lines, and nothing here joins them into delimited
	 * text. A list has no order, so a rule asking `isAtLeast()` of one is refused where it is
	 * written, and the textual verbs ask their question of each entry instead.
	 */
	public function isList(): bool;

	/**
	 * Whether the value is not this kind of value at all without this part.
	 *
	 * An address with no country describes no place, and an amount with no currency is only a
	 * number. Everything else about the value is judged against an essential part, so it is
	 * always required, and how present it is is not the author's to change: a field refuses to
	 * make one optional or to ignore it.
	 */
	public function isEssential(): bool;

	/**
	 * What a rule compares this part as, when the part has an order — or null when it has none.
	 *
	 * Money's amount is a {@see Money\Amount}, so `isAtLeast(10)` compares two amounts; a card's
	 * expiry and a file's size likewise. A part that is text — a currency, a name, a postcode —
	 * has no order here, so `isAtLeast()` of one is refused where the rule is written, and it is
	 * compared as written, through {@see HasParts::canonicalPartValue()}.
	 *
	 * @return class-string<OrderedPart>|null
	 */
	public function orderedAs(): ?string;

	/**
	 * Every case's value, in the order the cases are declared. {@see NamesParts} implements it.
	 *
	 * @return list<string>
	 */
	public static function names(): array;
}
