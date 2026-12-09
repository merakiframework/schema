<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Definition;
use Meraki\Schema\Exception\InvalidConfiguration;
use Meraki\Schema\Field\CreditCard\Value;
use Meraki\Schema\FieldName;
use Meraki\Schema\FieldTestCase;
use Brick\DateTime\Clock\FixedClock;
use Brick\DateTime\Clock\SystemClock;
use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalTime;
use Brick\DateTime\TimeZone;
use Brick\DateTime\TimeZoneRegion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use SensitiveParameter;
use Stringable;

#[Group('field')]
#[CoversClass(CreditCard::class)]
#[CoversClass(Value::class)]
final class CreditCardTest extends FieldTestCase
{
	/** A date that is neither the start nor the end of its month, so off-by-one shows. */
	private const TODAY = '2026-09-12';

	public function createField(): CreditCard
	{
		// Pinned, so nothing here depends on when the suite runs. Every card field holds a clock —
		// `expiryWithinReach` asks the calendar whether or not expiry is being enforced.
		return new CreditCard(new FieldName('card'), TimeZoneRegion::of('UTC'), self::clockAt(self::TODAY));
	}

	/** A field that also refuses a card that has already expired. */
	private function expiring(): CreditCard
	{
		return $this->createField()->mustExpireInFuture();
	}

	private static function clockAt(string $date): FixedClock
	{
		return new FixedClock(
			LocalDate::parse($date)->atTime(LocalTime::midnight())->atTimeZone(TimeZone::utc())->getInstant(),
		);
	}

	/** @return array<string, string> */
	private static function card(array $overrides = [], string ...$without): array
	{
		return array_diff_key($overrides + [
			'number' => '4242424242424242',
			'expiry' => '2027-01',
			'name' => 'J Bloggs',
		], array_flip($without));
	}

	// ── what a card is ────────────────────────────────────────────────────────────────────

	#[Test]
	public function it_holds_the_whole_card_as_one_value(): void
	{
		$value = $this->createField()->resolve((object) self::card())->value;

		$this->assertInstanceOf(Value::class, $value);
		$this->assertSame('4242424242424242', $value->number);
		$this->assertSame('J Bloggs', $value->name);
	}

	#[Test]
	public function a_number_may_be_typed_in_groups(): void
	{
		// People type cards in fours, so the spacing is stripped rather than rejected.
		$value = $this->createField()->resolve((object) self::card(['number' => '4242 4242 4242 4242']))->value;

		$this->assertSame('4242424242424242', $value->number);
	}

	#[Test]
	public function a_complete_card_passes(): void
	{
		$this->assertFalse($this->createField()->validate((object) self::card())->anyFailed());
	}

	#[Test]
	public function each_constraint_names_the_part_it_is_about(): void
	{
		$expected = [
			'numberRequired' => CreditCard\Part::Number,
			'expiryRequired' => CreditCard\Part::Expiry,
			'numberFormat' => CreditCard\Part::Number,
			'numberChecksum' => CreditCard\Part::Number,
			'expiryInFuture' => CreditCard\Part::Expiry,
			'expiryWithinReach' => CreditCard\Part::Expiry,
			'nameRequired' => CreditCard\Part::Name,
			'securityCodeRequired' => CreditCard\Part::SecurityCode,
			'securityCodeFormat' => CreditCard\Part::SecurityCode,
		];

		foreach ($this->createField()->constraints as $constraint) {
			$this->assertSame($expected[$constraint->name], $constraint->part, $constraint->name);
		}
	}

	#[Test]
	public function a_card_with_nothing_in_it_was_not_submitted(): void
	{
		// A record with no part in it is not a half-filled card; it is no card. So it is missing
		// rather than failing every required part in turn, which says the real thing once instead
		// of three times — and an optional card left alone is skipped. See EmptyRecordTest.
		$result = $this->createField()->validate((object) []);

		$this->assertTrue($result->wasMissing());
		$this->assertConstraintValidationResultSkipped('numberFormat', $result);
	}

	#[Test]
	public function an_empty_card_cannot_be_built_at_all(): void
	{
		// Stronger than it used to be. This asserted that an empty Value read the same way as an
		// empty submission; now there is no empty Value to read, because a card's number and
		// expiry are what its constructor takes. Both routes still agree — an empty submission is
		// no card, and a number that holds nothing is not one either.
		$this->assertShapeFailed($this->createField()->validate((object) []));

		$this->expectException(MalformedValue::class);

		Value::of('  ', '2027-01');
	}

	#[Test]
	public function a_partly_filled_card_is_half_a_card(): void
	{
		// Something was entered, so the report says which part is missing rather than rejecting
		// the lot — and says it on the shape, because half a card is not a card any constraint
		// could judge.
		$result = $this->createField()->validate((object) self::card(without: 'expiry'));

		$this->assertShapeIncomplete([CreditCard\Part::Expiry], $result);
		$this->assertConstraintValidationResultSkipped('numberFormat', $result);
	}

	#[Test]
	public function nothing_at_all_is_absent(): void
	{
		// Null is the only absent card: the field was never filled in, which is a different report
		// from filling it in wrongly.
		$this->assertShapeFailed($this->createField()->validate(null));
	}

	#[Test]
	public function a_card_knows_whether_it_holds_the_three(): void
	{
		$this->assertTrue($this->createField()->resolve((object) self::card())->value->isComplete());
		$this->assertFalse(Value::of('4242424242424242', '2027-01')->isComplete());
		// The security code is the one part a card can do without.
		$this->assertTrue(Value::of('4242424242424242', '2027-01', 'J Bloggs')->isComplete());
		$this->assertTrue(Value::of('4242424242424242', '2027-01', 'J Bloggs', '123')->isComplete());
	}

	// ── the two parts a card cannot do without ──────────────────────────────────────────

	#[Test]
	#[DataProvider('requiredParts')]
	public function a_missing_required_part_is_reported_against_that_part(string $missing, string $check): void
	{
		// Named on the shape, so a form can mark the box that is actually missing — "that is not
		// a card" could not say which — and no constraint is asked of half a card.
		$result = $this->createField()->validate((object) self::card(without: $missing));

		$this->assertShapeIncomplete([CreditCard\Part::from($missing)], $result);
		$this->assertSame([$check], array_map(static fn(Violation $v): string => $v->name, $result->violations));
		$this->assertSame($missing, $result->violations[0]->part?->value);
		$this->assertNull($result->forConstraint($check));
	}

	/** @return array<string, array{string, string}> */
	public static function requiredParts(): array
	{
		return [
			'a number' => ['number', 'numberRequired'],
			'an expiry' => ['expiry', 'expiryRequired'],
		];
	}

	#[Test]
	public function the_name_and_the_security_code_are_optional_by_default(): void
	{
		// Plenty of flows never ask for either: a stored card being re-authorised, a terminal
		// reading the chip, a processor that takes the name from the account.
		$field = $this->createField();
		$result = $field->validate((object) self::card(without: 'name'));

		$this->assertFalse($result->anyFailed());
		$this->assertConstraintValidationResultSkipped('nameRequired', $result);
		$this->assertConstraintValidationResultSkipped('securityCodeRequired', $result);
		$this->assertConstraintValidationResultSkipped('securityCodeFormat', $result);
		$this->assertSame(Presence::Optional, $field->presenceOf(CreditCard\Part::Name));
		$this->assertSame(Presence::Optional, $field->presenceOf(CreditCard\Part::SecurityCode));
		$this->assertCount(0, $field->partPresence);
	}

	#[Test]
	public function the_number_and_the_expiry_are_always_required(): void
	{
		$this->assertSame(Presence::Required, $this->createField()->presenceOf(CreditCard\Part::Number));
		$this->assertSame(Presence::Required, $this->createField()->presenceOf(CreditCard\Part::Expiry));
	}

	/** @return array<string, array{string, CreditCard\Part}> */
	public static function essentialParts(): array
	{
		$cases = [];

		foreach (['makePartRequired', 'makePartOptional', 'ignorePart'] as $wither) {
			foreach ([CreditCard\Part::Number, CreditCard\Part::Expiry] as $part) {
				$cases["{$wither} {$part->value}"] = [$wither, $part];
			}
		}

		return $cases;
	}

	#[Test]
	#[DataProvider('essentialParts')]
	public function the_number_and_the_expiry_are_not_the_authors_to_change(string $wither, CreditCard\Part $part): void
	{
		$this->expectException(InvalidConfiguration::class);

		$this->createField()->{$wither}($part);
	}

	#[Test]
	public function a_name_may_be_required(): void
	{
		$field = $this->createField()->makePartRequired(CreditCard\Part::Name);

		$this->assertSame(Presence::Required, $field->presenceOf(CreditCard\Part::Name));
		$this->assertConstraintValidationResultFailed('nameRequired', $field->validate((object) self::card(without: 'name')));
		$this->assertTrue($field->constraints->named('nameRequired')->bound);
		$this->assertFalse($this->createField()->constraints->named('nameRequired')->bound);
	}

	#[Test]
	public function a_security_code_may_be_required(): void
	{
		$field = $this->createField()->makePartRequired(CreditCard\Part::SecurityCode);
		$failed = $field->validate((object) self::card())->forConstraint('securityCodeRequired');

		$this->assertTrue($failed->failed());
		$this->assertSame(CreditCard\Part::SecurityCode, $failed->part);
		$this->assertFalse($field->validate((object) self::card(['security_code' => '123']))->anyFailed());
	}

	#[Test]
	public function an_ignored_part_is_discarded_and_judged_on_nothing(): void
	{
		$field = $this->createField()->ignorePart(CreditCard\Part::SecurityCode)->ignorePart(CreditCard\Part::Name);
		$result = $field->validate((object) self::card(['security_code' => '1', 'name' => '   ']));

		$this->assertFalse($result->anyFailed());
		$this->assertNull($result->value->securityCode);
		$this->assertNull($result->value->name);
		$this->assertConstraintValidationResultSkipped('securityCodeFormat', $result);
	}

	#[Test]
	#[DataProvider('securityCodes')]
	public function a_security_code_is_checked_once_given(string $code, bool $valid): void
	{
		$result = $this->createField()->validate((object) self::card(['security_code' => $code]));

		$this->assertSame(
			$valid,
			$result->forConstraint('securityCodeFormat')->passed(),
			"security code '{$code}'",
		);
	}

	/** @return array<string, array{string, bool}> */
	public static function securityCodes(): array
	{
		return [
			'three digits' => ['123', true],
			'four digits, as American Express uses' => ['1234', true],
			'two digits' => ['12', false],
			'five digits' => ['12345', false],
			'letters' => ['abc', false],
		];
	}

	// ── the number ────────────────────────────────────────────────────────────────────────

	#[Test]
	public function it_reports_a_number_that_fails_its_check_digit(): void
	{
		// Every card number carries a Luhn digit, so one that fails it is not a card number. No
		// processor would accept it, and catching it here saves a round trip.
		$this->assertConstraintValidationResultFailed(
			'numberChecksum',
			$this->createField()->validate((object) self::card(['number' => '4242424242424241'])),
		);
	}

	#[Test]
	#[DataProvider('badlyFormedNumbers')]
	public function a_number_that_is_not_digits_of_the_right_length_reports_once(string $number): void
	{
		// The checksum is skipped rather than also failing: two failures for one mistake is one
		// too many.
		$result = $this->createField()->validate((object) self::card(['number' => $number]));

		$this->assertConstraintValidationResultFailed('numberFormat', $result);
		$this->assertConstraintValidationResultSkipped('numberChecksum', $result);
	}

	/** @return array<string, array{string}> */
	public static function badlyFormedNumbers(): array
	{
		return [
			'too short' => ['424242'],
			'too long' => ['42424242424242424242'],
			'letters' => ['4242abcd4242efgh'],
		];
	}

	// ── expiry ────────────────────────────────────────────────────────────────────────────

	#[Test]
	public function an_expiry_month_runs_to_the_end_of_that_month(): void
	{
		// A card expiring 2026-09 is good until the 30th. Taking the first of the month would
		// reject a valid card for up to thirty days.
		$value = $this->createField()->resolve((object) self::card(['expiry' => '2026-09']))->value;

		$this->assertSame('2026-09-30', (string) $value->expiry);
	}

	#[Test]
	#[DataProvider('expiries')]
	public function it_judges_expiry_against_its_clock(string $expiry, bool $stillValid): void
	{
		$this->assertSame(
			$stillValid,
			$this->expiring()->validate((object) self::card(['expiry' => $expiry]))->forConstraint('expiryInFuture')->passed(),
			"expiry {$expiry} against " . self::TODAY,
		);
	}

	/** @return array<string, array{string, bool}> */
	public static function expiries(): array
	{
		return [
			'this month' => ['2026-09', true],
			'last month' => ['2026-08', false],
			'next month' => ['2026-10', true],
			'the last day of this month' => ['2026-09-30', true],
			// A full date is taken literally rather than widened to its month's end: if the author
			// was that precise, they meant it.
			'an exact date already past' => ['2026-09-01', false],
			'today exactly' => [self::TODAY, true],
		];
	}

	#[Test]
	public function expiry_is_not_checked_unless_it_was_asked_for(): void
	{
		// A form capturing a card for later reference is not one about to charge it.
		$this->assertConstraintValidationResultSkipped(
			'expiryInFuture',
			$this->createField()->validate((object) self::card(['expiry' => '2020-01'])),
		);
	}

	#[Test]
	public function an_unreadable_expiry_reports_once(): void
	{
		// An expiry that was *given* and cannot be read is a shape failure, as a bad amount is on
		// Money: there is no half-readable card left to report a constraint against. Absent is the
		// other case, and `expiryRequired` names it.
		$result = $this->expiring()->validate((object) self::card(['expiry' => 'soon']));

		$this->assertShapeUnreadable($result);
		$this->assertConstraintValidationResultSkipped('expiryInFuture', $result);
	}

	#[Test]
	public function it_holds_a_source_of_the_instant_rather_than_an_instant(): void
	{
		// Reading the date once into a property would start rejecting valid cards the day after the
		// schema was built, and would be shared mutable state besides.
		$field = $this->expiring();

		$this->assertSame(self::TODAY, (string) $field->determineToday());
		$this->assertSame(self::TODAY, (string) $field->determineToday(), 'a clock is consulted, not cached');
	}

	#[Test]
	public function every_card_field_holds_a_clock(): void
	{
		// The clock used to arrive with `mustExpireInFuture()`, on the argument that a card
		// captured for later reference has no business knowing the time. That stopped being true
		// when `expiryWithinReach` arrived: catching `2099` as a typo is not optional, and it is
		// a question about the calendar like any other.
		//
		// A field given none falls back to a SystemClock, which is stateless and therefore safe
		// on a definition shared across requests.
		$field = new CreditCard(new FieldName('card'), TimeZoneRegion::of('UTC'));

		$this->assertInstanceOf(SystemClock::class, $field->clock);
	}

	#[Test]
	public function a_schema_can_declare_the_clock_instead(): void
	{
		// Built once for every field the schema makes, the same shape as `for()`.
		$schema = new Definition('UTC', 'checkout', clock: self::clockAt(self::TODAY));

		$this->assertSame(self::TODAY, (string) $schema->createCreditCardField('card')->determineToday());
	}

	#[Test]
	public function it_falls_back_to_the_system_clock(): void
	{
		// The default exists so that the common case needs no ceremony. Asserting only that there is
		// a real date and that a long-past card fails against it, since the real clock moves.
		$field = $this->createField()->mustExpireInFuture();

		$this->assertNotNull($field->determineToday());
		$this->assertFalse($field->validate((object) self::card(['expiry' => '2020-01']))->forConstraint('expiryInFuture')->passed());
	}

	// ── a card number must not leak ───────────────────────────────────────────────────────

	#[Test]
	public function it_keeps_the_number_the_consumer_will_have_to_send(): void
	{
		// Masking here would only mean whatever talks to the processor reaching past this object for
		// the real thing. Display is what lastFourDigits() is for.
		$value = $this->createField()->resolve((object) self::card())->value;

		$this->assertSame('4242424242424242', $value->number);
		$this->assertSame('4242', $value->lastFourDigits());
		$this->assertNull(Value::of('424', '2027-01')->lastFourDigits());
	}

	#[Test]
	public function it_cannot_be_printed_by_accident(): void
	{
		// No __toString(), deliberately: interpolation is exactly how a card number reaches a log,
		// and a masking one would still invite the habit.
		$value = $this->createField()->resolve((object) self::card())->value;

		$this->assertNotInstanceOf(Stringable::class, $value);
		$this->assertFalse(method_exists($value, '__toString'));
	}

	#[Test]
	public function the_secret_parts_are_marked_sensitive(): void
	{
		// The guard that replaces masking. A declaration test rather than a behavioural one on
		// purpose: whether an argument reaches a trace depends on zend.exception_ignore_args, which
		// is the host's setting and not ours — so the attribute being present is the part we own.
		$sensitive = static function (string $method, int $at): bool {
			$parameter = (new ReflectionMethod(Value::class, $method))->getParameters()[$at];

			return $parameter->getAttributes(SensitiveParameter::class) !== [];
		};

		$this->assertTrue($sensitive('__construct', 0), 'the submitted record holds both');
		$this->assertTrue($sensitive('of', 0), '$number');
		$this->assertTrue($sensitive('of', 3), '$securityCode');
		$this->assertFalse($sensitive('of', 2), '$name is not a secret');
	}

	#[Test]
	public function configuring_it_leaves_the_original_alone(): void
	{
		$field = $this->createField();
		$strict = $field->mustExpireInFuture();

		$this->assertNotSame($field, $strict);
		$this->assertFalse($field->mustExpireInFuture);
		$this->assertTrue($strict->mustExpireInFuture);
	}

	#[Test]
	public function it_has_no_default_value_by_default(): void
	{
		$this->assertNull($this->createField()->defaultValue);
	}
}
