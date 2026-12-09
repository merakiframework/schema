<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Definition;
use Meraki\Schema\Field;
use Meraki\Schema\Message\Vocabulary;
use Meraki\Schema\ResolvedField;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A constraint is named by a case of its field's own enum, so code that asks about one gets the
 * same completion, and the same refusal of a misspelling, that it gets naming a part.
 *
 * The case's value is the wire name: what a language pack writes a message under and a resolution
 * document carries. So nothing on the wire changed — only what code writes.
 */
#[Group('field')]
#[CoversClass(Constraint::class)]
#[CoversClass(Constraint\Set::class)]
#[CoversClass(ConstraintValidationResult::class)]
#[CoversClass(ConstraintResults::class)]
#[CoversClass(ResolvedField::class)]
final class CheckTest extends TestCase
{
	/** @return iterable<string, array{Field}> */
	public static function everyFieldThatChecksSomething(): iterable
	{
		foreach (Vocabulary::fields() as $kind => $field) {
			if (count($field->constraints) > 0) {
				yield $kind => [$field];
			}
		}
	}

	/**
	 * Every check a field makes is a case of its own enum, and every case is a check it makes — so
	 * listing the enum's cases lists what the field can report, before anything is validated.
	 *
	 * A part the value cannot be without is checked by the shape rather than by a constraint:
	 * without it there is only half a value, and nothing a constraint judges. Its `*Required`
	 * case is still the field's, and is reported among the shape's violations.
	 */
	#[Test]
	#[DataProvider('everyFieldThatChecksSomething')]
	public function a_field_names_its_checks_with_its_own_enum(Field $field): void
	{
		$enum = $field::class . '\Check';

		$this->assertTrue(enum_exists($enum), "{$enum} exists");
		$this->assertTrue(is_a($enum, Check::class, true), "{$enum} is a Field\\Check");

		foreach ($field->constraints as $constraint) {
			$this->assertInstanceOf($enum, $constraint->code);
		}

		$this->assertEqualsCanonicalizing(
			array_map(static fn(Check $check): string => (string) $check->value, $enum::cases()),
			[...$field->constraints->names, ...(self::ESSENTIAL[$field::class] ?? [])],
		);
	}

	/**
	 * The checks a shape reports when a value is only half there, by field.
	 *
	 * @var array<class-string<Field>, list<string>>
	 */
	private const array ESSENTIAL = [
		Money::class => ['currencyRequired', 'amountRequired'],
		PhoneNumber::class => ['numberRequired', 'countryRequired'],
		Address::class => ['countryRequired'],
		CreditCard::class => ['numberRequired', 'expiryRequired'],
	];

	/**
	 * The part a check concerns is the check's, not the declaration's — so it is known for every
	 * case before any constraint is built, and cannot disagree between two places that build one.
	 */
	#[Test]
	#[DataProvider('everyFieldThatChecksSomething')]
	public function the_part_comes_from_the_check(Field $field): void
	{
		foreach ($field->constraints as $constraint) {
			$this->assertSame($constraint->code->part(), $constraint->part, $constraint->name);
			$this->assertSame((string) $constraint->code->value, $constraint->name);
		}
	}

	#[Test]
	public function a_verdict_carries_its_check(): void
	{
		$price = (new Definition('UTC', 'order'))->createMoneyField('price', ['AUD'])->minAmountOf('AUD', '10.00');

		$verdict = $price->validate((object) ['currency' => 'AUD', 'amount' => '5.00'])->forConstraint(Money\Check::MinAmount);

		$this->assertNotNull($verdict);
		$this->assertTrue($verdict->failed());
		$this->assertSame(Money\Check::MinAmount, $verdict->code);
		$this->assertSame('minAmount', $verdict->name);
		$this->assertSame(Money\Part::Amount, $verdict->part);
	}

	#[Test]
	public function a_check_is_looked_up_by_its_case_or_by_its_wire_name(): void
	{
		$nickname = (new Definition('UTC', 'profile'))->createTextField('nickname')->minLengthOf(2);
		$result = $nickname->validate('x');

		$this->assertInstanceOf(ResolvedField::class, $result);
		$this->assertSame($result->forConstraint('minLength'), $result->forConstraint(Text\Check::MinLength));
		$this->assertSame($result->constraints->named('minLength'), $result->constraints->named(Text\Check::MinLength));
		$this->assertSame($nickname->constraints->named('minLength'), $nickname->constraints->named(Text\Check::MinLength));
		$this->assertNotNull($nickname->constraints->named(Text\Check::MinLength));
	}

	/**
	 * Two fields may share a wire name, so one sentence in a pack serves both — and still be
	 * different checks. A case names the check of one kind of field, so another field's case
	 * finds nothing, where its wire name would.
	 */
	#[Test]
	public function another_fields_check_is_not_this_fields_check(): void
	{
		$nickname = (new Definition('UTC', 'profile'))->createTextField('nickname')->minLengthOf(2);
		$result = $nickname->validate('x');

		$this->assertInstanceOf(ResolvedField::class, $result);
		$this->assertSame(Text\Check::MinLength->value, Password\Check::MinLength->value);
		$this->assertNull($result->forConstraint(Password\Check::MinLength));
		$this->assertNull($result->constraints->named(Password\Check::MinLength));
		$this->assertNull($nickname->constraints->named(Password\Check::MinLength));
	}

	#[Test]
	public function the_wire_is_unchanged(): void
	{
		$price = (new Definition('UTC', 'order'))->createMoneyField('price', ['AUD']);
		$verdict = $price->validate((object) ['currency' => 'AUD', 'amount' => '5.00'])->forConstraint(Money\Check::AllowedCurrencies);

		$this->assertNotNull($verdict);
		$this->assertSame(
			['name' => 'allowedCurrencies', 'status' => 'passed', 'part' => 'currency', 'bound' => ['AUD']],
			$verdict->jsonSerialize(),
		);
	}
}
