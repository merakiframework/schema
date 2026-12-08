<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\AggregatedValidationResult;
use Meraki\Schema\Api\SealedFieldTest;
use Meraki\Schema\Definition;
use Meraki\Schema\Field;
use Meraki\Schema\Field\ConstraintValidationResult;
use Meraki\Schema\Field\ShapeValidationResult;
use Meraki\Schema\Field\Slot\FixedSource;
use Meraki\Schema\FieldName;
use Meraki\Schema\Rule\Quantifier;
use Meraki\Schema\ValueScope;
use Brick\DateTime\TimeZoneRegion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Written down and read back, a schema is the schema it was.
 *
 * Swept over every field type, so a field added later without a document form fails here the
 * day it is added — which is the drift a separate serialisation package let through for a whole
 * major version.
 */
#[Group('json')]
#[CoversClass(Reader::class)]
#[CoversClass(FieldDocument::class)]
#[CoversClass(Read::class)]
final class RoundTripTest extends TestCase
{
	/**
	 * One field of every type, configured away from its defaults, and a value to validate.
	 *
	 * @return iterable<string, array{Field, mixed}>
	 */
	public static function configuredFields(): iterable
	{
		$n = static fn(string $name): FieldName => new FieldName($name);

		yield 'Address' => [
			(new Field\Address($n('venue'), ['AU', 'NZ']))
				->minPrecisionOf(Field\Address\Precision::Locality)
				->mustBeVisitable()
				->makePartOptional(Field\Address\Part::DependentLocality)
				->ignorePart(Field\Address\Part::PostalCode),
			(object) ['street' => ['1 Test St'], 'locality' => 'Sydney', 'subdivision' => 'NSW', 'postal_code' => '2000', 'country' => 'AU'],
		];
		yield 'Boolean' => [(new Field\Boolean($n('terms')))->mustBeAccepted(), true];
		yield 'Collection' => [
			(new Field\Collection($n('lines'), new Field\Text($n('sku')), (new Field\Number($n('qty')))->minValueOf(1)))
				->minCountOf(2)
				->maxCountOf(5)
				->allowDuplicates(),
			[(object) ['sku' => 'A1', 'qty' => '2'], (object) ['sku' => 'B2', 'qty' => '0']],
		];
		yield 'CreditCard' => [
			(new Field\CreditCard($n('card'), TimeZoneRegion::of('UTC')))
				->mustExpireInFuture()
				->makePartRequired(Field\CreditCard\Part::Name)
				->ignorePart(Field\CreditCard\Part::SecurityCode),
			(object) ['number' => '4014 1828 2909 8807', 'expiry' => '2029-07', 'name' => 'K Miller', 'security_code' => '936'],
		];
		yield 'Date' => [
			(new Field\Date($n('starts')))->from('2026-01-01')->until('2027-01-01')->atIntervalsOf('P7D'),
			'2026-01-09',
		];
		yield 'DateTime' => [
			(new Field\DateTime($n('at'), Field\DateTime\TimePrecision::Seconds, Field\DateTime\PrecisionPolicy::Reject))
				->after('2026-01-01T09:00')
				->through('2026-12-31T17:00')
				->atIntervalsOf('PT30M'),
			'2026-03-01T09:30:00',
		];
		yield 'Duration' => [
			(new Field\Duration($n('length')))->minValueOf('PT15M')->maxValueOf('PT2H')->inIncrementsOf('PT15M'),
			'PT40M',
		];
		yield 'EmailAddress' => [
			(new Field\EmailAddress($n('email')))->minLengthOf(6)->allowDomains('example.test', 'example.org'),
			'kim@elsewhere.test',
		];
		yield 'Enum' => [
			(new Field\Enum($n('size'), ['s', 'm', 'l']))->makeOptional()->defaultsTo('m'),
			'xl',
		];
		yield 'File' => [
			(new Field\File($n('cv')))->minSizeOf(10)->maxSizeOf(1000)->allowTypes('application/pdf'),
			(object) ['name' => 'cv.txt', 'type' => 'text/plain', 'size' => 5000],
		];
		yield 'Money' => [
			(new Field\Money($n('deposit'), ['AUD' => 2, 'USD' => 2]))
				->minAmountOf('AUD', '10.00')
				->maxAmountOf('USD', '500.00'),
			(object) ['currency' => 'AUD', 'amount' => '5.00'],
		];
		yield 'Name' => [(new Field\Name($n('organiser')))->minLengthOf(2)->maxLengthOf(70), 'K'];
		yield 'Number' => [
			(new Field\Number($n('rate'), 2))->minValueOf('0.5')->maxValueOf('100')->inIncrementsOf('0.25')->maxPrecisionOf(5),
			'12.30',
		];
		yield 'Password' => [
			(new Field\Password($n('secret')))
				->minLengthOf(12)
				->minStrengthOf(Field\Password\Strength::Strong)
				->minNumberOfDigits(1),
			'short',
		];
		yield 'PhoneNumber' => [
			(new Field\PhoneNumber($n('mobile'), ['AU']))->ofType(Field\PhoneNumber\Type::Mobile),
			(object) ['number' => '02 9999 9999', 'country' => 'AU'],
		];
		yield 'Slot' => [
			new Field\Slot($n('appointment'), FixedSource::named('consults', Field\Slot\Type::DateTime, '2026-10-13T09:40')),
			'2026-10-13T10:20',
		];
		yield 'Text' => [(new Field\Text($n('username')))->minLengthOf(3)->maxLengthOf(20)->mustMatch('/^[a-z]+$/'), 'Ab'];
		yield 'Time' => [
			(new Field\Time($n('opens'), Field\Time\Precision::Seconds))->from('09:00')->until('17:00')->atIntervalsOf('PT15M'),
			'08:45',
		];
		yield 'Uri' => [(new Field\Uri($n('site')))->allowSchemes('https')->maxLengthOf(200), 'http://example.test'];
		yield 'Uuid' => [(new Field\Uuid($n('id')))->allowVersions(4, 7), '3f2504e0-4f89-11d3-9a0c-0305e82c3301'];
	}

	#[Test]
	public function every_field_type_has_a_configured_example_here(): void
	{
		$swept = array_keys(iterator_to_array(SealedFieldTest::fields()));
		$here = array_keys(iterator_to_array(self::configuredFields()));

		$this->assertSame($swept, $here, 'A field type with no example here has no proof it survives being written down.');
	}

	#[Test]
	#[DataProvider('configuredFields')]
	public function a_field_reads_back_as_the_field_it_was(Field $field, mixed $sample): void
	{
		$schema = (new Definition('UTC', 'round_trip'))->add($field);

		$read = self::reader()->read((string) json_encode($schema));

		$this->assertJsonStringEqualsJsonString((string) json_encode($schema), (string) json_encode($read));
	}

	/**
	 * The same document can in principle describe a field that behaves differently, if a reader
	 * got a property's meaning wrong. So the rebuilt field is asked the same question.
	 */
	#[Test]
	#[DataProvider('configuredFields')]
	public function a_field_read_back_reaches_the_same_verdicts(Field $field, mixed $sample): void
	{
		$schema = (new Definition('UTC', 'round_trip'))->add($field);
		$read = self::reader()->read((string) json_encode($schema));

		$this->assertSame(
			self::verdicts($field->validate($sample)),
			self::verdicts($read->fields->getByName($field->name)->validate($sample)),
		);
	}

	/** @return iterable<string, array{\Closure(Definition): void, object}> */
	public static function rules(): iterable
	{
		yield 'equals' => [static fn(Definition $s) => $s->addRule($s->when('age')->equals(18)->then(self::flag($s))), (object) ['age' => '18']];
		yield 'not equals' => [static fn(Definition $s) => $s->addRule($s->when('age')->notEquals(18)->then(self::flag($s))), (object) ['age' => '18']];
		yield 'at least' => [static fn(Definition $s) => $s->addRule($s->when('age')->isAtLeast(18)->then(self::flag($s))), (object) ['age' => '21']];
		yield 'greater than' => [static fn(Definition $s) => $s->addRule($s->when('age')->isGreaterThan(18)->then(self::flag($s))), (object) ['age' => '18']];
		yield 'at most' => [static fn(Definition $s) => $s->addRule($s->when('age')->isAtMost(18)->then(self::flag($s))), (object) ['age' => '18']];
		yield 'less than' => [static fn(Definition $s) => $s->addRule($s->when('age')->isLessThan(18)->then(self::flag($s))), (object) ['age' => '17']];
		yield 'between' => [static fn(Definition $s) => $s->addRule($s->when('starts')->isBetween('2026-01-01', '2026-12-31')->then(self::flag($s))), (object) ['starts' => '2026-06-01']];
		yield 'in' => [static fn(Definition $s) => $s->addRule($s->when('country')->isIn(['AU', 'NZ'])->then(self::flag($s))), (object) ['country' => 'NZ']];
		yield 'contains' => [static fn(Definition $s) => $s->addRule($s->when('notes')->contains('urgent')->then(self::flag($s))), (object) ['notes' => 'quite urgent']];
		yield 'matches' => [static fn(Definition $s) => $s->addRule($s->when('notes')->matches('/^INV-/')->then(self::flag($s))), (object) ['notes' => 'INV-42']];
		yield 'is empty' => [static fn(Definition $s) => $s->addRule($s->when('notes')->isEmpty()->then(self::flag($s))), (object) []];
		yield 'is not empty' => [static fn(Definition $s) => $s->addRule($s->when('notes')->isNotEmpty()->then(self::flag($s))), (object) ['notes' => 'x']];
		yield 'all of' => [
			static fn(Definition $s) => $s->addRule($s->allOf($s->when('age')->isAtLeast(18), $s->when('country')->equals('AU'))->then(self::flag($s))),
			(object) ['age' => '30', 'country' => 'AU'],
		];
		yield 'any of' => [
			static fn(Definition $s) => $s->addRule($s->anyOf($s->when('age')->isLessThan(18), $s->when('country')->equals('NZ'))->then(self::flag($s))),
			(object) ['age' => '30', 'country' => 'NZ'],
		];
		yield 'another field' => [
			static fn(Definition $s) => $s->addRule($s->when('notes')->equals(ValueScope::of('country'))->then(self::flag($s))),
			(object) ['notes' => 'AU', 'country' => 'AU'],
		];
		yield 'every row' => [
			static fn(Definition $s) => $s->addRule($s->fields->getByName('lines')->whereEvery('sku')->equals('A1')->then(self::flag($s))),
			(object) ['lines' => [(object) ['sku' => 'A1']]],
		];
		yield 'any row' => [
			static fn(Definition $s) => $s->addRule($s->fields->getByName('lines')->whereAny('sku')->equals('B2')->then(self::flag($s))),
			(object) ['lines' => [(object) ['sku' => 'A1'], (object) ['sku' => 'B2']]],
		];
		yield 'else and ignore' => [
			static fn(Definition $s) => $s->addRule($s->when('age')->isAtLeast(18)->then(self::flag($s))->elseIgnore('notes')),
			(object) ['age' => '12', 'notes' => 'dropped'],
		];
	}

	#[Test]
	#[DataProvider('rules')]
	public function a_rule_reads_back_as_the_rule_it_was(\Closure $addRule, object $data): void
	{
		$schema = self::ruleSchema();
		$addRule($schema);

		$read = self::reader()->read((string) json_encode($schema));

		$this->assertJsonStringEqualsJsonString((string) json_encode($schema), (string) json_encode($read));
		$this->assertSame(
			$schema->validate($data)->forField('flag')->field->optional,
			$read->validate($data)->forField('flag')->field->optional,
		);
	}

	/**
	 * A rule's change to a map is written as the entries it changed, and read back by laying them
	 * over the field. Reading `allowedCurrencies` as a whole list to replace used to clear the
	 * bounds with it, so a rule that only allowed one more currency came back taking the authored
	 * minimum away.
	 *
	 * @return iterable<string, array{\Closure(Field\Money): Field\Money, string, list<array{string, string}>}>
	 */
	public static function mapChanges(): iterable
	{
		$aud5 = ['AUD', '5.00'];
		$nzd1 = ['NZD', '1.00'];
		$usd25 = ['USD', '25.00'];

		yield 'an entry added' => [
			static fn(Field\Money $m) => $m->allowCurrencies(['NZD']),
			'{"allowedCurrencies": {"NZD": 2}}',
			[$aud5, $nzd1],
		];
		yield 'an entry set' => [
			static fn(Field\Money $m) => $m->minAmountOf('USD', '30.00'),
			'{"minAmounts": {"USD": "30.00"}}',
			[$aud5, $usd25],
		];
		yield 'entries removed' => [
			static fn(Field\Money $m) => $m->clearAllowedCurrencies()->allowCurrencies(['NZD']),
			'{"allowedCurrencies": {"AUD": null, "USD": null, "NZD": 2}, "minAmounts": {"AUD": null}}',
			[$aud5, $nzd1],
		];
		yield 'a bound removed and its currency kept' => [
			static fn(Field\Money $m) => $m->clearAllowedCurrencies()->allowCurrencies(['AUD' => 2, 'USD' => 2]),
			'{"minAmounts": {"AUD": null}}',
			[$aud5],
		];
	}

	/**
	 * @param \Closure(Field\Money): Field\Money $change
	 * @param list<array{string, string}> $deposits
	 */
	#[Test]
	#[DataProvider('mapChanges')]
	public function a_change_to_a_map_reads_back_as_the_change_it_was(\Closure $change, string $written, array $deposits): void
	{
		$schema = new Definition('UTC', 'booking');
		$flag = $schema->createBooleanField('flag');
		$deposit = $schema->createMoneyField('deposit', ['AUD' => 2, 'USD' => 2])->minAmountOf('AUD', '10.00');
		$schema->add($flag, $deposit);
		$schema->addRule($schema->when($flag)->equals(true)->then($change($deposit)));

		$read = self::reader()->read((string) json_encode($schema));

		$this->assertJsonStringEqualsJsonString(
			$written,
			(string) json_encode(json_decode((string) json_encode($schema))->rules[0]->then[0]->changes),
		);
		$this->assertJsonStringEqualsJsonString((string) json_encode($schema), (string) json_encode($read));

		foreach ($deposits as [$currency, $amount]) {
			$data = (object) ['flag' => true, 'deposit' => (object) ['currency' => $currency, 'amount' => $amount]];

			$this->assertSame(
				self::verdicts($schema->validate($data)->forField('deposit')),
				self::verdicts($read->validate($data)->forField('deposit')),
				"{$amount} {$currency} is judged the same once read back.",
			);
		}
	}

	/**
	 * How present a part is reads back through the same withers, and a rule saying so for one
	 * part is written as that part alone, so it lays over whatever the author or another rule
	 * said of the rest.
	 */
	#[Test]
	public function how_present_each_part_is_reads_back_as_it_was(): void
	{
		$schema = new Definition('UTC', 'enrolment');
		$flag = $schema->createBooleanField('flag');
		$home = $schema->createAddressField('home')->ignorePart(Field\Address\Part::Street);
		$schema->add($flag, $home);
		$schema->addRule($schema->when($flag)->equals(true)->then($home->makePartOptional(Field\Address\Part::DependentLocality)));

		$written = json_decode((string) json_encode($schema));
		$read = self::reader()->read((string) json_encode($schema));

		$this->assertJsonStringEqualsJsonString('{"street": "ignored"}', (string) json_encode($written->fields[1]->partPresence));
		$this->assertJsonStringEqualsJsonString('{"dependent_locality": "optional"}', (string) json_encode($written->rules[0]->then[0]->changes->partPresence));
		$this->assertJsonStringEqualsJsonString((string) json_encode($schema), (string) json_encode($read));

		$data = (object) ['flag' => true, 'home' => (object) ['dependent_locality' => 'Lake Macquarie', 'locality' => 'Cardiff', 'subdivision' => 'NSW', 'postal_code' => '2285', 'country' => 'AU']];

		$this->assertSame(
			self::verdicts($schema->validate($data)->forField('home')),
			self::verdicts($read->validate($data)->forField('home')),
		);
		$this->assertSame('Lake Macquarie', $read->validate($data)->forField('home')->value->dependentLocality);
	}

	#[Test]
	public function a_quantifier_survives_by_name(): void
	{
		$schema = self::ruleSchema();
		$schema->addRule($schema->fields->getByName('lines')->whereEvery('sku')->equals('A1')->then(self::flag($schema)));

		$written = json_decode((string) json_encode($schema), true);

		$this->assertSame(Quantifier::Every->value, $written['rules'][0]['when']['conditions'][0]['quantifier']);
	}

	public static function ruleSchema(): Definition
	{
		$schema = new Definition('UTC', 'rules');

		// Carries a row rule, so every case above also proves a collection's own rules survive.
		$lines = new Field\Collection(new FieldName('lines'), new Field\Text(new FieldName('sku')));
		$lines = $lines->makeOptional()->forEachRow(
			$lines->template[0]->when()->equals('X')->then($lines->template[0]->maxLengthOf(5)),
		);

		return $schema->add(
			$schema->createNumberField('age')->makeOptional(),
			$schema->createDateField('starts')->makeOptional(),
			$schema->createEnumField('country', ['AU', 'NZ', 'US'])->makeOptional(),
			$schema->createTextField('notes')->makeOptional(),
			$lines,
			$schema->createTextField('flag')->makeOptional(),
		);
	}

	private static function flag(Definition $schema): Field
	{
		return $schema->fields->getByName('flag')->makeRequired();
	}

	public static function reader(): Reader
	{
		// The same source the Slot example was built with, found again by its id.
		return new Reader(sources: [FixedSource::named('consults', Field\Slot\Type::DateTime, '2026-10-13T09:40')]);
	}

	/**
	 * @return array<string, string> shape and each constraint, by name, to its status
	 */
	private static function verdicts(AggregatedValidationResult $result): array
	{
		$verdicts = [];

		foreach ($result as $inner) {
			if ($inner instanceof ShapeValidationResult) {
				$verdicts['(shape)'] = $inner->status->name;
			}

			if ($inner instanceof ConstraintValidationResult) {
				$verdicts[$inner->name] = $inner->status->name;
			}
		}

		return $verdicts;
	}
}
