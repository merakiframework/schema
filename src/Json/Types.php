<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Exception\Unwritable;
use Meraki\Schema\Field;
use Meraki\Schema\Rule\Condition;

/**
 * The name each field type and each condition goes by in a document.
 *
 * One table, read in both directions, so the name a type is written under is the name it is read
 * by. The names are part of the format: a reader in another language dispatches on them.
 *
 * Fields are kebab-cased, as `meraki/schema-json` wrote them in 1.x; conditions are snake-cased, as
 * docs/ROADMAP.md recorded them when the matchers were designed. Both are published spellings, so
 * both are kept.
 *
 * Closed on purpose. A type this library does not ship has no name here, so it can be neither
 * written nor read: every reader then knows every type it can meet.
 *
 * @internal
 */
final class Types
{
	/** @var array<string, class-string<Field>> */
	public const FIELDS = [
		'address' => Field\Address::class,
		'boolean' => Field\Boolean::class,
		'collection' => Field\Collection::class,
		'credit-card' => Field\CreditCard::class,
		'date' => Field\Date::class,
		'date-time' => Field\DateTime::class,
		'duration' => Field\Duration::class,
		'email-address' => Field\EmailAddress::class,
		'enum' => Field\Enum::class,
		'file' => Field\File::class,
		'money' => Field\Money::class,
		'name' => Field\Name::class,
		'number' => Field\Number::class,
		'password' => Field\Password::class,
		'phone-number' => Field\PhoneNumber::class,
		'slot' => Field\Slot::class,
		'text' => Field\Text::class,
		'time' => Field\Time::class,
		'uri' => Field\Uri::class,
		'uuid' => Field\Uuid::class,
	];

	/** @var array<string, class-string<Condition>> */
	public const CONDITIONS = [
		'all_of' => Condition\AllOf::class,
		'any_of' => Condition\AnyOf::class,
		'equals' => Condition\Equals::class,
		'not_equals' => Condition\NotEquals::class,
		'at_least' => Condition\IsAtLeast::class,
		'greater_than' => Condition\IsGreaterThan::class,
		'at_most' => Condition\IsAtMost::class,
		'less_than' => Condition\IsLessThan::class,
		'between' => Condition\IsBetween::class,
		'in' => Condition\IsIn::class,
		'contains' => Condition\Contains::class,
		'matches' => Condition\Matches::class,
		'is_empty' => Condition\IsEmpty::class,
		'is_not_empty' => Condition\IsNotEmpty::class,
		'quantified' => Condition\Quantified::class,
	];

	/**
	 * @throws Unwritable if the format does not describe this type
	 */
	public static function ofField(Field $field): string
	{
		$name = array_search($field::class, self::FIELDS, true);

		return $name === false ? throw Unwritable::fieldType($field::class) : $name;
	}

	/**
	 * @throws Unwritable if the format does not describe this condition
	 */
	public static function ofCondition(Condition $condition): string
	{
		$name = array_search($condition::class, self::CONDITIONS, true);

		return $name === false ? throw Unwritable::condition($condition::class) : $name;
	}
}
