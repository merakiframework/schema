<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule\Outcome;

use JsonSerializable;

/**
 * What a rule changed in a map keyed by name: the entries it set, and the keys it took out.
 *
 * {@see Reconfigure} stores the properties a rule changed rather than the field it was handed, so
 * that two rules touching one field compose. For a map that was not enough. The whole map was
 * stored, so a rule raising the AUD minimum also carried the USD minimum as authored, and put it
 * back over whatever another rule had raised it to. This stores only the entries that differ, and
 * lays them over the map as it stands when the rule applies.
 *
 * Written as a JSON Merge Patch (RFC 7386): an entry set is written with its value, an entry taken
 * out is written as null, and an entry not mentioned is left alone. A port that already knows the
 * RFC knows how to apply one. Null can mean "taken out" only because no map a field holds has null
 * as a value.
 *
 * A list is not a map, and is still replaced whole: its entries have no names to lay one rule's
 * over another's by. Which is which is read from the values themselves rather than declared per
 * field — {@see self::fits()} — which is what lets it work for a field type nobody here has heard
 * of. A map keyed by consecutive integers from zero reads as a list, so a field holding one is
 * replaced whole like any list.
 */
final readonly class MergePatch implements JsonSerializable
{
	/**
	 * @param array<array-key, mixed> $set entries added or given a new value
	 * @param list<array-key> $removed keys taken out
	 */
	private function __construct(
		public array $set,
		public array $removed,
	) {
	}

	/**
	 * Whether a property that held one value and then the other held a map keyed by name.
	 *
	 * An empty array is neither a list nor a map until something is in it, so it takes the shape
	 * of the other side. Two lists, or anything that is not an array, are not a map.
	 *
	 * @phpstan-assert-if-true array<array-key, mixed> $before
	 * @phpstan-assert-if-true array<array-key, mixed> $after
	 */
	public static function fits(mixed $before, mixed $after): bool
	{
		return is_array($before)
			&& is_array($after)
			&& ($before !== [] || $after !== [])
			&& ($before === [] || !array_is_list($before))
			&& ($after === [] || !array_is_list($after));
	}

	/**
	 * The entries that differ between two maps. An entry kept is compared by identity, as
	 * {@see Reconfigure} compares a whole property: a wither that leaves an entry alone leaves the
	 * same instance there.
	 *
	 * @param array<array-key, mixed> $before
	 * @param array<array-key, mixed> $after
	 */
	public static function between(array $before, array $after): self
	{
		$set = [];

		foreach ($after as $key => $value) {
			if (!array_key_exists($key, $before) || $before[$key] !== $value) {
				$set[$key] = $value;
			}
		}

		return new self($set, array_keys(array_diff_key($before, $after)));
	}

	/**
	 * True when the two maps hold the same entries, perhaps in another order — which a wither can
	 * produce, and which is no change at all.
	 */
	public function isEmpty(): bool
	{
		return $this->set === [] && $this->removed === [];
	}

	/**
	 * The map with this laid over it. An entry already there keeps its place; a new one goes at
	 * the end.
	 *
	 * @param array<array-key, mixed> $map
	 * @return array<array-key, mixed>
	 */
	public function over(array $map): array
	{
		return array_replace(array_diff_key($map, array_flip($this->removed)), $this->set);
	}

	/**
	 * An entry taken out is written as null, which is what makes this a JSON Merge Patch. Written
	 * as an object even when every entry was taken out.
	 */
	public function jsonSerialize(): object
	{
		$patch = array_fill_keys($this->removed, null);

		foreach ($this->set as $key => $value) {
			$patch[$key] = $value;
		}

		return (object) $patch;
	}
}
