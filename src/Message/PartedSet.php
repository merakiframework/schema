<?php
declare(strict_types=1);

namespace Meraki\Schema\Message;

use Meraki\Schema\Exception\InvalidScope;
use Meraki\Schema\Field;

/**
 * What to say about a field whose value is made of named parts.
 *
 * An address that failed on its postcode and its state has two problems in two places, and a
 * renderer wants to put each sentence beside the input it belongs to. Flattening them would throw
 * that away, and the only way back would be to parse the sentences.
 *
 * The grouping is the same vocabulary used everywhere else: the cases of the enum a value names
 * its parts with, {@see \Meraki\Schema\Field\HasParts::partType()}, which are also what a
 * constraint reports as its `part`. Written out, each is keyed by the case's value — the key input
 * arrives under.
 *
 *     $messages = $result->forField('billing')->messages;
 *
 *     foreach ($messages->whole as $said) { ... }             // wrong with the address itself
 *     foreach ($messages->parts as $part) {
 *         foreach ($messages->forPart($part) as $said) { ... }
 *     }
 *
 * `$all` still works and still reads correctly, so a consumer that does not care about parts is
 * not made to.
 */
final class PartedSet extends Set
{
	/**
	 * @param FlatSet $whole what is wrong with the value considered as a whole — an unreadable
	 *        card, an address whose country is not allowed. Constraints report a null part for
	 *        exactly this.
	 * @param array<string, FlatSet> $byPart what is wrong with each part, keyed by the case's
	 *        value. Parts with nothing wrong are absent rather than present and empty;
	 *        {@see self::$parts} is how you find out which those are.
	 * @param list<Field\Part> $every every part the value has, in the order it declares them,
	 *        whether or not anything is wrong with it. Used to order the output and to refuse a
	 *        part that does not exist.
	 */
	public function __construct(
		public readonly FlatSet $whole,
		private readonly array $byPart,
		private readonly array $every,
	) {
	}

	/**
	 * Every sentence: the whole value's first, then each part's in the order the value declares
	 * its parts.
	 *
	 * Declared order rather than failure order, so two requests failing the same way always read
	 * the same way — the order constraints happened to run in is not something a user should be
	 * able to notice.
	 *
	 * @var list<string>
	 */
	public array $all {
		get {
			$all = $this->whole->all;

			foreach ($this->every as $part) {
				if (isset($this->byPart[$part->value])) {
					$all = [...$all, ...$this->byPart[$part->value]->all];
				}
			}

			return $all;
		}
	}

	/**
	 * The parts that have something wrong with them, in declared order.
	 *
	 * Only those: a form drawing an error summary wants the four parts that failed, not all seven
	 * with three of them empty. Ask {@see self::forPart()} about any other part.
	 *
	 * @var list<Field\Part>
	 */
	public array $parts {
		get => array_values(array_filter(
			$this->every,
			fn(Field\Part $part): bool => isset($this->byPart[$part->value]),
		));
	}

	/**
	 * What is wrong with one part, empty when nothing is.
	 *
	 * Refuses a part the value does not have rather than answering emptily, for the same reason
	 * {@see \Meraki\Schema\ScopeResolver} refuses a mistyped part in a scope: "no messages" is a
	 * legitimate answer for a part that is fine, so a typo that returned it would be invisible
	 * forever.
	 *
	 * @throws InvalidScope naming the parts there are
	 */
	public function forPart(Field\Part $part): FlatSet
	{
		// A case cannot be misspelt, but it can belong to another kind of value: a phone number's
		// `number` asked of an address.
		if (!in_array($part, $this->every, true)) {
			throw InvalidScope::noSuchPartToReport(
				(string) $part->value,
				array_map(static fn(Field\Part $each): string => (string) $each->value, $this->every),
			);
		}

		return $this->byPart[$part->value] ?? new FlatSet();
	}

	/**
	 * What is wrong with the whole value, then each part that has something wrong with it, in the
	 * order the value declares its parts.
	 *
	 * `parts` is an object even when empty, so a reader in a language that tells maps from lists
	 * never meets `[]` where it expected `{}`.
	 *
	 * @return array{whole: list<string>, parts: object}
	 */
	public function jsonSerialize(): array
	{
		$parts = [];

		foreach ($this->every as $part) {
			if (isset($this->byPart[$part->value])) {
				$parts[$part->value] = $this->byPart[$part->value]->all;
			}
		}

		return ['whole' => $this->whole->all, 'parts' => (object) $parts];
	}
}
