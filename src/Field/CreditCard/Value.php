<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\CreditCard;

use Meraki\Schema\Comparison\Equality;
use Meraki\Schema\Field\HasParts;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\ParsedValue;
use Meraki\Schema\Field\Part as FieldPart;
use Brick\DateTime\LocalDate;
use SensitiveParameter;

/**
 * One payment card, held whole: a number and an expiry always, a name and a security code when
 * they were given.
 *
 * A card without its number or expiry is not a card yet, and is never one of these: a submitted
 * record is read by {@see Input}, which reports the missing parts and makes a value only once both
 * are there. So nothing that is handed a card has to ask whether it has a number.
 *
 * ### Two things this deliberately does not do
 *
 * It does not store the card. This is a validation value object — it exists for the length of one
 * request, and nothing here belongs in a log, a session or a database. Handling a real card number
 * is PCI DSS territory; the point of checking the Luhn digit here is to catch a typo before a
 * processor does, not to become a place cards live.
 *
 * Nor does it hide the number from its own consumer. Something downstream has to send the card to a
 * processor, so masking here would only mean that code reaching past this object for the real
 * thing. {@see self::lastFourDigits()} is there for display; the guard that matters is
 * `#[SensitiveParameter]`, which keeps the number out of a stack trace without keeping it from the
 * caller. There is deliberately no `__toString()`: a card number is not something to print by
 * accident, and that is exactly what stringifying invites.
 *
 * It does not guess the network. A number beginning `4` is probably a Visa, and "probably" is not
 * a thing to validate against — the ranges move, and the processor is the authority.
 */
final readonly class Value implements ParsedValue, HasParts
{
	/**
	 * The PAN with its grouping removed.
	 *
	 * No `#[SensitiveParameter]`: the attribute targets parameters, and PHP refuses it on a
	 * property. The secrecy this type does carry is in what it withholds — there is no
	 * `__toString()`, and no masking either, because a consumer may legitimately need the digits.
	 */
	public string $number;

	/** The last day of the stated month. */
	public LocalDate $expiry;

	/** The cardholder's name as printed, or null when it was not given. */
	public ?string $name;

	/** The security code, or null when it was not given — plenty of flows never ask for one. */
	public ?string $securityCode;

	/**
	 * The parts, already read. A submitted record is read by {@see Input::from()};
	 * {@see self::of()} is the readable way to write one by hand.
	 *
	 * The number's grouping is removed, because ISO/IEC 7812 says a PAN is digits and the spaces
	 * people type it with are a display convention. Whether what is left is a card number is the
	 * field's `numberFormat` to say.
	 *
	 * @throws MalformedValue if a part holds nothing
	 */
	public function __construct(
		#[SensitiveParameter] string $number,
		LocalDate $expiry,
		?string $name = null,
		#[SensitiveParameter] ?string $securityCode = null,
	) {
		$this->number = Input::numberIn($number);
		$this->expiry = $expiry;
		$this->name = $name === null ? null : Input::textIn('name', $name);
		$this->securityCode = $securityCode === null ? null : Input::textIn('security_code', $securityCode);
	}

	/**
	 * The readable way to write one by hand — a rule's bound, a test.
	 *
	 * @throws MalformedValue if the expiry is not a month, or a part holds nothing
	 */
	public static function of(
		#[SensitiveParameter] string $number,
		string $expiry,
		?string $name = null,
		#[SensitiveParameter] ?string $securityCode = null,
	): self {
		return new self($number, Input::expiryIn($expiry), $name, $securityCode);
	}

	/**
	 * The same card: number, expiry and holder.
	 *
	 * The security code is deliberately left out. It is not part of what identifies a card — it is
	 * a per-transaction proof, it may not have been asked for at all, and two entries of one card
	 * that differ only in whether the code was captured are still one card. Including it would make
	 * a collection accept the same card twice.
	 *
	 * The number is compared in full, having already had its spacing stripped on the way in, so
	 * `4014 1828 2909 8807` and `4014182829098807` are one card.
	 */
	public function equals(Equality $other): bool
	{
		return $other instanceof self
			&& $this->number === $other->number
			&& $this->name === $other->name
			&& $this->expiry->isEqualTo($other->expiry);
	}

	/**
	 * The last four digits, which is the most of a card number anything should ever show.
	 */
	public function lastFourDigits(): ?string
	{
		return strlen($this->number) < 4 ? null : substr($this->number, -4);
	}

	/**
	 * Whether this holds a number, an expiry and a name: everything printed on the front of a
	 * card. The security code is left out because plenty of flows never ask for one, and a card
	 * always has its number and expiry, so this is whether it has the name.
	 *
	 * A fact about this card, not about what a field asks for: whether a name is required is the
	 * field's to say, and by default it is not.
	 */
	public function isComplete(): bool
	{
		return $this->name !== null;
	}

	/** @return class-string<Part> */
	public static function partType(): string
	{
		return Part::class;
	}

	/**
	 * The expiry as an {@see Expiry}, which a rule can compare and order; a bare `LocalDate` it
	 * could do neither with. {@see self::$expiry} is still the `LocalDate`.
	 *
	 * @return array<string, mixed>
	 */
	public function parts(): array
	{
		return [
			'number' => $this->number,
			'expiry' => new Expiry($this->expiry),
			'name' => $this->name,
			'security_code' => $this->securityCode,
		];
	}

	/**
	 * Nothing here is canonicalised, so a rule compares against exactly what it was written
	 * with. {@see \Meraki\Schema\Field\Address\Value::canonicalPartValue()} is the one that
	 * has work to do.
	 */
	public function canonicalPartValue(FieldPart $part, mixed $expected): mixed
	{
		return $expected;
	}
}
