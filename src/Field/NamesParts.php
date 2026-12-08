<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * The part names a {@see Part} enum's cases stand for, for code that has to speak text: a record's
 * keys, a language pack's `part.*` keys, a message saying which names would have done.
 *
 * @phpstan-require-implements Part
 */
trait NamesParts
{
	/**
	 * Every case's value, in the order the cases are declared.
	 *
	 * @return list<string>
	 */
	public static function names(): array
	{
		return array_map(static fn(self $part): string => (string) $part->value, self::cases());
	}
}
