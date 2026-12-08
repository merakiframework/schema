<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Exception\InvalidConfiguration;
use Countable;
use Generator;
use IteratorAggregate;
use JsonSerializable;

/**
 * What the author, and any rule, said about how present each part of a value is.
 *
 * Only what was said. A part not in it takes the presence its kind of value gives it, which for an
 * address is the country's own format; the field answers for that, through
 * {@see HasPartPresence::presenceOf()}.
 *
 * ```php
 * $address = $address->makePartOptional(Address\Part::DependentLocality);
 *
 * $address->partPresence->of(Address\Part::DependentLocality);   // Presence::Optional
 * $address->partPresence->optional();                            // [Address\Part::DependentLocality]
 *
 * foreach ($address->partPresence as $part => $presence) {
 *     // $part is an Address\Part, $presence a Presence
 * }
 * ```
 *
 * ### Why an object rather than an array
 *
 * PHP cannot key an array by an enum case, so an array would have been keyed by the part's name,
 * and the thing a reader of it is sure to want — which part — would have come back as a string.
 * This keeps the same entries keyed by name inside, where nothing can reach them, and hands every
 * one back as a case. The name is what a document writes, `{"dependent_locality": "optional"}`, and
 * {@see KeyedMap} is how a rule's change to one part is laid over what was said of the rest.
 *
 * The entries are held in the order the enum declares its parts, whatever order they were said
 * in, so two that say the same thing are written the same way.
 *
 * @template T of Part
 * @implements IteratorAggregate<T, Presence>
 */
final readonly class PartPresence implements IteratorAggregate, Countable, JsonSerializable, KeyedMap
{
	/**
	 * @param class-string<T> $partType
	 * @param array<string, Presence> $entries by the part's name, in the order the enum declares
	 */
	private function __construct(
		public string $partType,
		private array $entries,
	) {
	}

	/**
	 * Nothing said about any part of a value whose parts the given enum names.
	 *
	 * @template P of Part
	 * @param class-string<P> $partType
	 * @return self<P>
	 * @throws InvalidConfiguration if it is not an enum naming the parts of a value
	 */
	public static function none(string $partType): self
	{
		if (!is_a($partType, Part::class, true)) {
			throw InvalidConfiguration::partTypeIsNotAPart($partType);
		}

		return new self($partType, []);
	}

	/**
	 * What was said about the part, or null when nothing was.
	 *
	 * @param T $part
	 */
	public function of(Part $part): ?Presence
	{
		return $this->entries[$this->nameOf($part)] ?? null;
	}

	/**
	 * A copy saying this about the part, in place of anything said about it before.
	 *
	 * @param T $part
	 * @return self<T>
	 * @throws InvalidConfiguration if the part is not one of this value's
	 */
	public function with(Part $part, Presence $presence): self
	{
		return $this->withEntries([$this->nameOf($part) => $presence] + $this->entries);
	}

	/**
	 * The parts said to be required, in the order the enum declares them.
	 *
	 * @return list<T>
	 */
	public function required(): array
	{
		return $this->partsThatAre(Presence::Required);
	}

	/**
	 * The parts said to be optional, in the order the enum declares them.
	 *
	 * @return list<T>
	 */
	public function optional(): array
	{
		return $this->partsThatAre(Presence::Optional);
	}

	/**
	 * The parts said to be ignored, in the order the enum declares them.
	 *
	 * @return list<T>
	 */
	public function ignored(): array
	{
		return $this->partsThatAre(Presence::Ignored);
	}

	/**
	 * Each part something was said about, as a case, and what was said.
	 *
	 * @return Generator<T, Presence>
	 */
	public function getIterator(): Generator
	{
		foreach ($this->entries as $name => $presence) {
			yield ($this->partType)::from($name) => $presence;
		}
	}

	public function count(): int
	{
		return count($this->entries);
	}

	/**
	 * @return array<string, Presence>
	 */
	public function entries(): array
	{
		return $this->entries;
	}

	/**
	 * @param array<array-key, mixed> $entries
	 * @return static
	 * @throws InvalidConfiguration if an entry names no part of this value, or is not a Presence
	 */
	public function withEntries(array $entries): static
	{
		$ordered = [];

		foreach (($this->partType)::cases() as $part) {
			$name = (string) $part->value;

			if (!array_key_exists($name, $entries)) {
				continue;
			}

			$presence = $entries[$name];

			if (!$presence instanceof Presence) {
				throw InvalidConfiguration::presenceIsNotAPresence($name, get_debug_type($presence));
			}

			$ordered[$name] = $presence;
		}

		$unknown = array_diff(array_map(strval(...), array_keys($entries)), array_keys($ordered));

		if ($unknown !== []) {
			throw InvalidConfiguration::partIsNotNamedBy((string) reset($unknown), $this->partType);
		}

		return new static($this->partType, $ordered);
	}

	/**
	 * Keyed by each part's name, the way submitted input names it. An object even when nothing was
	 * said, `{}`.
	 */
	public function jsonSerialize(): object
	{
		return (object) array_map(static fn(Presence $presence): string => $presence->value, $this->entries);
	}

	/**
	 * @return list<T>
	 */
	private function partsThatAre(Presence $presence): array
	{
		$parts = [];

		foreach ($this as $part => $said) {
			if ($said === $presence) {
				$parts[] = $part;
			}
		}

		return $parts;
	}

	/**
	 * @throws InvalidConfiguration if the part is not one of this value's
	 */
	private function nameOf(Part $part): string
	{
		if (!$part instanceof $this->partType) {
			throw InvalidConfiguration::partBelongsToAnotherValue($part, $this->partType);
		}

		return (string) $part->value;
	}
}
