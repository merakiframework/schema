<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Exception\MalformedDocument;
use BackedEnum;
use stdClass;

/**
 * One value out of a document, as the type a wither takes — or a {@see MalformedDocument} saying
 * where it went wrong.
 *
 * A wither is typed, and handing one a string where it wants an int raises a `TypeError`, which
 * says nothing about the document and is not this library's to raise. So every value is checked
 * here first. Checked, not converted: `"3"` is not an integer, in a document any more than in a
 * request.
 *
 * @internal
 */
final class Read
{
	/**
	 * @throws MalformedDocument
	 */
	public static function object(mixed $value, string $at): stdClass
	{
		return $value instanceof stdClass
			? $value
			: throw MalformedDocument::isNotA($at, 'an object', $value);
	}

	/**
	 * @return list<mixed>
	 * @throws MalformedDocument
	 */
	public static function list(mixed $value, string $at): array
	{
		return (is_array($value) && array_is_list($value))
			? $value
			: throw MalformedDocument::isNotA($at, 'an array', $value);
	}

	/**
	 * @return list<stdClass>
	 * @throws MalformedDocument
	 */
	public static function objects(mixed $value, string $at): array
	{
		$objects = [];

		foreach (self::list($value, $at) as $index => $item) {
			$objects[] = self::object($item, "{$at}/{$index}");
		}

		return $objects;
	}

	/**
	 * @throws MalformedDocument
	 */
	public static function string(mixed $value, string $at): string
	{
		return is_string($value) ? $value : throw MalformedDocument::isNotA($at, 'a string', $value);
	}

	/**
	 * @throws MalformedDocument
	 */
	public static function nullableString(mixed $value, string $at): ?string
	{
		return $value === null ? null : self::string($value, $at);
	}

	/**
	 * @throws MalformedDocument
	 */
	public static function int(mixed $value, string $at): int
	{
		return is_int($value) ? $value : throw MalformedDocument::isNotA($at, 'an integer', $value);
	}

	/**
	 * @throws MalformedDocument
	 */
	public static function nullableInt(mixed $value, string $at): ?int
	{
		return $value === null ? null : self::int($value, $at);
	}

	/**
	 * @throws MalformedDocument
	 */
	public static function bool(mixed $value, string $at): bool
	{
		return is_bool($value) ? $value : throw MalformedDocument::isNotA($at, 'true or false', $value);
	}

	/**
	 * A number as a number field takes it: a JSON number, or a decimal string for precision a JSON
	 * number cannot promise.
	 *
	 * @throws MalformedDocument
	 */
	public static function number(mixed $value, string $at): string|int|float
	{
		return (is_string($value) || is_int($value) || is_float($value))
			? $value
			: throw MalformedDocument::isNotA($at, 'a number', $value);
	}

	/**
	 * @return list<string>
	 * @throws MalformedDocument
	 */
	public static function strings(mixed $value, string $at): array
	{
		$strings = [];

		foreach (self::list($value, $at) as $index => $item) {
			$strings[] = self::string($item, "{$at}/{$index}");
		}

		return $strings;
	}

	/**
	 * @return list<int>
	 * @throws MalformedDocument
	 */
	public static function ints(mixed $value, string $at): array
	{
		$ints = [];

		foreach (self::list($value, $at) as $index => $item) {
			$ints[] = self::int($item, "{$at}/{$index}");
		}

		return $ints;
	}

	/**
	 * A JSON object read as a map. An empty array is accepted too, because PHP writes an empty map
	 * as `[]` and a document written by PHP should read back.
	 *
	 * @return array<string, mixed>
	 * @throws MalformedDocument
	 */
	public static function map(mixed $value, string $at): array
	{
		if ($value === []) {
			return [];
		}

		return get_object_vars(self::object($value, $at));
	}

	/**
	 * @template T of BackedEnum
	 * @param class-string<T> $enum
	 * @return T
	 * @throws MalformedDocument
	 */
	public static function enum(string $enum, mixed $value, string $at): BackedEnum
	{
		$case = $enum::tryFrom(self::string($value, $at));

		return $case ?? throw MalformedDocument::namesAnUnknownCase(
			$at,
			(string) $value,
			array_map(static fn(BackedEnum $case): string => (string) $case->value, $enum::cases()),
		);
	}

	/**
	 * @throws MalformedDocument
	 */
	public static function required(stdClass $object, string $key, string $at): mixed
	{
		return property_exists($object, $key)
			? $object->{$key}
			: throw MalformedDocument::isMissing($at, $key);
	}

	/**
	 * A key that has to be there, read as a string. The path to it is the object's plus the key.
	 *
	 * @throws MalformedDocument
	 */
	public static function stringIn(stdClass $object, string $key, string $at): string
	{
		return self::string(self::required($object, $key, $at), "{$at}/{$key}");
	}

	/**
	 * @throws MalformedDocument
	 */
	public static function objectIn(stdClass $object, string $key, string $at): stdClass
	{
		return self::object(self::required($object, $key, $at), "{$at}/{$key}");
	}

	/**
	 * @return list<stdClass>
	 * @throws MalformedDocument
	 */
	public static function objectsIn(stdClass $object, string $key, string $at): array
	{
		return self::objects(self::required($object, $key, $at), "{$at}/{$key}");
	}

	/**
	 * @return list<mixed>
	 * @throws MalformedDocument
	 */
	public static function listIn(stdClass $object, string $key, string $at): array
	{
		return self::list(self::required($object, $key, $at), "{$at}/{$key}");
	}

	/**
	 * Refuses any key not listed, so a misspelled key is an error rather than configuration that
	 * silently did not happen.
	 *
	 * @param list<string> $allowed
	 * @throws MalformedDocument
	 */
	public static function onlyKeys(stdClass $object, array $allowed, string $at, string $what): void
	{
		foreach (array_keys(get_object_vars($object)) as $key) {
			if (!in_array($key, $allowed, true)) {
				throw MalformedDocument::hasAKeyItShouldNot($at, (string) $key, $what, $allowed);
			}
		}
	}
}
