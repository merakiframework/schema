<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\PhoneNumber;

use Meraki\Schema\Exception\BrokenInputContract;
use Meraki\Schema\Field;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\Violation;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber as LibPhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * A phone number as it was submitted, whether or not it is one yet: the number and the country to
 * read it in, and the {@see Value} they make once both are there.
 *
 * | The part | Missing when | Unreadable when |
 * | --- | --- | --- |
 * | number | not sent, or sent as `null` | sent, and not a valid number in the country |
 * | country | not sent, or sent as `null` | sent, and not text |
 *
 * A number cannot be read without its country, so a number sent with none is held as nothing yet:
 * the shape is *incomplete*, naming the country, and the number is read once there is one to read
 * it in. Whether the country is one this field takes, and whether the number is a mobile, are the
 * field's constraints, asked of a whole number.
 */
final readonly class Input implements Field\Input
{
	/** The number read in its country; `null` when not sent, or while there is no country to read it in. */
	public ?LibPhoneNumber $number;

	/** ISO 3166-1 alpha-2, upper-cased; `null` when not sent. */
	public ?string $country;

	/** The phone number, once both halves are there. */
	public ?Value $value;

	/** @var list<Part> */
	public array $missingParts;

	/** @var list<Violation> */
	public array $violations;

	/** @param list<Part> $missing */
	private function __construct(?LibPhoneNumber $number, ?string $country, array $missing, ?Value $value)
	{
		$this->number = $number;
		$this->country = $country;
		$this->missingParts = $missing;
		$this->violations = array_map(
			static fn(Part $part): Violation => new Violation($part === Part::Number ? Check::NumberRequired : Check::CountryRequired),
			$missing,
		);
		$this->value = $value;
	}

	/**
	 * Reads the record a field takes.
	 *
	 * @param object{number?: string|null, country?: string|null} $phone
	 * @throws BrokenInputContract if it carries a key a phone number does not have
	 * @throws MalformedValue if a half that was sent cannot be read
	 */
	public static function from(object $phone): self
	{
		$parts = get_object_vars($phone);
		$unknown = array_diff(array_keys($parts), Part::names());

		// Raised, not reported: a port still sending `e164` — which was a part until it stopped
		// being one — is a port that needs changing, not a request that needs a message.
		if ($unknown !== []) {
			throw BrokenInputContract::recordHasKeysItDoesNotAccept(Value::class, array_values($unknown), Part::names());
		}

		$number = $parts['number'] ?? null;
		$country = $parts['country'] ?? null;

		// A half that was sent and holds nothing is unreadable, not absent — the rule every
		// record-shaped value here follows. `''` was a decision somebody made.
		foreach (['number' => $number, 'country' => $country] as $key => $half) {
			if ($half !== null && !is_string($half)) {
				throw MalformedValue::of(Value::class, "a {$key} is a string");
			}

			if (is_string($half) && trim($half) === '') {
				throw MalformedValue::of(Value::class, "its {$key} was given but holds nothing");
			}
		}

		$missing = [];

		if ($number === null) {
			$missing[] = Part::Number;
		}

		if ($country === null) {
			$missing[] = Part::Country;
		}

		// Upper-cased because ISO 3166-1 defines the codes that way, so `au` and `AU` are one
		// country. Not trimmed: `' AU '` is not a code, and libphonenumber agrees — it refuses it.
		$region = $country === null ? null : strtoupper($country);

		if ($number === null || $region === null) {
			return new self(null, $region, $missing, null);
		}

		$read = self::numberIn($number, $region);

		return new self($read, $region, [], new Value($read, $region));
	}

	/**
	 * The input a whole number would have been read from, so a field handed its own value reads
	 * it the way it reads anything else.
	 */
	public static function of(Value $phone): self
	{
		return new self($phone->number, $phone->country, [], $phone);
	}

	/**
	 * The number read in the country, or a refusal when it is not a valid number there.
	 *
	 * @internal shared with {@see Value::of()}
	 * @throws MalformedValue
	 */
	public static function numberIn(string $number, string $country): LibPhoneNumber
	{
		$region = strtoupper($country);
		$util = PhoneNumberUtil::getInstance();

		try {
			$read = $util->parse($number, $region);
		} catch (NumberParseException) {
			throw MalformedValue::of(Value::class, sprintf('"%s" is not a phone number', $number));
		}

		if (!$util->isValidNumberForRegion($read, $region)) {
			throw MalformedValue::of(Value::class, sprintf('"%s" is not a valid number in %s', $number, $region));
		}

		return $read;
	}

	/** @return class-string<Part> */
	public static function partType(): string
	{
		return Part::class;
	}

	/**
	 * The number in E.164 once it can be read, and the country.
	 *
	 * @return array<string, mixed>
	 */
	public function parts(): array
	{
		return [
			'number' => $this->number === null
				? null
				: PhoneNumberUtil::getInstance()->format($this->number, PhoneNumberFormat::E164),
			'country' => $this->country,
		];
	}

	/**
	 * The country as it is stored: a rule written `equals('au')` is about AU. The number is
	 * compared as written.
	 */
	public function canonicalPartValue(Field\Part $part, mixed $expected): mixed
	{
		return ($part === Part::Country && is_string($expected)) ? strtoupper($expected) : $expected;
	}
}
