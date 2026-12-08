<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Definition;
use Meraki\Schema\Exception\InvalidDefault;
use Meraki\Schema\Field;
use Meraki\Schema\ResolvedField;
use Meraki\Schema\ValueScope;
use Meraki\Schema\ValueSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A record with nothing in it says nothing was submitted, exactly as `null` does.
 *
 * A JSON client that serialises an untouched address as `{}`, or as every part `null`, has sent
 * nothing — but it was read as an attempt, so the field said "this is not an address" where it
 * should have said "this is required", an optional field failed for being left alone, and a
 * prefill or a default lost to it.
 *
 * Only `null` counts as a part left out. A part sent as `''` was a decision somebody made, so a
 * record holding one is read, and that part is reported on.
 */
#[Group('field')]
#[CoversClass(Definition::class)]
#[CoversClass(InvalidDefault::class)]
#[CoversClass(Money::class)]
#[CoversClass(Address::class)]
#[CoversClass(CreditCard::class)]
#[CoversClass(PhoneNumber::class)]
#[CoversClass(File::class)]
final class EmptyRecordTest extends TestCase
{
	private static function schema(): Definition
	{
		return new Definition('UTC', 'order');
	}

	/** @return iterable<string, array{callable(Definition): Field, object}> */
	public static function recordsWithNothingInThem(): iterable
	{
		$fields = [
			'money' => [static fn(Definition $s): Field => $s->createMoneyField('f', ['AUD']), ['currency', 'amount']],
			'address' => [static fn(Definition $s): Field => $s->createAddressField('f', ['AU']), ['street', 'locality', 'subdivision', 'postal_code', 'country']],
			'credit card' => [static fn(Definition $s): Field => $s->createCreditCardField('f'), ['number', 'expiry', 'name', 'security_code']],
			'phone number' => [static fn(Definition $s): Field => $s->createPhoneNumberField('f', ['AU']), ['number', 'country']],
			'file' => [static fn(Definition $s): Field => $s->createFileField('f'), ['name', 'type', 'size']],
		];

		foreach ($fields as $kind => [$make, $parts]) {
			yield "{$kind}, no keys" => [$make, (object) []];
			yield "{$kind}, every part null" => [$make, (object) array_fill_keys($parts, null)];
			yield "{$kind}, one part null" => [$make, (object) [$parts[0] => null]];
		}
	}

	#[Test]
	#[DataProvider('recordsWithNothingInThem')]
	public function a_record_with_nothing_in_it_was_not_submitted(callable $make, object $given): void
	{
		$field = $make(self::schema());

		$this->assertTrue($field->treatsAsAbsent($given));
		$this->assertNull($field->resolvedValueFor($given));

		$required = $field->validate($given);

		$this->assertTrue($required->wasMissing());
		$this->assertFalse($required->wasUnreadable());
		$this->assertSame(ValueSource::None, $required->source);
	}

	#[Test]
	#[DataProvider('recordsWithNothingInThem')]
	public function so_an_optional_field_left_alone_is_skipped(callable $make, object $given): void
	{
		$result = $make(self::schema())->makeOptional()->validate($given);

		$this->assertTrue($result->shape->skipped());
		$this->assertFalse($result->anyFailed());
	}

	#[Test]
	public function a_record_with_anything_in_it_was_submitted(): void
	{
		$price = self::schema()->createMoneyField('price', ['AUD']);

		// '' was sent: somebody decided to send it, so it is read and reported on.
		$this->assertFalse($price->treatsAsAbsent((object) ['currency' => 'AUD', 'amount' => '']));
		$this->assertFalse($price->treatsAsAbsent((object) ['currency' => 'AUD']));
		$this->assertTrue($price->validate((object) ['currency' => '', 'amount' => null])->wasUnreadable());

		// Not a record at all is not a record with nothing in it.
		$this->assertFalse($price->treatsAsAbsent('AUD 12.50'));
		$this->assertFalse($price->treatsAsAbsent([]));
		$this->assertTrue($price->treatsAsAbsent(null));
	}

	/**
	 * A key the value does not have is never nothing, however empty: it is the mapping onto the
	 * record that is wrong, and a form left alone is not where that should be hidden.
	 */
	#[Test]
	public function a_key_the_value_does_not_have_is_not_nothing(): void
	{
		$price = self::schema()->createMoneyField('price', ['AUD']);

		$this->assertFalse($price->treatsAsAbsent((object) ['ammount' => null]));
		$this->assertFalse($price->treatsAsAbsent((object) ['currency' => null, 'ammount' => null]));
	}

	#[Test]
	public function a_value_is_never_nothing(): void
	{
		$price = self::schema()->createMoneyField('price', ['AUD']);
		$value = $price->resolvedValueFor((object) ['currency' => 'AUD', 'amount' => '1.00']);

		$this->assertNotNull($value);
		$this->assertFalse($price->treatsAsAbsent($value));
	}

	#[Test]
	public function an_empty_record_is_something_to_a_field_without_parts(): void
	{
		$note = self::schema()->createTextField('note');

		$this->assertFalse($note->treatsAsAbsent((object) []));
		$this->assertTrue($note->validate((object) [])->wasUnreadable());
	}

	#[Test]
	public function the_default_stands_in_for_a_record_with_nothing_in_it(): void
	{
		$price = self::schema()->createMoneyField('price', ['AUD'])->defaultsTo((object) ['currency' => 'AUD', 'amount' => '5.00']);

		$result = $price->validate((object) ['currency' => null, 'amount' => null]);

		$this->assertSame(ValueSource::Default, $result->source);
		$this->assertTrue($result->shape->passed());
		$this->assertSame('5.00', (string) $result->value?->amount);
	}

	#[Test]
	public function a_default_with_nothing_in_it_is_refused_where_it_is_written(): void
	{
		$this->expectException(InvalidDefault::class);
		$this->expectExceptionMessage('The default for "price" is a record with no part in it');

		self::schema()->createMoneyField('price', ['AUD'])->defaultsTo((object) ['amount' => null]);
	}

	#[Test]
	public function a_prefill_stands_in_for_a_record_with_nothing_in_it(): void
	{
		$schema = self::schema();
		$schema->add($schema->createMoneyField('price', ['AUD']));

		$result = $schema->validate(
			(object) ['price' => (object) []],
			(object) ['price' => (object) ['currency' => 'AUD', 'amount' => '7.00']],
		)->forField('price');

		$this->assertInstanceOf(ResolvedField::class, $result);
		$this->assertSame(ValueSource::Prefilled, $result->source);
		$this->assertSame('7.00', (string) $result->value?->amount);
	}

	#[Test]
	public function what_was_sent_is_still_what_a_result_echoes(): void
	{
		$schema = self::schema();
		$schema->add($schema->createMoneyField('price', ['AUD']));

		$sent = (object) ['currency' => null];
		$result = $schema->validate((object) ['price' => $sent])->forField('price');

		$this->assertInstanceOf(ResolvedField::class, $result);
		$this->assertSame($sent, $result->given);
		$this->assertSame(ValueSource::None, $result->source);
		$this->assertTrue($result->wasMissing());
	}

	/**
	 * A rule asks about the value the field will be judged on, so it sees the prefill too — not
	 * the empty record the prefill stood in for.
	 */
	#[Test]
	public function a_rule_sees_the_prefill_a_record_with_nothing_in_it_gave_way_to(): void
	{
		$schema = self::schema();
		$schema->add(
			$schema->createAddressField('home', ['AU'])->makeOptional(),
			$note = $schema->createTextField('note')->makeOptional(),
		);
		$schema->addRule($schema->when(ValueScope::of('home', Address\Part::Country))->equals('AU')->then($note->makeRequired()));

		$result = $schema->validate(
			(object) ['home' => (object) ['country' => null]],
			(object) ['home' => (object) ['street' => ['1 Main St'], 'locality' => 'Brisbane', 'subdivision' => 'QLD', 'postal_code' => '4000', 'country' => 'AU']],
		);

		$this->assertTrue($result->forField('note')?->wasMissing());
	}

	/**
	 * A row of a list is read by its template's fields, so a part of a row with nothing in it is
	 * not submitted either.
	 */
	#[Test]
	public function a_record_with_nothing_in_it_in_a_row_was_not_submitted(): void
	{
		$schema = self::schema();
		$schema->add($schema->createCollectionField(
			'lines',
			$schema->createTextField('sku'),
			$schema->createMoneyField('price', ['AUD'])->makeOptional(),
		));

		$lines = $schema->validate((object) ['lines' => ['first' => (object) ['sku' => 'A1', 'price' => (object) []]]])->forField('lines');

		$this->assertInstanceOf(Collection\Result::class, $lines);
		$this->assertTrue($lines->itemAt('first')?->forField('price')?->shape->skipped());
		$this->assertFalse($lines->anyFailed());
	}
}
