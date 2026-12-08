<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * A field's configuration held as an object, whose entries are keyed by name.
 *
 * A rule changing a map changes the entries it names and leaves the rest, so that two rules each
 * changing one entry both take effect — see {@see \Meraki\Schema\Rule\Outcome\MergePatch}. That is
 * read off the property's value: an array keyed by name is a map without saying so. An object
 * cannot be read that way, so one that holds a map says so by implementing this, and is then
 * merged entry by entry like an array.
 *
 * An object rather than an array is what a property needs when its keys mean more than a string
 * can say: PHP cannot key an array by an enum case, so {@see PartPresence} keeps its entries here
 * by the part's name and hands every one back as a case.
 *
 * The object must be immutable, like everything a field holds. Two holding the same entries need
 * not be one instance, and an entry is compared by identity.
 */
interface KeyedMap
{
	/**
	 * Every entry, keyed by name.
	 *
	 * @return array<string, mixed>
	 */
	public function entries(): array;

	/**
	 * A copy holding exactly these entries, and none of this one's that are not among them.
	 *
	 * @param array<array-key, mixed> $entries
	 * @throws \Meraki\Schema\Exception\InvalidConfiguration if an entry is not one this map can hold
	 */
	public function withEntries(array $entries): static;
}
