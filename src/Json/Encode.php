<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Exception\Unwritable;
use Meraki\Schema\Field\HasParts;
use Meraki\Schema\Field\Slot;
use Meraki\Schema\Field\Unreceived;
use Meraki\Schema\Scope;
use Meraki\Schema\ValidationStatus;
use Brick\DateTime\Instant;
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
 * A value made of parts with no text of its own — an address, an amount of money — is written as
 * its parts, under the names a submission uses for them. That is how one given in code rather than
 * submitted is written back in a resolution document.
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
			// Nothing arrived, so nothing is written as having been given.
			$value instanceof Unreceived => null,
			$value instanceof BackedEnum => $value->value,
			$value instanceof Scope => ['$scope' => (string) $value],
			$value instanceof Slot\Source => (string) $value->id,
			$value instanceof JsonSerializable => self::value($value->jsonSerialize(), $at),
			$value instanceof Stringable => (string) $value,
			$value instanceof HasParts => (object) self::each($value->parts(), $at),
			$value instanceof stdClass => (object) self::each(get_object_vars($value), $at),
			is_array($value) => self::each($value, $at),
			default => throw Unwritable::value($at, get_debug_type($value)),
		};
	}

	/**
	 * A verdict as a word: `passed`, `pending`, `skipped` or `failed`.
	 *
	 * The enum is backed by integers because its order means something to the aggregates — a
	 * pending result outranks a failed one when rolling up. A document has no use for the order
	 * and every use for a word a reader can match without a table.
	 */
	public static function status(ValidationStatus $status): string
	{
		return strtolower($status->name);
	}

	/**
	 * An instant in RFC 3339, in UTC, always with seconds.
	 *
	 * Brick writes ISO 8601 and drops the seconds when they are zero, which RFC 3339 does not
	 * allow and some languages' parsers refuse. A fraction is written only when there is one, and
	 * only to the digits it needs.
	 */
	public static function instant(Instant $instant): string
	{
		$nanos = $instant->getNano();
		$fraction = $nanos === 0 ? '' : '.' . rtrim(sprintf('%09d', $nanos), '0');

		return gmdate('Y-m-d\\TH:i:s', $instant->getEpochSecond()) . $fraction . 'Z';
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
