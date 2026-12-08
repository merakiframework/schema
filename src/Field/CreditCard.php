<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\AtomicField;
use Meraki\Schema\Field\CreditCard\Value;
use Meraki\Schema\FieldName;
use Meraki\Schema\Rule\Matcher;
use Meraki\Schema\ValueScope;
use Brick\DateTime\Clock;
use Brick\DateTime\Clock\SystemClock;
use Brick\DateTime\Instant;
use Brick\DateTime\LocalDate;
use Brick\DateTime\TimeZoneRegion;
use Closure;
use SensitiveParameter;

/**
 * A payment card, held as one {@see Value}.
 *
 * A number, an expiry and a name are required; the security code is not, because plenty of flows
 * never ask for one — a stored card being re-authorised, or a terminal reading the chip.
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
 */
final readonly class CreditCard extends AtomicField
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

	public function __construct(
		public FieldName $name,
		TimeZoneRegion $timeZone,
		?Clock $clock = null,
	) {
		parent::__construct();

		$this->mustExpireInFuture = self::initially(false);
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
			static fn(mixed $part): mixed => $part instanceof LocalDate ? (string) $part : $part,
			$parts,
		);
	}

	/**
	 * @param object|Value $value a record of the card's parts, or a {@see Value} already built
	 */
	protected function parse(#[SensitiveParameter] mixed $value): Value
	{
		if ($value instanceof Value) {
			return $value;
		}

		// An object is a record; an array is a list. A card has named parts, so it arrives as
		// the former — see Definition::recordIn().
		if (!is_object($value)) {
			throw MalformedValue::of(Value::class, 'a card is submitted as a record with a number, an expiry, a name and a security code');
		}

		// Whether a card with nothing in it is a card is the value's question now, and it
		// answers no. A *partly* filled one still is, so it gets past and the required-part
		// constraints say which halves are missing.
		return new Value($value);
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
			// A part that was not sent is named, so a form marks the box. A part that was sent
			// and cannot be read is a shape failure instead, as a bad amount is on Money — the
			// value refuses it, and there is no half-readable card to report against.
			new Constraint('numberRequired', $this->hasA('number'), true, CreditCard\Part::Number),
			new Constraint('expiryRequired', $this->hasA('expiry'), true, CreditCard\Part::Expiry),
			new Constraint('nameRequired', $this->hasA('name'), true, CreditCard\Part::Name),
			new Constraint('numberFormat', $this->hasAWellFormedNumber(...), null, CreditCard\Part::Number),
			new Constraint('numberChecksum', $this->passesLuhn(...), null, CreditCard\Part::Number),
			// The bound is the instant it was judged against, so a message can say what "expired"
			// was measured from rather than only that it was. Per request, because that is what a
			// clock means.
			new Constraint(
				'expiryInFuture',
				$this->hasNotExpired(...),
				null,
				CreditCard\Part::Expiry,
				fn(mixed $value): string => (string) $this->evaluatedAt(),
				timeRelative: true,
			),
			new Constraint(
				'expiryWithinReach',
				$this->expiresWithinReach(...),
				self::MAX_YEARS_AHEAD,
				CreditCard\Part::Expiry,
				timeRelative: true,
			),
			new Constraint('securityCodeFormat', $this->hasAWellFormedSecurityCode(...), null, CreditCard\Part::SecurityCode),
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
		// Skipped rather than failed when there is none: `numberRequired` reports that, and
		// saying "this is not a card number" about a box nobody filled in is the wrong sentence.
		return $card->number === null ? null : preg_match(self::NUMBER_PATTERN, $card->number) === 1;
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
		for ($i = strlen((string) $card->number) - 1; $i >= 0; $i--) {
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
	 * Whether the part is there at all.
	 *
	 * Absent and `null` both fail; one that was sent and cannot be read never reaches here,
	 * because the value refuses it. So this asks one question, and the part it names is the
	 * input a form should mark.
	 *
	 * @return Closure(Value): bool
	 */
	private function hasA(string $part): Closure
	{
		return static fn(Value $card): bool => ($card->parts()[$part] ?? null) !== null;
	}

	/**
	 * Skipped unless asked for, and skipped when there is no expiry to judge — `expiryRequired`
	 * reports an absent one, and an expiry that was given and cannot be read never gets this far:
	 * the value refuses it, so the whole card is unreadable.
	 */
	private function hasNotExpired(Value $card): ?bool
	{
		if (!$this->mustExpireInFuture || $card->expiry === null) {
			return null;
		}

		// The expiry is the last day of its month, so a card is good *through* that date.
		return $card->expiry->isAfterOrEqualTo($this->determineToday());
	}

	/**
	 * Whether the expiry is close enough to now to be a real card.
	 *
	 * Always asked, unlike {@see self::hasNotExpired()}: a field capturing a card for later still
	 * wants to know that `2099` was a typo. Skipped only when there is no expiry to judge, which
	 * `expiryRequired` reports instead.
	 */
	private function expiresWithinReach(Value $card): ?bool
	{
		if ($card->expiry === null) {
			return null;
		}

		return $card->expiry->isBeforeOrEqualTo($this->determineToday()->plusYears(self::MAX_YEARS_AHEAD));
	}


	/**
	 * Skipped when none was given: it is the one optional part.
	 */
	private function hasAWellFormedSecurityCode(Value $card): ?bool
	{
		if ($card->securityCode === null) {
			return null;
		}

		return preg_match(self::SECURITY_CODE_PATTERN, $card->securityCode) === 1;
	}
}
