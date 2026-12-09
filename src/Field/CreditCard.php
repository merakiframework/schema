<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\AtomicField;
use Meraki\Schema\Exception\InvalidConfiguration;
use Meraki\Schema\Field\CreditCard\Expiry;
use Meraki\Schema\Field\CreditCard\Input;
use Meraki\Schema\Field\CreditCard\Value;
use Meraki\Schema\Field\Part as FieldPart;
use Meraki\Schema\FieldName;
use Meraki\Schema\Rule\Matcher;
use Meraki\Schema\ValueScope;
use Brick\DateTime\Clock;
use Brick\DateTime\Clock\SystemClock;
use Brick\DateTime\Instant;
use Brick\DateTime\LocalDate;
use Brick\DateTime\TimeZoneRegion;
use SensitiveParameter;

/**
 * A payment card, held as one {@see Value}.
 *
 * A number and an expiry are always required: they are what a processor charges. The name and the
 * security code are optional unless the author says otherwise, because plenty of flows ask for
 * neither — a stored card being re-authorised, a terminal reading the chip, a processor that takes
 * the name from the account. {@see self::makePartRequired()}, {@see self::makePartOptional()} and
 * {@see self::ignorePart()} say how present each of those two is; an ignored one is thrown away
 * before the card is read, so it is judged on nothing.
 *
 * ### What this checks, and what it cannot
 *
 * The Luhn digit (ISO/IEC 7812-1), which every card number carries. A number failing it is not a
 * card number, so catching it here saves a round trip and gives the user a better message than a
 * processor's decline code. What it cannot tell you is whether the card *exists*, has funds, or has
 * been reported stolen — only the processor knows that, and this is deliberately not an attempt to
 * guess. It also does not identify the network: a leading `4` is probably a Visa, "probably" is not
 * something to validate against, and the ranges move.
 *
 * **Nothing here should be stored.** The value object lives for one request. Holding a real card
 * number is PCI DSS territory, and `#[SensitiveParameter]` keeps it out of a stack trace for that
 * reason — without keeping it from the consumer, who has a processor to talk to.
 *
 * ### Why it holds a clock
 *
 * "Has this expired" needs *now*, and a field is built once and shared across every request that
 * follows. So it holds a *source* of the instant rather than an instant: a {@see SystemClock} is
 * stateless and safe to share, whereas reading the date once into a property would be the
 * shared-mutable-state defect all over again — and would start rejecting valid cards the day after
 * the schema was built.
 *
 * ### Why it holds a time zone
 *
 * A clock gives an instant, and an instant is two different days depending on where you stand: the
 * evening of a card's last valid day in New York is already the next morning in UTC. So the field
 * counts days in a zone it was given — the schema's, when the schema builds it — and there is no
 * default, because a default is a choice of zone nobody made.
 *
 * @extends AtomicField<array<string, mixed>|Value|null>
 * @implements HasPartPresence<CreditCard\Part>
 */
final readonly class CreditCard extends AtomicField implements HasPartPresence
{
	/** ISO/IEC 7812 allows 8 to 19 digits; no issuer in use is below 13. */
	private const NUMBER_PATTERN = '/^\d{13,19}$/';

	/** Three digits, or four for American Express. */
	private const SECURITY_CODE_PATTERN = '/^\d{3,4}$/';

	/**
	 * How far ahead an expiry can plausibly be, in years.
	 *
	 * Issuers work to three to five, so twenty is far outside anything real and is meant to be:
	 * this catches a typo, not an unusual card. `2099` is a slipped keystroke, and telling someone
	 * their expiry looks wrong beats sending it to a processor that will decline it.
	 *
	 * A baseline rather than configuration, so it is not something an author can helpfully get
	 * wrong. If a card genuinely runs longer than this, the ceiling is the thing to revisit.
	 */
	private const MAX_YEARS_AHEAD = 20;

	/**
	 * Whether the card must not already have expired. Off by default: a form capturing a card for
	 * later reference is not the same as one about to charge it.
	 */
	public bool $mustExpireInFuture;

	/**
	 * Where *now* comes from.
	 *
	 * A *source* of the instant, never an instant. {@see SystemClock} is stateless and safe on a
	 * definition shared across requests, whereas reading the date once into a property would be
	 * the shared-state defect all over again — and would start rejecting valid cards the day after
	 * the schema was built.
	 *
	 * In the constructor rather than on {@see self::mustExpireInFuture()}, which is where it used
	 * to live. Two reasons it moved: `expiryWithinReach` needs one too and is not optional, so
	 * "only the rule that wants a clock holds one" stopped being true; and a schema can now
	 * declare a clock once for every field it builds, which needs somewhere on the field to put it
	 * that does not depend on which rules were switched on.
	 */
	public Clock $clock;

	/**
	 * Where days are counted, so that "today" is the day it is for the people the schema is for.
	 */
	public TimeZoneRegion $timeZone;

	/**
	 * What the author, and any rule, said about how present the name and the security code are.
	 * **Nothing by default**, so both are optional.
	 *
	 * @var PartPresence<CreditCard\Part>
	 */
	public PartPresence $partPresence;

	public function __construct(
		public FieldName $name,
		TimeZoneRegion $timeZone,
		?Clock $clock = null,
	) {
		parent::__construct();

		$this->mustExpireInFuture = self::initially(false);
		$this->partPresence = self::initially(PartPresence::none(CreditCard\Part::class));
		$this->timeZone = $timeZone;
		$this->clock = $clock ?? new SystemClock();
		$this->constraints = $this->defineConstraints();
	}

	/**
	 * Requires the card not to have expired already, judged against this field's clock in its time
	 * zone.
	 *
	 * Off by default: a form capturing a card for later reference is not the same as one about to
	 * charge it.
	 */
	public function mustExpireInFuture(): static
	{
		return $this->with(['mustExpireInFuture' => true]);
	}

	/**
	 * Requires the name or the security code.
	 *
	 * @throws InvalidConfiguration for the number or the expiry, which are always required
	 */
	public function makePartRequired(CreditCard\Part $part): static
	{
		return $this->withPresence($part, Presence::Required);
	}

	/**
	 * Accepts the name or the security code, and judges it when it is given. Both are optional
	 * already, so this undoes the other two.
	 *
	 * @throws InvalidConfiguration for the number or the expiry, which are always required
	 */
	public function makePartOptional(CreditCard\Part $part): static
	{
		return $this->withPresence($part, Presence::Optional);
	}

	/**
	 * Throws the name or the security code away before the card is read, so it is judged on
	 * nothing — for a flow that has no use for it and would rather not hold it.
	 *
	 * @throws InvalidConfiguration for the number or the expiry, which are always required
	 */
	public function ignorePart(CreditCard\Part $part): static
	{
		return $this->withPresence($part, Presence::Ignored);
	}

	/**
	 * How present the part is: always required for the number and the expiry, and otherwise what
	 * the author or a rule said, or optional. Nothing about a card depends on its value, so this
	 * is never null.
	 *
	 * @param CreditCard\Part $part
	 * @throws InvalidConfiguration if the part is not a card's
	 */
	public function presenceOf(FieldPart $part, ?ParsedValue $value = null): Presence
	{
		if (!$part instanceof CreditCard\Part) {
			throw InvalidConfiguration::partBelongsToAnotherValue($part, CreditCard\Part::class);
		}

		if ($part->isEssential()) {
			return Presence::Required;
		}

		return $this->partPresence->of($part) ?? Presence::Optional;
	}

	/**
	 * What a rule may ask about this field: no string form, deliberately — see Field\CreditCard\Value.
	 *
	 * @see \Meraki\Schema\Rule\Matcher for the four sets and why a field declares one
	 */
	public function when(): Matcher\Basic
	{
		return new Matcher\Basic(ValueScope::of($this->name));
	}

	/**
	 * The expiry and the name, which are what the user typed and can be shown again. The number
	 * and the security code have to be typed again, which is how every payment form already
	 * behaves.
	 *
	 * Only a record can be taken apart. Anything else that arrived — a bare string, a list — was
	 * meant to be a card and may well be its number, so nothing of it is repeated. The submission
	 * itself is left alone: this builds a copy.
	 */
	public function redact(#[SensitiveParameter] mixed $given): ?object
	{
		$parts = match (true) {
			$given instanceof Value => $given->parts(),
			is_object($given) => get_object_vars($given),
			default => null,
		};

		if ($parts === null) {
			return null;
		}

		unset($parts['number'], $parts['security_code']);

		return (object) array_map(
			static fn(mixed $part): mixed => $part instanceof Expiry ? (string) $part : $part,
			$parts,
		);
	}

	/**
	 * @param object|Value $value a record of the card's parts, or a {@see Value} already built
	 */
	protected function parse(#[SensitiveParameter] mixed $value): Input
	{
		if ($value instanceof Value) {
			return Input::of($this->withoutIgnoredParts($value));
		}

		// An object is a record; an array is a list. A card has named parts, so it arrives as
		// the former — see Definition::recordIn().
		if (!is_object($value)) {
			throw MalformedValue::of(Value::class, 'a card is submitted as a record with a number, an expiry, a name and a security code');
		}

		// The input reads each part and says which of the number and expiry did not arrive; the
		// lifecycle reports that as an incomplete card.
		//
		// An ignored part is taken out first, so a part nobody wanted cannot make the card
		// unreadable.
		$ignored = [];

		foreach (CreditCard\Part::cases() as $part) {
			if ($this->presenceOf($part) === Presence::Ignored) {
				$ignored[(string) $part->value] = true;
			}
		}

		return Input::from((object) array_diff_key(get_object_vars($value), $ignored));
	}


	/**
	 * Each part's own question, named for the part it is about.
	 *
	 * The mandatory parts report here rather than through the shape check so a form can mark the
	 * field that is actually missing — a shape failure would only be able to say "that is not a
	 * card".
	 */
	protected function defineConstraints(): Constraint\Set
	{
		return new Constraint\Set(
			// A card without its number or expiry is incomplete, which is the shape's to report, so
			// only the parts whose presence the author decides are required here. A part that was
			// sent and cannot be read is a shape failure instead, as a bad amount is on Money.
			$this->requirement(CreditCard\Check::NameRequired),
			new Constraint(CreditCard\Check::NumberFormat, $this->hasAWellFormedNumber(...), null),
			new Constraint(CreditCard\Check::NumberChecksum, $this->passesLuhn(...), null),
			// The bound is the instant it was judged against, so a message can say what "expired"
			// was measured from rather than only that it was. Per request, because that is what a
			// clock means.
			new Constraint(
				CreditCard\Check::ExpiryInFuture,
				$this->hasNotExpired(...),
				null,
				fn(mixed $value): string => (string) $this->evaluatedAt(),
				timeRelative: true,
			),
			new Constraint(
				CreditCard\Check::ExpiryWithinReach,
				$this->expiresWithinReach(...),
				self::MAX_YEARS_AHEAD,
				timeRelative: true,
			),
			$this->requirement(CreditCard\Check::SecurityCodeRequired),
			new Constraint(CreditCard\Check::SecurityCodeFormat, $this->hasAWellFormedSecurityCode(...), null),
		);
	}

	/**
	 * Asks this field's clock what today is, where the field counts days.
	 *
	 * A method rather than a property because the answer can change between two reads — which is
	 * the whole reason a clock is held instead of a date. Named to say it goes and finds out.
	 */
	public function determineToday(): LocalDate
	{
		return LocalDate::now($this->timeZone, $this->clock);
	}

	protected function evaluatedAt(): Instant
	{
		return $this->clock->getTime();
	}

	private function hasAWellFormedNumber(Value $card): ?bool
	{
		return preg_match(self::NUMBER_PATTERN, $card->number) === 1;
	}

	/**
	 * Skipped when the number is not yet in a state the checksum can speak to — `numberFormat`
	 * reports that, and two failures for one mistake is one too many.
	 */
	private function passesLuhn(Value $card): ?bool
	{
		if (!$this->hasAWellFormedNumber($card)) {
			return null;
		}

		$sum = 0;
		$double = false;

		// Right to left: double every second digit, and cast a resulting 10-18 back down by
		// subtracting nine, which is the same as summing its two digits.
		for ($i = strlen($card->number) - 1; $i >= 0; $i--) {
			$digit = (int) $card->number[$i];

			if ($double) {
				$digit *= 2;

				if ($digit > 9) {
					$digit -= 9;
				}
			}

			$sum += $digit;
			$double = !$double;
		}

		return $sum % 10 === 0;
	}

	/**
	 * Whether the part is there, asked only where it is required.
	 *
	 * Absent and `null` both fail; one that was sent and cannot be read never reaches here,
	 * because the value refuses it. So this asks one question, and the part it names is the
	 * input a form should mark. A part that is optional or ignored leaves it unanswered, and its
	 * bound says whether the part is required.
	 */
	private function requirement(CreditCard\Check $check): Constraint
	{
		$part = $check->part();
		$required = $this->presenceOf($part) === Presence::Required;

		return new Constraint(
			$check,
			static fn(Value $card): ?bool => $required ? ($card->parts()[$part->value] ?? null) !== null : null,
			$required,
		);
	}

	/**
	 * @throws InvalidConfiguration for the number or the expiry, which are always required
	 */
	private function withPresence(CreditCard\Part $part, Presence $presence): static
	{
		if ($part->isEssential()) {
			throw InvalidConfiguration::partIsEssential((string) $part->value, 'a card');
		}

		return $this->with(['partPresence' => $this->partPresence->with($part, $presence)]);
	}

	/**
	 * A card built in code goes through the same door as one submitted: an ignored part does not
	 * reach the constraints either way.
	 */
	private function withoutIgnoredParts(#[SensitiveParameter] Value $card): Value
	{
		if ($this->partPresence->ignored() === []) {
			return $card;
		}

		// The number and expiry are essential, so never ignored; only the name and code can be.
		$ignored = $this->partPresence->ignored();

		return new Value(
			$card->number,
			$card->expiry,
			in_array(CreditCard\Part::Name, $ignored, true) ? null : $card->name,
			in_array(CreditCard\Part::SecurityCode, $ignored, true) ? null : $card->securityCode,
		);
	}

	/**
	 * Skipped unless asked for. A card always has an expiry by the time this is asked: one that
	 * did not arrive makes the card incomplete, and one that cannot be read makes it unreadable.
	 */
	private function hasNotExpired(Value $card): ?bool
	{
		if (!$this->mustExpireInFuture) {
			return null;
		}

		// The expiry is the last day of its month, so a card is good *through* that date.
		return $card->expiry->isAfterOrEqualTo($this->determineToday());
	}

	/**
	 * Whether the expiry is close enough to now to be a real card.
	 *
	 * Always asked, unlike {@see self::hasNotExpired()}: a field capturing a card for later still
	 * wants to know that `2099` was a typo.
	 */
	private function expiresWithinReach(Value $card): bool
	{
		return $card->expiry->isBeforeOrEqualTo($this->determineToday()->plusYears(self::MAX_YEARS_AHEAD));
	}


	/**
	 * Skipped when none was given: `securityCodeRequired` says whether one had to be.
	 */
	private function hasAWellFormedSecurityCode(Value $card): ?bool
	{
		if ($card->securityCode === null) {
			return null;
		}

		return preg_match(self::SECURITY_CODE_PATTERN, $card->securityCode) === 1;
	}
}
