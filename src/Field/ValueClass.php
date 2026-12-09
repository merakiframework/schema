<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Field;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * What a field parses to, read off its own `parse()` signature.
 *
 * Every field declares a return type on `parse()` — that is the contract
 * {@see Definition::parse()} exists to enforce — so the class of a field's value is a fact about
 * the field, knowable without a request. Two things need it before any value exists:
 * {@see \Meraki\Schema\ScopeResolver} checks a {@see \Meraki\Schema\PartScope} when the rule is
 * *written*, and {@see \Meraki\Schema\Message\Set} decides whether a field's messages are grouped
 * by part before it knows whether anything failed.
 *
 * Both used to reach for reflection themselves. Having one of them own it meant the other either
 * duplicated the cache or asked the wrong question, and "does this field have parts" is not a
 * question about scopes.
 */
final class ValueClass
{
	/** @var array<class-string, class-string|null> */
	private static array $cache = [];

	/**
	 * The class of a field's value, or `null` when it does not name one.
	 *
	 * What `parse()` returns — or, when that is an {@see Input}, what the input's `$value` is
	 * declared as: a money field reads a `Money\Input` and holds a `Money\Value`, and the value is
	 * what a rule compares and orders.
	 *
	 * @return class-string|null
	 */
	public static function of(Field $field): ?string
	{
		$read = self::readOf($field);

		return ($read !== null && is_a($read, Input::class, true)) ? self::valueOfInput($read) : $read;
	}

	/**
	 * The class of the input a field reads its parts into, or `null` for a field whose value is
	 * one thing.
	 *
	 * @return class-string<Input>|null
	 */
	public static function inputOf(Field $field): ?string
	{
		$read = self::readOf($field);

		return ($read !== null && is_a($read, Input::class, true)) ? $read : null;
	}

	/**
	 * What a field's `parse()` is declared to return.
	 *
	 * @return class-string|null
	 */
	private static function readOf(Field $field): ?string
	{
		$key = $field::class;

		if (!array_key_exists($key, self::$cache)) {
			self::$cache[$key] = self::read($field);
		}

		return self::$cache[$key];
	}

	/**
	 * Whether the field's value is made of named parts — an address, a card, a money amount —
	 * rather than being one thing.
	 */
	public static function hasParts(Field $field): bool
	{
		return self::partTypeOf($field) !== null;
	}

	/**
	 * The enum naming the field's value's parts, or null when its value is one thing.
	 *
	 * Read off the input where there is one, which has every part a value has.
	 *
	 * @return class-string<Part>|null
	 */
	public static function partTypeOf(Field $field): ?string
	{
		$class = self::readOf($field);

		return ($class !== null && is_a($class, HasParts::class, true)) ? $class::partType() : null;
	}

	/**
	 * Every part the field's value has, in the order the value declares them; empty when it has
	 * none.
	 *
	 * @return list<Part>
	 */
	public static function partsOf(Field $field): array
	{
		$type = self::partTypeOf($field);

		return $type === null ? [] : $type::cases();
	}

	/**
	 * Every part the field's value has, named as it arrives, in the order the value declares them;
	 * empty when it has none.
	 *
	 * @return list<string>
	 */
	public static function partNamesOf(Field $field): array
	{
		$type = self::partTypeOf($field);

		return $type === null ? [] : $type::names();
	}

	/**
	 * The case a part name stands for in the field's value, or null when the value has no such
	 * part — or no parts at all.
	 *
	 * A path read from a document names its part as text, so this is where that text becomes the
	 * case code would have written.
	 */
	public static function partOf(Field $field, string $name): ?Part
	{
		$type = self::partTypeOf($field);

		return $type === null ? null : $type::tryFrom($name);
	}

	/**
	 * What an input's `$value` is declared as: the value class it narrows the interface's
	 * `?ParsedValue` to.
	 *
	 * @param class-string<Input> $input
	 * @return class-string|null
	 */
	private static function valueOfInput(string $input): ?string
	{
		$declared = (new ReflectionProperty($input, 'value'))->getType();

		return ($declared instanceof ReflectionNamedType && !$declared->isBuiltin()) ? $declared->getName() : null;
	}

	/** @return class-string|null */
	private static function read(Field $field): ?string
	{
		// A field is free to implement Field directly and never declare parse() at all. That is a
		// field with no parsed value to speak of, not a broken one, so it answers "no class"
		// rather than raising.
		if (!method_exists($field, 'parse')) {
			return null;
		}

		$returns = (new ReflectionMethod($field, 'parse'))->getReturnType();

		return ($returns instanceof ReflectionNamedType && !$returns->isBuiltin())
			? $returns->getName()
			: null;
	}
}
