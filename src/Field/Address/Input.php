<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Address;

use Meraki\Schema\Exception\BrokenInputContract;
use Meraki\Schema\Field;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\Violation;

/**
 * An address as it was submitted, whether or not it is one yet: each part as read, and the
 * {@see Value} they make once there is a country.
 *
 * The country is the one part an address cannot be without — it is what every other part is read
 * against — so an address without one is *incomplete*, naming it. Every other part may be
 * required, optional or ignored, and that is the field's to judge, of a whole address.
 *
 * | The part | Missing when | Unreadable when |
 * | --- | --- | --- |
 * | country | not sent, sent as `null`, or not text | sent, and not a country ISO 3166-1 knows |
 * | street | not sent, or sent as `null` | sent, and not a non-empty list of lines with text in each |
 * | any other | not sent, sent as `null`, or not text | sent, and holding nothing |
 *
 * Once there is a country, the parts are the value's: the country as its code and the subdivision
 * as ISO 3166-2 writes it. Before, they are kept as submitted, because there is nothing to resolve
 * a subdivision against yet.
 */
final readonly class Input implements Field\Input
{
	/** @var list<string> the lines below the locality; empty when not sent */
	public array $street;

	public ?string $dependentLocality;

	public ?string $locality;

	/** The ISO 3166-2 code once there is a country to resolve it in; as submitted before. */
	public ?string $subdivision;

	public ?string $postalCode;

	/** The ISO 3166-1 alpha-2 code, whichever spelling was submitted; `null` when not sent. */
	public ?string $countryCode;

	/** The address, once there is a country. */
	public ?Value $value;

	/** @var list<Field\Part> */
	public array $missingParts;

	/** @var list<Violation> */
	public array $violations;

	/** @param list<string> $street */
	private function __construct(
		array $street,
		?string $dependentLocality,
		?string $locality,
		?string $subdivision,
		?string $postalCode,
		?string $countryCode,
		?Value $value,
	) {
		$this->street = $street;
		$this->dependentLocality = $dependentLocality;
		$this->locality = $locality;
		$this->subdivision = $subdivision;
		$this->postalCode = $postalCode;
		$this->countryCode = $countryCode;
		$this->value = $value;
		$this->missingParts = $value === null ? [Part::Country] : [];
		$this->violations = $value === null ? [new Violation(Check::CountryRequired)] : [];
	}

	/**
	 * Reads the record a field takes.
	 *
	 * @param object{street?: list<string>|null, dependent_locality?: string|null, locality?: string|null, subdivision?: string|null, postal_code?: string|null, country?: string|null} $address
	 * @throws BrokenInputContract if it carries a key an address does not have
	 * @throws MalformedValue if a part that was sent cannot be read, or nothing in it can be
	 */
	public static function from(object $address): self
	{
		$parts = get_object_vars($address);
		$unknown = array_diff(array_keys($parts), array_keys(Value::PARTS));

		// Raised, not reported, because the parts were renamed: a port still sending `line1` or
		// `administrative_area` is a port that needs changing, and being told "street is
		// required" names the symptom while hiding the stale key that caused it.
		if ($unknown !== []) {
			throw BrokenInputContract::recordHasKeysItDoesNotAccept(Value::class, array_values($unknown), array_keys(Value::PARTS));
		}

		// Total about the *type* of a text part, as it always was: a non-string is read as
		// absent rather than refused. `street` is the exception, because a list is the whole
		// point of it — silently reading a delimited string as "no street" would lose an address
		// the submitter did give.
		$read = static function (string $key) use ($parts): ?string {
			$value = $parts[$key] ?? null;

			return is_string($value) ? self::textIn($key, $value) : null;
		};

		$street = self::streetIn($parts['street'] ?? null);
		$dependentLocality = $read('dependent_locality');
		$locality = $read('locality');
		$subdivision = $read('subdivision');
		$postalCode = $read('postal_code');
		$country = $read('country');

		if ($street === [] && $dependentLocality === null && $locality === null
			&& $postalCode === null && $subdivision === null && $country === null) {
			throw MalformedValue::of(Value::class, 'it has no parts at all');
		}

		if ($country === null) {
			return new self($street, $dependentLocality, $locality, $subdivision, $postalCode, null, null);
		}

		// A country that was *given* and is not one is unreadable, not missing: "Zorbia" is not a
		// box left empty, it is an answer nothing can use. The value refuses it.
		return self::of(new Value($country, $street, $locality, $subdivision, $postalCode, $dependentLocality));
	}

	/**
	 * The input a whole address would have been read from, so a field handed its own value reads
	 * it the way it reads anything else.
	 */
	public static function of(Value $address): self
	{
		return new self(
			$address->street,
			$address->dependentLocality,
			$address->locality,
			$address->subdivision,
			$address->postalCode,
			$address->countryCode,
			$address,
		);
	}

	/**
	 * The text, or a refusal when it holds nothing. Nothing is trimmed: there is no standard form
	 * for an address line to normalise towards, so repairing one is the port's call.
	 *
	 * @internal shared with {@see Value}, which holds its parts to the same rule
	 * @throws MalformedValue
	 */
	public static function textIn(string $part, string $given): string
	{
		if (trim($given) === '') {
			throw MalformedValue::of(Value::class, "its {$part} was given but holds nothing");
		}

		return $given;
	}

	/**
	 * The lines, each with text in it.
	 *
	 * @internal shared with {@see Value}
	 * @param array<array-key, mixed> $lines
	 * @return list<string>
	 * @throws MalformedValue
	 */
	public static function linesIn(array $lines): array
	{
		if (!array_is_list($lines)) {
			throw MalformedValue::of(Value::class, 'its street is not a list of lines');
		}

		foreach ($lines as $line) {
			if (!is_string($line)) {
				throw MalformedValue::of(Value::class, 'its street holds a line that is not text');
			}

			if (trim($line) === '') {
				throw MalformedValue::of(Value::class, 'its street holds a line with nothing in it');
			}
		}

		/** @var list<string> $lines */
		return $lines;
	}

	/**
	 * The street as submitted: no lines when it was not sent, and a refusal when it was sent as
	 * anything but a list of lines — an empty list included, which says "no street" in a way a
	 * port should not; it leaves the part out.
	 *
	 * @return list<string>
	 * @throws MalformedValue
	 */
	private static function streetIn(mixed $street): array
	{
		if ($street === null) {
			return [];
		}

		if (!is_array($street) || !array_is_list($street)) {
			throw MalformedValue::of(Value::class, 'its street is not a list of lines');
		}

		if ($street === []) {
			throw MalformedValue::of(Value::class, 'its street was given as an empty list; leave the part out instead');
		}

		return self::linesIn($street);
	}

	/** @return class-string<Part> */
	public static function partType(): string
	{
		return Part::class;
	}

	/**
	 * The parts as they are held, for a scope to resolve against. An absent street is `[]`, which
	 * is what a rule asking `isEmpty()` of it should see.
	 *
	 * @return array<string, mixed>
	 */
	public function parts(): array
	{
		$parts = [];

		foreach (Value::PARTS as $key => $property) {
			$parts[$key] = $this->{$property};
		}

		return $parts;
	}

	/**
	 * The country and subdivision as they would be stored, so a rule written in any spelling the
	 * field accepts compares as it reads — see {@see Value::canonicalPartValue()}. Before there is
	 * a country, a subdivision is kept as submitted, so the expectation is compared as written too.
	 */
	public function canonicalPartValue(Field\Part $part, mixed $expected): mixed
	{
		if ($this->value !== null) {
			return $this->value->canonicalPartValue($part, $expected);
		}

		return ($part === Part::Country && is_string($expected)) ? (Value::codeFor($expected) ?? $expected) : $expected;
	}
}
