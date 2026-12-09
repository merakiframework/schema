<?php
declare(strict_types=1);

namespace Meraki\Schema\Api;

use Meraki\Schema\Definition;
use Meraki\Schema\Exception\InvalidDefault;
use Meraki\Schema\Exception\InvalidRule;
use Meraki\Schema\Field;
use Meraki\Schema\Field\Address;
use Meraki\Schema\Field\CreditCard;
use Meraki\Schema\Field\Money;
use Meraki\Schema\Field\PhoneNumber;
use Meraki\Schema\Field\ShapeProblem;
use Meraki\Schema\Field\Violation;
use Meraki\Schema\FieldName;
use Meraki\Schema\Message\Mf2\Mf2Provider;
use Meraki\Schema\PrefillPolicy;
use Meraki\Schema\ValidationStatus;
use Meraki\Schema\ValueScope;
use Meraki\Schema\ValueSource;
use Brick\DateTime\LocalDate;
use Brick\DateTime\TimeZoneRegion;
use Brick\Math\BigDecimal;
use libphonenumber\PhoneNumber as LibPhoneNumber;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Half a value is not a value.
 *
 * Money without an amount, a card without a number, a phone number without its country: what
 * arrived is read part by part into the field's input, and a value is made only from an input
 * that has every part the value cannot be without. Until it has, the shape is *incomplete* and
 * names the parts that did not arrive, so a constraint never meets half a value and a form knows
 * which boxes to mark.
 */
#[CoversNothing]
#[Group('api-2.0')]
final class WholeValueTest extends TestCase
{
	private const string PACK = __DIR__ . '/../fixtures/lang/basic';

	private static function money(): Money
	{
		return new Money(new FieldName('price'), ['AUD' => 2]);
	}

	private static function card(): CreditCard
	{
		return new CreditCard(new FieldName('card'), TimeZoneRegion::of('UTC'));
	}

	private static function phone(): PhoneNumber
	{
		return new PhoneNumber(new FieldName('mobile'), ['AU']);
	}

	private static function address(): Address
	{
		return new Address(new FieldName('billing'), ['AU']);
	}

	/**
	 * @return array<string, array{Field, object, list<Field\Part>}>
	 */
	public static function halves(): array
	{
		return [
			'money without an amount' => [self::money(), (object) ['currency' => 'AUD'], [Money\Part::Amount]],
			'money with a null amount' => [self::money(), (object) ['currency' => 'AUD', 'amount' => null], [Money\Part::Amount]],
			'money without a currency' => [self::money(), (object) ['amount' => '12.50'], [Money\Part::Currency]],
			'a card without an expiry' => [self::card(), (object) ['number' => '4111 1111 1111 1111'], [CreditCard\Part::Expiry]],
			'a card with only a name' => [self::card(), (object) ['name' => 'Kim Nguyen'], [CreditCard\Part::Number, CreditCard\Part::Expiry]],
			'a phone number without its country' => [self::phone(), (object) ['number' => '0412 345 678'], [PhoneNumber\Part::Country]],
			'a country without a phone number' => [self::phone(), (object) ['country' => 'AU'], [PhoneNumber\Part::Number]],
			'an address without a country' => [self::address(), (object) ['street' => ['1 Denham St'], 'locality' => 'Rockhampton'], [Address\Part::Country]],
		];
	}

	#[Test]
	#[DataProvider('halves')]
	public function a_value_without_a_part_it_cannot_be_without_is_incomplete(Field $field, object $given, array $missing): void
	{
		$result = $field->validate($given);

		$this->assertSame(ShapeProblem::Incomplete, $result->shape->problem);
		$this->assertTrue($result->shape->wasIncomplete());
		$this->assertSame($missing, $result->shape->missingParts);
		$this->assertSame(ValidationStatus::Failed, $result->status);
		$this->assertSame('incomplete', $result->shape->jsonSerialize());
	}

	/**
	 * No constraint is written for half a value, so none of them is asked about one: a minimum
	 * amount has nothing to say about money with no amount, and saying "skipped" is the truth.
	 */
	#[Test]
	#[DataProvider('halves')]
	public function every_constraint_is_skipped_and_there_is_no_value(Field $field, object $given): void
	{
		$result = $field->validate($given);

		$this->assertNull($result->value);

		foreach ($result->constraints as $constraint) {
			$this->assertTrue($constraint->skipped(), "{$constraint->name} was judged against half a value");
		}
	}

	/**
	 * The sentence a form already shows beside an empty box is the one it gets: a missing part is
	 * reported as the check that names it, against the part, by the shape rather than by a
	 * constraint.
	 */
	#[Test]
	public function each_missing_part_is_reported_as_the_check_that_names_it(): void
	{
		$result = self::card()->validate((object) ['name' => 'Kim Nguyen']);

		$this->assertEquals(
			[new Violation(CreditCard\Check::NumberRequired), new Violation(CreditCard\Check::ExpiryRequired)],
			$result->shape->violations,
		);
		$this->assertSame(CreditCard\Part::Number, $result->shape->violations[0]->part);
		$this->assertSame('numberRequired', $result->shape->violations[0]->name);
	}

	#[Test]
	public function the_violations_are_everything_a_form_marks_in_reading_order(): void
	{
		$field = self::money()->minAmountOf('AUD', '10.00');

		$this->assertEquals(
			[new Violation(Money\Check::AmountRequired)],
			$field->validate((object) ['currency' => 'AUD'])->violations,
		);
		$this->assertEquals(
			[new Violation(Money\Check::MinAmount, '10.00')],
			$field->validate((object) ['currency' => 'AUD', 'amount' => '9.99'])->violations,
		);
		$this->assertSame([], $field->validate((object) ['currency' => 'AUD', 'amount' => '10.00'])->violations);
	}

	/**
	 * A whole value that is missing or unreadable is one problem with the value rather than a box
	 * to mark, and the shape says so on its own.
	 */
	#[Test]
	public function a_missing_or_unreadable_value_carries_no_violations_of_its_own(): void
	{
		$this->assertSame([], self::money()->validate(null)->shape->violations);
		$this->assertSame([], self::money()->validate((object) ['currency' => 'AUD', 'amount' => 'abc'])->shape->violations);
	}

	/**
	 * A part that arrived and could not be read is not missing: somebody typed something, and it
	 * was wrong. That is the whole value unreadable, as it is for any value that cannot be read —
	 * and it wins over a part that is also missing, because what was typed is the mistake to fix.
	 *
	 * @return array<string, array{Field, object}>
	 */
	public static function unreadableParts(): array
	{
		return [
			'an amount that is not a number' => [self::money(), (object) ['currency' => 'AUD', 'amount' => 'abc']],
			'an unreadable amount and no currency' => [self::money(), (object) ['amount' => 'abc']],
			'a blank amount' => [self::money(), (object) ['currency' => 'AUD', 'amount' => '']],
			'an expiry that is not a date' => [self::card(), (object) ['number' => '4111111111111111', 'expiry' => '13/99']],
			'a number that is not a number in the country' => [self::phone(), (object) ['number' => '12', 'country' => 'AU']],
			'a country nobody has heard of' => [self::address(), (object) ['locality' => 'Rockhampton', 'country' => 'Zorbia']],
		];
	}

	#[Test]
	#[DataProvider('unreadableParts')]
	public function a_part_that_cannot_be_read_makes_the_value_unreadable(Field $field, object $given): void
	{
		$result = $field->validate($given);

		$this->assertSame(ShapeProblem::Unreadable, $result->shape->problem);
		$this->assertSame([], $result->shape->missingParts);
	}

	/**
	 * Optional says nothing has to be sent. Something was, and it was half of a value — which is a
	 * mistake to show, not a form to accept with the half thrown away.
	 */
	#[Test]
	public function half_a_value_fails_an_optional_field_too(): void
	{
		$result = self::money()->makeOptional()->validate((object) ['currency' => 'AUD']);

		$this->assertTrue($result->shape->wasIncomplete());
		$this->assertSame(ValidationStatus::Failed, $result->status);
	}

	/**
	 * The parts a value cannot be without are its shape, so they are no longer constraints a
	 * field holds. A part that may be required, optional or ignored keeps its check.
	 */
	#[Test]
	public function the_parts_a_value_cannot_be_without_are_not_constraints(): void
	{
		$this->assertSame(
			['allowedCurrencies', 'minAmount', 'maxAmount', 'scale'],
			self::money()->constraints->names,
		);
		$this->assertSame(['allowedCountries', 'numberType'], self::phone()->constraints->names);
		$this->assertNotContains('numberRequired', self::card()->constraints->names);
		$this->assertNotContains('expiryRequired', self::card()->constraints->names);
		$this->assertContains('nameRequired', self::card()->constraints->names);
		$this->assertContains('securityCodeRequired', self::card()->constraints->names);
		$this->assertNotContains('countryRequired', self::address()->constraints->names);
		$this->assertContains('streetRequired', self::address()->constraints->names);
	}

	/**
	 * @return array<string, array{class-string, string, class-string|string}>
	 */
	public static function essentialProperties(): array
	{
		return [
			"money's currency" => [Money\Value::class, 'currency', 'string'],
			"money's amount" => [Money\Value::class, 'amount', BigDecimal::class],
			"a card's number" => [CreditCard\Value::class, 'number', 'string'],
			"a card's expiry" => [CreditCard\Value::class, 'expiry', LocalDate::class],
			"a phone number's number" => [PhoneNumber\Value::class, 'number', LibPhoneNumber::class],
			"a phone number's country" => [PhoneNumber\Value::class, 'country', 'string'],
			"an address's country" => [Address\Value::class, 'countryCode', 'string'],
		];
	}

	/**
	 * What a constraint is handed can be trusted by its type, so none of them starts by asking
	 * which half is there.
	 */
	#[Test]
	#[DataProvider('essentialProperties')]
	public function a_value_never_holds_half_of_itself(string $class, string $property, string $type): void
	{
		$declared = (new ReflectionProperty($class, $property))->getType();

		$this->assertInstanceOf(ReflectionNamedType::class, $declared);
		$this->assertSame($type, $declared->getName());
		$this->assertFalse($declared->allowsNull(), "{$class}::\${$property} can still be null");
	}

	/**
	 * The input is what was read, part by part, whether or not it makes a value — which is what
	 * a rule about one part reads, and what a port can show back.
	 */
	#[Test]
	public function the_input_holds_each_part_as_it_was_read(): void
	{
		$half = self::money()->resolvedInputFor((object) ['currency' => 'aud']);

		$this->assertInstanceOf(Money\Input::class, $half);
		$this->assertSame('AUD', $half->currency);
		$this->assertNull($half->amount);
		$this->assertNull($half->value);
		$this->assertSame([Money\Part::Amount], $half->missingParts);

		$whole = self::money()->resolvedInputFor((object) ['currency' => 'AUD', 'amount' => '12.50']);

		$this->assertInstanceOf(Money\Input::class, $whole);
		$this->assertSame([], $whole->missingParts);
		$this->assertTrue(Money\Value::of('AUD', '12.50')->equals($whole->value));
	}

	#[Test]
	public function a_field_whose_value_is_one_thing_has_no_input(): void
	{
		$schema = new Definition('UTC', 'signup');

		$this->assertNull($schema->createTextField('username')->resolvedInputFor('alice'));
	}

	/**
	 * A default that is half a value would stand in for nothing submitted and fail every request
	 * that left the field alone — a bug in the schema, so it is found where the schema is written.
	 */
	#[Test]
	public function a_default_that_is_half_a_value_is_refused_where_it_is_written(): void
	{
		$this->expectException(InvalidDefault::class);
		$this->expectExceptionMessageMatches('/"price".*amount/');

		self::money()->defaultsTo((object) ['currency' => 'AUD']);
	}

	/**
	 * Trust waives the rules a value has to meet, not whether there is a value. Half of one is
	 * no more a value because the application supplied it.
	 */
	#[Test]
	public function a_prefill_that_is_half_a_value_is_incomplete_even_when_trusted(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add(self::money());

		$result = $schema
			->validate(null, prefilledWith: (object) ['price' => (object) ['currency' => 'AUD']], policy: PrefillPolicy::Trusted)
			->forField('price');

		$this->assertSame(ValueSource::Prefilled, $result->source);
		$this->assertTrue($result->shape->wasIncomplete());
		$this->assertSame([Money\Part::Amount], $result->shape->missingParts);
	}

	/**
	 * A rule comparing a field against half a value could never hold, because the field can never
	 * hold one — so it is refused where it is written, like any other expectation the field cannot
	 * hold.
	 */
	#[Test]
	public function a_rule_comparing_against_half_a_value_is_refused(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($price = self::money(), $note = $schema->createTextField('note')->makeOptional());

		$this->expectException(InvalidRule::class);

		$schema->addRule($price->when()->equals((object) ['currency' => 'AUD'])->then($note->makeRequired()));
	}

	/**
	 * "When the currency is AUD" has an answer before the amount has been typed, so a rule about
	 * one part reads it from what arrived rather than waiting for a whole value.
	 */
	#[Test]
	public function a_rule_about_one_part_reads_it_from_half_a_value(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($price = self::money(), $note = $schema->createTextField('note')->makeOptional());
		$schema->addRule(
			$schema->when(ValueScope::of('price', Money\Part::Currency))->equals('aud')->then($note->makeRequired()),
		);

		$result = $schema->validate((object) ['price' => (object) ['currency' => 'AUD']]);

		$this->assertTrue($result->forField('note')->wasMissing());
	}

	#[Test]
	public function a_rule_about_the_whole_value_does_not_hold_for_half_of_one(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($price = self::money(), $note = $schema->createTextField('note')->makeOptional());
		$schema->addRule($price->when()->equals(Money\Value::of('AUD', '10.00'))->then($note->makeRequired()));

		$half = $schema->validate((object) ['price' => (object) ['currency' => 'AUD']]);
		$whole = $schema->validate((object) ['price' => (object) ['currency' => 'AUD', 'amount' => '10']]);

		$this->assertFalse($half->forField('note')->anyFailed());
		$this->assertTrue($whole->forField('note')->wasMissing());
	}

	/**
	 * A form marks the boxes `missingParts` names, and shows each one's sentence beside it.
	 */
	#[Test]
	public function the_resolution_names_the_missing_parts_and_words_them_under_each(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add(self::money());

		$written = json_decode((string) json_encode($schema->validate(
			(object) ['price' => (object) ['currency' => 'AUD']],
			locale: 'en',
			messages: Mf2Provider::fromDirectory(self::PACK),
		)), true);
		$entry = $written['fields'][0];

		$this->assertSame('incomplete', $entry['shape']);
		$this->assertSame(['amount'], $entry['missingParts']);
		$this->assertSame(['whole' => [], 'parts' => ['amount' => ['Enter an amount.']]], $entry['messages']);
	}

	#[Test]
	public function only_an_incomplete_entry_names_missing_parts(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add(self::money());

		$written = json_decode((string) json_encode($schema->validate(
			(object) ['price' => (object) ['currency' => 'AUD', 'amount' => '12.50']],
		)), true);

		$this->assertArrayNotHasKey('missingParts', $written['fields'][0]);
	}
}
