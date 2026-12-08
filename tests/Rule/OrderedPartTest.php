<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule;

use Meraki\Schema\Definition;
use Meraki\Schema\Exception\IncomparableValues;
use Meraki\Schema\Exception\InvalidRule;
use Meraki\Schema\Field;
use Meraki\Schema\Field\Address;
use Meraki\Schema\Field\CreditCard;
use Meraki\Schema\Field\File;
use Meraki\Schema\Field\Money;
use Meraki\Schema\Field\PhoneNumber;
use Meraki\Schema\FieldName;
use Meraki\Schema\PartScope;
use Meraki\Schema\Rule\Condition\Comparison;
use Meraki\Schema\Rule\Condition\Ordered;
use Brick\DateTime\LocalDate;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rule about a part that holds a number or a date compares it as one (B11).
 *
 * Money's amount, a card's expiry and a file's size were a `BigDecimal`, a `LocalDate` and an
 * `int`. A rule about any of them was accepted where it was written and never held: equality asked
 * an object that is not this library's and got `false`, and the ordered verbs needed a
 * `Comparable`. Each part is now handed to a rule as a type of its field's own, and the
 * expectation is read into the same type, so both sides are an amount, an expiry or a size.
 *
 * A rule that still could never hold is refused where it is written: an ordered question about a
 * part with no order, and an expectation a part could never hold.
 */
#[Group('rule')]
#[CoversClass(Comparison::class)]
#[CoversClass(Ordered::class)]
#[CoversClass(Money\Amount::class)]
#[CoversClass(CreditCard\Expiry::class)]
#[CoversClass(File\Size::class)]
final class OrderedPartTest extends TestCase
{
	private static function schema(): Definition
	{
		$schema = new Definition('UTC', 'order');
		$schema->add(
			$schema->createMoneyField('price', ['AUD' => 2, 'USD' => 2]),
			$schema->createMoneyField('budget', ['AUD' => 2, 'USD' => 2]),
			$schema->createCreditCardField('card'),
			$schema->createFileField('upload'),
			$schema->createAddressField('home', ['AU']),
			$schema->createPhoneNumberField('mobile', ['AU']),
			$schema->createTextField('note')->makeOptional(),
		);

		return $schema;
	}

	private static function note(Definition $schema): Field
	{
		return $schema->fields->getByName(new FieldName('note')) ?? throw new \LogicException('no note');
	}

	/**
	 * Whether a rule about one part fired: it makes the optional note required.
	 *
	 * @param list<mixed> $arguments
	 */
	private static function fires(string $field, Field\Part $part, string $verb, array $arguments, object $submitted): bool
	{
		$schema = self::schema();
		$schema->addRule($schema->when(PartScope::of($field, $part))->{$verb}(...$arguments)->then(self::note($schema)->makeRequired()));

		return $schema->validate((object) [$field => $submitted])->forField('note')?->wasMissing() ?? false;
	}

	/**
	 * @param list<mixed> $arguments
	 */
	#[Test]
	#[DataProvider('anAmount')]
	#[DataProvider('anExpiry')]
	#[DataProvider('aSize')]
	public function the_rule_compares_the_part_in_its_own_terms(string $field, Field\Part $part, string $verb, array $arguments, object $submitted, bool $expected): void
	{
		$this->assertSame($expected, self::fires($field, $part, $verb, $arguments, $submitted));
	}

	/** @return iterable<string, array{string, Field\Part, string, list<mixed>, object, bool}> */
	public static function anAmount(): iterable
	{
		$aud = static fn(string|int $amount): object => (object) ['currency' => 'AUD', 'amount' => $amount];
		$amount = Money\Part::Amount;

		// The defect's own reproducer.
		yield 'at least 10, given 12.50' => ['price', $amount, 'isAtLeast', [10], $aud('12.50'), true];
		yield 'at least 10, given 9.99' => ['price', $amount, 'isAtLeast', [10], $aud('9.99'), false];
		yield 'at least "10.00", given 10' => ['price', $amount, 'isAtLeast', ['10.00'], $aud(10), true];
		yield 'more than 12.5, given 12.50' => ['price', $amount, 'isGreaterThan', [12.5], $aud('12.50'), false];
		yield 'at most 12.5, given 12.50' => ['price', $amount, 'isAtMost', ['12.5'], $aud('12.50'), true];
		yield 'equals "12.50", given 12.5' => ['price', $amount, 'equals', ['12.50'], $aud('12.5'), true];
		yield 'equals 12.5, given "12.50"' => ['price', $amount, 'equals', [12.5], $aud('12.50'), true];
		yield 'not equals 12.5, given "12.50"' => ['price', $amount, 'notEquals', [12.5], $aud('12.50'), false];
		yield 'between 10 and 20, given 15' => ['price', $amount, 'isBetween', [10, 20], $aud(15), true];
		yield 'between 10 and 20, given 25' => ['price', $amount, 'isBetween', [10, 20], $aud(25), false];
		yield 'one of 5 and 12.5, given 12.50' => ['price', $amount, 'isIn', [['5', '12.5']], $aud('12.50'), true];

		// The part is the number, whatever it is a number of.
		yield 'less than 10, given 5 USD' => ['price', $amount, 'isLessThan', [10], (object) ['currency' => 'USD', 'amount' => '5'], true];

		// Nothing to compare, so it does not hold.
		yield 'at least 10, given no amount' => ['price', $amount, 'isAtLeast', [10], (object) ['currency' => 'AUD'], false];
	}

	/** @return iterable<string, array{string, Field\Part, string, list<mixed>, object, bool}> */
	public static function anExpiry(): iterable
	{
		$card = static fn(string $expiry): object => (object) ['number' => '4111111111111111', 'expiry' => $expiry];
		$expiry = CreditCard\Part::Expiry;

		yield 'at least 2027-01, given 2027-03' => ['card', $expiry, 'isAtLeast', ['2027-01'], $card('2027-03'), true];
		yield 'at least 2027-01, given 2026-12' => ['card', $expiry, 'isAtLeast', ['2027-01'], $card('2026-12'), false];

		// A month is its last day, on both sides.
		yield 'equals 2026-09, given 2026-09' => ['card', $expiry, 'equals', ['2026-09'], $card('2026-09'), true];
		yield 'equals 2026-09-30, given 2026-09' => ['card', $expiry, 'equals', ['2026-09-30'], $card('2026-09'), true];
		yield 'before 2026-09-15, given 2026-09' => ['card', $expiry, 'isLessThan', ['2026-09-15'], $card('2026-09'), false];
	}

	/** @return iterable<string, array{string, Field\Part, string, list<mixed>, object, bool}> */
	public static function aSize(): iterable
	{
		$file = static fn(int|string $size): object => (object) ['name' => 'cv.pdf', 'type' => 'application/pdf', 'size' => $size];
		$size = File\Part::Size;

		yield 'at most 1024, given 1000' => ['upload', $size, 'isAtMost', [1024], $file(1000), true];
		yield 'at most 1024, given 2048' => ['upload', $size, 'isAtMost', [1024], $file(2048), false];

		// Read as a form posts it, on either side.
		yield 'equals "2048", given 2048' => ['upload', $size, 'equals', ['2048'], $file(2048), true];
		yield 'equals 2048, given "2048"' => ['upload', $size, 'equals', [2048], $file('2048'), true];
		yield 'more than 0, given 0' => ['upload', $size, 'isGreaterThan', [0], $file(0), false];
	}

	#[Test]
	public function a_part_is_compared_against_the_same_part_of_another_field(): void
	{
		$schema = self::schema();
		$schema->addRule(
			$schema->when(PartScope::of('price', Money\Part::Amount))->isGreaterThan(PartScope::of('budget', Money\Part::Amount))
				->then(self::note($schema)->makeRequired()),
		);

		$over = $schema->validate((object) [
			'price' => (object) ['currency' => 'AUD', 'amount' => '120'],
			'budget' => (object) ['currency' => 'AUD', 'amount' => '100.00'],
		]);
		$under = $schema->validate((object) [
			'price' => (object) ['currency' => 'AUD', 'amount' => '80'],
			'budget' => (object) ['currency' => 'AUD', 'amount' => '100.00'],
		]);

		$this->assertTrue($over->forField('note')?->wasMissing());
		$this->assertFalse($under->forField('note')?->wasMissing());
	}

	/**
	 * Within a kind, as every ordering is, and the same way two whole values of different kinds
	 * are refused: a figure and an expiry have no order between them.
	 */
	#[Test]
	public function an_amount_is_not_ranked_against_something_else(): void
	{
		$schema = self::schema();
		$schema->addRule(
			$schema->when(PartScope::of('price', Money\Part::Amount))->isAtLeast(PartScope::of('card', CreditCard\Part::Expiry))
				->then(self::note($schema)->makeRequired()),
		);

		$this->expectException(IncomparableValues::class);

		$schema->validate((object) [
			'price' => (object) ['currency' => 'AUD', 'amount' => '1'],
			'card' => (object) ['number' => '4111111111111111', 'expiry' => '2027-01'],
		]);
	}

	/** The textual verbs read the part as text, as they read every value that has one. */
	#[Test]
	public function a_textual_question_reads_the_part_as_written(): void
	{
		$this->assertTrue(self::fires('price', Money\Part::Amount, 'matches', ['/^12\.5/'], (object) ['currency' => 'AUD', 'amount' => '12.50']));
		$this->assertTrue(self::fires('upload', File\Part::Size, 'contains', ['204'], (object) ['name' => 'cv.pdf', 'type' => 'application/pdf', 'size' => 2048]));
	}

	#[Test]
	public function a_part_is_handed_to_a_rule_as_its_own_type(): void
	{
		$money = Money\Value::of('AUD', '12.50');
		$card = new CreditCard\Value((object) ['expiry' => '2026-09']);
		$file = File\Value::of('cv.pdf', 'application/pdf', 2048);

		$this->assertEquals(new Money\Amount(BigDecimal::of('12.50')), $money->parts()['amount']);
		$this->assertEquals(new CreditCard\Expiry(LocalDate::of(2026, 9, 30)), $card->parts()['expiry']);
		$this->assertEquals(new File\Size(2048), $file->parts()['size']);
	}

	/** Only what a rule reads changed: the value's own properties hold what they always did. */
	#[Test]
	public function the_value_keeps_its_own_types(): void
	{
		$this->assertInstanceOf(BigDecimal::class, Money\Value::of('AUD', '12.50')->amount);
		$this->assertInstanceOf(LocalDate::class, new CreditCard\Value((object) ['expiry' => '2026-09'])->expiry);
		$this->assertSame(2048, File\Value::of('cv.pdf', 'application/pdf', 2048)->size);
	}

	// Refused where it is written.

	/**
	 * Text has no order here, so "is the currency at least AUD" could never hold. Refused, as a
	 * whole field with no order already is, rather than accepted and silently dead.
	 */
	#[Test]
	#[DataProvider('partsWithNoOrder')]
	public function an_ordered_question_about_a_part_with_no_order_is_refused(string $field, Field\Part $part, mixed $expected): void
	{
		$schema = self::schema();

		$this->expectException(InvalidRule::class);
		$this->expectExceptionMessageMatches('/that part has no order/');

		$schema->addRule($schema->when(PartScope::of($field, $part))->isAtLeast($expected)->then(self::note($schema)->makeRequired()));
	}

	/** @return iterable<string, array{string, Field\Part, mixed}> */
	public static function partsWithNoOrder(): iterable
	{
		yield 'a currency' => ['price', Money\Part::Currency, 'AUD'];
		yield 'a postcode' => ['home', Address\Part::PostalCode, '4000'];
		yield 'a country' => ['home', Address\Part::Country, 'AU'];
		yield 'a cardholder' => ['card', CreditCard\Part::Name, 'A'];
		yield 'a file type' => ['upload', File\Part::Type, 'application/pdf'];
		yield 'a phone number' => ['mobile', PhoneNumber\Part::Number, '0400000000'];
	}

	/**
	 * @param list<mixed> $arguments
	 */
	#[Test]
	#[DataProvider('expectationsAPartCouldNeverHold')]
	public function an_expectation_the_part_could_never_hold_is_refused(string $field, Field\Part $part, string $verb, array $arguments): void
	{
		$schema = self::schema();

		$this->expectException(InvalidRule::class);
		$this->expectExceptionMessageMatches('/which that part cannot hold/');

		$schema->addRule($schema->when(PartScope::of($field, $part))->{$verb}(...$arguments)->then(self::note($schema)->makeRequired()));
	}

	/** @return iterable<string, array{string, Field\Part, string, list<mixed>}> */
	public static function expectationsAPartCouldNeverHold(): iterable
	{
		yield 'an amount of "ten"' => ['price', Money\Part::Amount, 'isAtLeast', ['ten']];
		yield 'an amount equal to "ten"' => ['price', Money\Part::Amount, 'equals', ['ten']];
		yield 'one bad amount among good ones' => ['price', Money\Part::Amount, 'isIn', [['5', 'five']]];
		yield 'an amount between 1 and "lots"' => ['price', Money\Part::Amount, 'isBetween', [1, 'lots']];
		yield 'an expiry in month 13' => ['card', CreditCard\Part::Expiry, 'equals', ['2026-13']];
		yield 'an expiry that is not a date' => ['card', CreditCard\Part::Expiry, 'isAtLeast', ['next year']];
		yield 'a negative size' => ['upload', File\Part::Size, 'isAtMost', [-1]];
		yield 'a fractional size' => ['upload', File\Part::Size, 'isAtMost', ['1.5']];
	}

	/**
	 * Nothing, and another field's part, are not read where the rule is written: "when there is no
	 * amount" is a sensible question, and what another field holds is whatever the request says.
	 */
	#[Test]
	public function nothing_and_another_field_are_not_judged_where_the_rule_is_written(): void
	{
		$schema = self::schema();
		$note = self::note($schema);

		$schema->addRules(
			$schema->when(PartScope::of('price', Money\Part::Amount))->equals(null)->then($note->makeRequired()),
			$schema->when(PartScope::of('price', Money\Part::Amount))->isAtLeast(PartScope::of('budget', Money\Part::Amount))->then($note->makeRequired()),
		);

		$this->assertCount(2, $schema->rules);
	}
}
