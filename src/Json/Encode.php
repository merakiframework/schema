<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Exception\Unwritable;
use Meraki\Schema\Field\Slot;
use Meraki\Schema\Scope;
use BackedEnum;
use JsonSerializable;
use stdClass;
use Stringable;

/**
 * What one configured value looks like in a document.
 *
 * Most of the work is already done by the values themselves: Brick's dates, durations and decimals
 * are `JsonSerializable` and write their ISO or decimal string, and every enum a field holds is
 * backed by the string it is written as.
 *
 * Two are special, and both for a reason the format has to state:
 *
 * - **A scope** is written as `{"$scope": "#/fields/x/value"}`, so that a rule comparing two fields
 *   cannot be mistaken for one comparing a field against a string that looks like a path.
 * - **A slot source** is written as its id. The source is the application's code; its id is how a
 *   reader finds it again.
 *
 * @internal
 */
final class Encode
{
	/**
	 * @param string $at where the value sits, for the message if it has no form
	 * @throws Unwritable if the value has no form in a document
	 */
	public static function value(mixed $value, string $at): mixed
	{
		return match (true) {
			$value === null, is_scalar($value) => $value,
			$value instanceof BackedEnum => $value->value,
			$value instanceof Scope => ['$scope' => (string) $value],
			$value instanceof Slot\Source => (string) $value->id,
			$value instanceof JsonSerializable => self::value($value->jsonSerialize(), $at),
			$value instanceof Stringable => (string) $value,
			$value instanceof stdClass => (object) self::each(get_object_vars($value), $at),
			is_array($value) => self::each($value, $at),
			default => throw Unwritable::value($at, get_debug_type($value)),
		};
	}

	/**
	 * The same value as the text it would be written as, for comparing two values by what they
	 * say rather than by which objects hold them.
	 */
	public static function asText(mixed $value, string $at): string
	{
		return (string) json_encode(self::value($value, $at));
	}

	/**
	 * @param array<array-key, mixed> $values
	 * @return array<array-key, mixed>
	 */
	private static function each(array $values, string $at): array
	{
		$encoded = [];

		foreach ($values as $key => $value) {
			$encoded[$key] = self::value($value, "{$at}/{$key}");
		}

		return $encoded;
	}
}
