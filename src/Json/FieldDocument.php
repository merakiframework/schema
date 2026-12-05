<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Exception\Unwritable;
use Meraki\Schema\Field;
use Brick\DateTime\Clock;
use Brick\DateTime\TimeZoneRegion;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;

/**
 * A field as a document: its type, its name, what it was built from, and what was configured.
 *
 * ### Only what was configured
 *
 * A field is compared against a fresh one of the same type, built from the same constructor
 * arguments, and only the properties that differ are written. So a password field nobody
 * configured writes no minimum length, and the 8-character floor stays the library's to raise:
 * every stored document gets the new floor, instead of every old document going on claiming the
 * old one. docs/API.md calls this "baselines do not serialise", and this is where it is made true.
 *
 * Compared by what each value would be written as, not by identity: a fresh field holds fresh
 * objects, and two `PT1M` durations are one interval however many instances hold it.
 *
 * ### What a field is built from
 *
 * Every constructor parameter is a public property of the same name — `cases`, `allowedCountries`,
 * `template`, `source` — so the arguments are read straight off the field. A required one is always
 * written, because a reader cannot build the field without it; an optional one only when it is not
 * the default.
 *
 * Two are neither, and are never written. A clock is where *now* comes from on one machine, and the
 * reader is handed one. A card's time zone is the schema's, written once at the top of the document
 * and handed to every field that counts days.
 *
 * @internal
 */
final class FieldDocument
{
	/** Properties that are not configuration: the identity, and what is rebuilt from the rest. */
	private const NOT_CONFIGURATION = ['name', 'constraints'];

	/** Shared by every field, and written last so a document reads type-specific first. */
	private const LAST = ['optional', 'defaultValue'];

	/**
	 * @param list<string> $alwaysWritten properties a reader needs even when a fresh field would
	 *        agree, because it cannot work them out without the PHP objects behind them
	 * @return array<string, mixed>
	 * @throws Unwritable if the field's type, or something it holds, has no form in a document
	 */
	public static function of(Field $field, array $alwaysWritten = []): array
	{
		$type = Types::ofField($field);
		$document = ['type' => $type, 'name' => (string) $field->name];
		$written = self::NOT_CONFIGURATION;
		$arguments = [];

		foreach ((new ReflectionClass($field))->getConstructor()?->getParameters() ?? [] as $parameter) {
			$property = $parameter->getName();
			$written[] = $property;

			if ($property === 'name') {
				$arguments[] = $field->name;

				continue;
			}

			if (self::isFromTheSchema($parameter->getType())) {
				$arguments[] = $field->{$property};

				continue;
			}

			$value = $field->{$property};

			if ($parameter->isVariadic()) {
				array_push($arguments, ...$value);
				$document[$property] = Encode::value($value, "{$type}/{$property}");

				continue;
			}

			$arguments[] = $value;

			$default = $parameter->isOptional()
				? Encode::asText($parameter->getDefaultValue(), $property)
				: null;

			if (Encode::asText($value, $property) !== $default) {
				$document[$property] = Encode::value($value, "{$type}/{$property}");
			}
		}

		$fresh = new ($field::class)(...$arguments);
		$last = [];

		foreach ((new ReflectionClass($field))->getProperties(ReflectionProperty::IS_PUBLIC) as $reflected) {
			$property = $reflected->getName();

			if ($reflected->isStatic() || in_array($property, $written, true)) {
				continue;
			}

			$value = $reflected->getValue($field);

			if ($value instanceof Clock || $value instanceof TimeZoneRegion) {
				continue;
			}

			$unchanged = Encode::asText($value, $property)
				=== Encode::asText($reflected->getValue($fresh), $property);

			if ($unchanged && !in_array($property, $alwaysWritten, true)) {
				continue;
			}

			$encoded = Encode::value($value, "{$type}/{$property}");

			if (in_array($property, self::LAST, true)) {
				$last[$property] = $encoded;
			} else {
				$document[$property] = $encoded;
			}
		}

		foreach (self::LAST as $property) {
			if (array_key_exists($property, $last)) {
				$document[$property] = $last[$property];
			}
		}

		return $document;
	}

	/**
	 * A clock or a time zone: what the schema hands a field, rather than what the field was
	 * configured with.
	 */
	private static function isFromTheSchema(?ReflectionType $type): bool
	{
		if (!$type instanceof ReflectionNamedType) {
			return false;
		}

		return is_a($type->getName(), Clock::class, true) || is_a($type->getName(), TimeZoneRegion::class, true);
	}
}
