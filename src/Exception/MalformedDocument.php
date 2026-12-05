<?php
declare(strict_types=1);

namespace Meraki\Schema\Exception;

use Meraki\Schema\Exception;
use InvalidArgumentException;

/**
 * A document that does not describe a schema this library can build.
 *
 * Raised by {@see \Meraki\Schema\Json\Reader} for everything a field's own withers cannot check: a
 * key the format does not have, a value of the wrong JSON type, a type, condition or outcome the
 * format does not describe. What the withers *can* check — a minimum below a baseline, a bound past
 * its own maximum — they check, and raise what they raise for code.
 *
 * Every message names where, as a path into the document, because the person reading it is
 * looking at a file rather than at a stack trace.
 */
final class MalformedDocument extends InvalidArgumentException implements Exception
{
	public static function isNotJson(string $reason): self
	{
		return new self("The document is not JSON: {$reason}.");
	}

	public static function isNotA(string $at, string $expected, mixed $given): self
	{
		return new self(sprintf(
			'%s should be %s, not %s.',
			self::place($at),
			$expected,
			self::jsonTypeOf($given),
		));
	}

	public static function isMissing(string $at, string $key): self
	{
		return new self(sprintf('%s has no "%s", and needs one.', self::place($at), $key));
	}

	/**
	 * @param list<string> $known
	 */
	public static function hasAKeyItShouldNot(string $at, string $key, string $what, array $known): self
	{
		return new self(sprintf(
			'%s has "%s", which %s does not have. It may have: %s.',
			self::place($at),
			$key,
			$what,
			implode(', ', $known),
		));
	}

	/**
	 * @param list<string> $known
	 */
	public static function namesAnUnreadableVersion(string $given, array $known): self
	{
		return new self(sprintf(
			'The document is written to "%s", and this library reads %s.',
			$given,
			implode(' and ', $known),
		));
	}

	/**
	 * The format describes every field type there is, so a type it does not describe is refused
	 * rather than skipped: skipping would validate a form with a field missing from it.
	 *
	 * @param list<string> $known
	 */
	public static function namesAnUnknownFieldType(string $at, string $type, array $known): self
	{
		return new self(sprintf(
			'%s is "%s", which is not a field type. The field types are: %s.',
			self::place($at),
			$type,
			implode(', ', $known),
		));
	}

	/**
	 * @param list<string> $known
	 */
	public static function namesAnUnknownCondition(string $at, string $type, array $known): self
	{
		return new self(sprintf(
			'%s is "%s", which is not a condition. The conditions are: %s.',
			self::place($at),
			$type,
			implode(', ', $known),
		));
	}

	/**
	 * @param list<string> $known
	 */
	public static function namesAnUnknownOutcome(string $at, string $action, array $known): self
	{
		return new self(sprintf(
			'%s is "%s", which is not an outcome. The outcomes are: %s.',
			self::place($at),
			$action,
			implode(', ', $known),
		));
	}

	/**
	 * @param list<string> $cases
	 */
	public static function namesAnUnknownCase(string $at, string $given, array $cases): self
	{
		return new self(sprintf(
			'%s is "%s", and may only be one of: %s.',
			self::place($at),
			$given,
			implode(', ', $cases),
		));
	}

	/**
	 * A slot's source is the application's, so the document carries only its id and the reader
	 * has to have been handed the source it names.
	 *
	 * @param list<string> $given
	 */
	public static function namesAnUnknownSource(string $at, string $id, array $given): self
	{
		return new self(sprintf(
			"%s names the slot source '%s', and the reader was given %s. Pass it to the Reader.",
			self::place($at),
			$id,
			$given === [] ? 'none' : implode(', ', $given),
		));
	}

	public static function disagreesWithItsSource(
		string $at,
		string $documented,
		string $source,
		string $offers,
	): self {
		return new self(
			"{$at} says the slots are {$documented}, and source '{$source}' offers {$offers} ones. A "
			. 'reader in another language would validate something different under the same name.',
		);
	}

	public static function statesABoundTwice(string $at, string $first, string $second): self
	{
		return new self(
			"{$at} has both \"{$first}\" and \"{$second}\", which are one bound said two ways. Keep one.",
		);
	}

	/**
	 * A value no wither can return to: a switched-on requirement switched off, a bound removed.
	 * Withers narrow, so the only way to that value is never to have left it.
	 */
	public static function cannotBeUndone(string $at): self
	{
		$place = self::place($at);

		return new self("{$place} asks for something no configuration method can take back.");
	}

	public static function targetsAFieldThatIsNotThere(string $at, string $field): self
	{
		return new self("{$at} changes \"{$field}\", which is not a field here.");
	}

	public static function doesNotAddressAField(string $at, string $path): self
	{
		return new self("{$at} is \"{$path}\", which does not address a field. Write it as #/fields/<name>.");
	}

	private static function place(string $at): string
	{
		return $at === '' ? 'The document' : $at;
	}

	/**
	 * The words JSON uses, since that is what the reader of the message wrote.
	 */
	private static function jsonTypeOf(mixed $value): string
	{
		return match (true) {
			$value === null => 'null',
			is_bool($value) => 'a boolean',
			is_int($value) => 'an integer',
			is_float($value) => 'a number',
			is_string($value) => 'a string',
			is_array($value) => 'an array',
			default => 'an object',
		};
	}
}
