<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\PhoneNumber;

use Meraki\Schema\Comparison\Equality;
use Meraki\Schema\Field\HasParts;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\ParsedValue;
use Meraki\Schema\Field\Part as FieldPart;
use libphonenumber\PhoneNumber as LibPhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * One telephone number, as this library compares it.
 *
 * {@see ParsedValue} but deliberately **not** {@see \Meraki\Schema\Comparison\Comparable}: phone numbers
 * have no order. One is not before another, and sorting them by their digits would be inventing a
 * relationship nobody asked for.
 *
 * ### Why it cannot be left as libphonenumber's object
 *
 * `libphonenumber\PhoneNumber` carries the *raw input* alongside the parsed number, plus flags for
 * which optional pieces were present. So `==` says `0411 222 333` and `+61411222333` are different
 * numbers, when they are one number written two ways — and that is the comparison a collection of
 * contacts, or a rule matching on a number, actually wants.
 *
 * E.164 is the canonical form and the only one that settles it: it is what the number *is*, with
 * every question of spacing, national prefix and local convention already resolved.
 */
final readonly class Value implements ParsedValue, HasParts
{
	/** The parsed number, which is what every comparison and constraint reads. */
	public LibPhoneNumber $number;

	/** ISO 3166-1 alpha-2, upper-cased: the country the number was read in. */
	public string $country;

	/**
	 * A number and the country it was read in, valid **for that region** rather than valid
	 * somewhere. It is what stops an Australian number passing a field told it is a New Zealand
	 * one, and it settles the international case too: libphonenumber ignores the region when a
	 * number is already E.164, so `+61…` paired with `US` would otherwise sail through with the two
	 * halves disagreeing.
	 *
	 * A submitted record is read by {@see Input::from()}, which makes one of these only once both
	 * halves are there; {@see self::of()} is the readable way to write one by hand.
	 *
	 * @param string|null $country the country to read it in; the number's own region when left out
	 * @throws MalformedValue if the number is not a valid number in that country
	 */
	public function __construct(LibPhoneNumber $number, ?string $country = null)
	{
		$util = PhoneNumberUtil::getInstance();
		$region = $country === null ? (string) $util->getRegionCodeForNumber($number) : strtoupper($country);

		if (!$util->isValidNumberForRegion($number, $region)) {
			throw MalformedValue::of(self::class, sprintf('that is not a valid number in %s', $region));
		}

		$this->number = $number;
		$this->country = $region;
	}

	/**
	 * The readable way to write one by hand — a rule's bound, a test.
	 *
	 * @throws MalformedValue if it is not a valid number in that country
	 */
	public static function of(string $number, string $country): self
	{
		return new self(Input::numberIn($number, $country), $country);
	}

	/**
	 * Compared in E.164, so two spellings of one number are one number.
	 *
	 * The country is carried by E.164 itself — the calling code is part of it — so there is no
	 * second half to compare, unlike {@see \Meraki\Schema\Field\Money\Value}.
	 */
	public function equals(Equality $other): bool
	{
		return $other instanceof self && $this->toE164() === $other->toE164();
	}

	/**
	 * The number in E.164 — `+61411222333`.
	 *
	 * The one form that is the same everywhere, which is what makes it the right thing to store,
	 * to send to a gateway, and to compare on.
	 */
	public function toE164(): string
	{
		return PhoneNumberUtil::getInstance()->format($this->number, PhoneNumberFormat::E164);
	}

	public function __toString(): string
	{
		return $this->toE164();
	}

	/** @return class-string<Part> */
	public static function partType(): string
	{
		return Part::class;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function parts(): array
	{
		return [
			'number' => $this->toE164(),
			'country' => $this->country,
		];
	}

	/**
	 * Read the way the parts were — see {@see Input::canonicalPartValue()}.
	 */
	public function canonicalPartValue(FieldPart $part, mixed $expected): mixed
	{
		return Input::of($this)->canonicalPartValue($part, $expected);
	}
}
