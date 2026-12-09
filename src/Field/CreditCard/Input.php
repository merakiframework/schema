<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\CreditCard;

use Meraki\Schema\Exception\BrokenInputContract;
use Meraki\Schema\Field;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\Violation;
use Brick\DateTime\LocalDate;
use SensitiveParameter;

/**
 * A card as it was submitted, whether or not it is one yet: each part as read, and the
 * {@see Value} they make once the number and the expiry are both there.
 *
 * | The part | Missing when | Unreadable when |
 * | --- | --- | --- |
 * | number | not sent, sent as `null`, or not text | sent, and holding nothing |
 * | expiry | not sent, sent as `null`, or not text | sent, and not a month |
 * | name | not sent, sent as `null`, or not text | sent, and holding nothing |
 * | security code | not sent, sent as `null`, or not text | sent, and holding nothing |
 *
 * Only the number and the expiry make the shape *incomplete* when missing; a missing name or
 * security code is the field's to judge, because whether it is wanted is the author's to say.
 * Whether the number is a card number, and whether the card has expired, are constraints too,
 * asked of a whole card.
 */
final readonly class Input implements Field\Input
{
	/** The PAN with its grouping removed; `null` when not sent. */
	public ?string $number;

	/** The last day of the stated month; `null` when not sent. */
	public ?LocalDate $expiry;

	/** The cardholder's name as printed; `null` when not sent. */
	public ?string $name;

	/** The security code; `null` when not sent. */
	public ?string $securityCode;

	/** The card, once the number and the expiry are both there. */
	public ?Value $value;

	/** @var list<Part> */
	public array $missingParts;

	/** @var list<Violation> */
	public array $violations;

	private function __construct(
		#[SensitiveParameter] ?string $number,
		?LocalDate $expiry,
		?string $name,
		#[SensitiveParameter] ?string $securityCode,
	) {
		$missing = [];

		if ($number === null) {
			$missing[] = Part::Number;
		}

		if ($expiry === null) {
			$missing[] = Part::Expiry;
		}

		$this->number = $number;
		$this->expiry = $expiry;
		$this->name = $name;
		$this->securityCode = $securityCode;
		$this->missingParts = $missing;
		$this->violations = array_map(
			static fn(Part $part): Violation => new Violation($part === Part::Number ? Check::NumberRequired : Check::ExpiryRequired),
			$missing,
		);
		$this->value = ($number !== null && $expiry !== null) ? new Value($number, $expiry, $name, $securityCode) : null;
	}

	/**
	 * Reads the record a field takes.
	 *
	 * @param object{number?: string|null, expiry?: string|null, name?: string|null, security_code?: string|null} $card
	 * @throws BrokenInputContract if it carries a key a card does not have
	 * @throws MalformedValue if a part that was sent cannot be read, or nothing in it can be
	 */
	public static function from(#[SensitiveParameter] object $card): self
	{
		$parts = get_object_vars($card);
		$unknown = array_diff(array_keys($parts), Part::names());

		// Raised, not reported. Only the key *names* reach the message — never a value, on a
		// type where a value is a card number.
		if ($unknown !== []) {
			throw BrokenInputContract::recordHasKeysItDoesNotAccept(Value::class, array_values($unknown), Part::names());
		}

		// Absent or not text is null. A part that was *sent* and holds nothing is unreadable rather
		// than absent — the rule every record-shaped value here follows — because `''` was a
		// decision somebody made, and reading it as "no expiry" would make a blank box the same as
		// one never shown. Nothing is trimmed beyond that; repairing input is the port's job.
		$text = static function (string $key) use ($parts): ?string {
			$value = $parts[$key] ?? null;

			return is_string($value) ? self::textIn($key, $value) : null;
		};

		$number = $text('number');
		$expiry = $text('expiry');
		$name = $text('name');
		$securityCode = $text('security_code');

		// Nothing readable in it at all is not a card with its parts missing; it is not a card.
		if ($number === null && $expiry === null && $name === null && $securityCode === null) {
			throw MalformedValue::of(Value::class, 'it has no number, expiry, name or security code');
		}

		return new self(
			$number === null ? null : self::numberIn($number),
			$expiry === null ? null : self::expiryIn($expiry),
			$name,
			$securityCode,
		);
	}

	/**
	 * The input a whole card would have been read from, so a field handed its own value reads it
	 * the way it reads anything else.
	 */
	public static function of(#[SensitiveParameter] Value $card): self
	{
		return new self($card->number, $card->expiry, $card->name, $card->securityCode);
	}

	/**
	 * The text, or a refusal when it holds nothing.
	 *
	 * @internal shared with {@see Value}, which holds its parts to the same rule
	 * @throws MalformedValue
	 */
	public static function textIn(string $part, #[SensitiveParameter] string $given): string
	{
		if (trim($given) === '') {
			throw MalformedValue::of(Value::class, "its {$part} was given but holds nothing");
		}

		return $given;
	}

	/**
	 * The number with its grouping removed. ISO/IEC 7812 says a PAN is digits, so the spaces people
	 * type it with are a display convention rather than part of the number.
	 *
	 * @internal shared with {@see Value}
	 * @throws MalformedValue if it holds nothing
	 */
	public static function numberIn(#[SensitiveParameter] string $given): string
	{
		return (string) preg_replace('/\s+/', '', self::textIn('number', $given));
	}

	/**
	 * The last day of the month written, or a refusal when it is not a month.
	 *
	 * @internal shared with {@see Value::of()}
	 * @throws MalformedValue
	 */
	public static function expiryIn(string $given): LocalDate
	{
		return Expiry::tryFrom(self::textIn('expiry', $given))?->date
			?? throw MalformedValue::of(Value::class, sprintf('"%s" is not an expiry date', $given));
	}

	/** @return class-string<Part> */
	public static function partType(): string
	{
		return Part::class;
	}

	/**
	 * The expiry as an {@see Expiry}, which a rule can compare and order; a bare `LocalDate` it
	 * could do neither with.
	 *
	 * @return array<string, mixed>
	 */
	public function parts(): array
	{
		return [
			'number' => $this->number,
			'expiry' => $this->expiry === null ? null : new Expiry($this->expiry),
			'name' => $this->name,
			'security_code' => $this->securityCode,
		];
	}

	/**
	 * Nothing here is canonicalised beyond the number's grouping, which a rule about a number is
	 * not written with, so a rule compares against exactly what it was written with.
	 */
	public function canonicalPartValue(Field\Part $part, mixed $expected): mixed
	{
		return $expected;
	}
}
