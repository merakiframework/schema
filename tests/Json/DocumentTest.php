<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\AtomicField;
use Meraki\Schema\Definition;
use Meraki\Schema\Exception\Unwritable;
use Meraki\Schema\Field;
use Meraki\Schema\Field\Slot\FixedSource;
use Meraki\Schema\Field\Slot\Type;
use Meraki\Schema\FieldName;
use Meraki\Schema\Rule\Matcher;
use Meraki\Schema\ValueScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a schema looks like written down.
 *
 * Pinned exactly, because this is the part other languages read: a key renamed here is a reader
 * in JavaScript or Rust that stops working, with nothing on the PHP side going red.
 */
#[Group('json')]
#[CoversClass(FieldDocument::class)]
#[CoversClass(Encode::class)]
#[CoversClass(Types::class)]
#[CoversClass(Version::class)]
#[CoversClass(Reader::class)]
final class DocumentTest extends TestCase
{
	#[Test]
	public function a_schema_is_written_as_the_document_other_languages_read(): void
	{
		$schema = new Definition('Australia/Sydney', 'booking');
		$standard = FixedSource::named('standard_consult', Type::DateTime);
		$extended = FixedSource::named('extended_consult', Type::DateTime);

		$schema->add(
			$service = $schema->createEnumField('service', ['standard', 'extended']),
			$appointment = $schema->createSlotField('appointment', $standard),
			$schema->createTextField('notes')->maxLengthOf(500)->makeOptional(),
			$reference = $schema->createTextField('deposit_reference')->makeOptional(),
		);
		$schema->addRules(
			$service->when()->equals('extended')->then($appointment->offeredBy($extended)),
			$appointment->when()->isBetween('2026-12-21T00:00', '2027-01-04T23:59')
				->then($reference->makeRequired())
				->elseIgnore('deposit_reference'),
		);

		$this->assertJsonStringEqualsJsonString(
			<<<'JSON'
			{
				"$schema": "https://raw.githubusercontent.com/merakiframework/schema-spec/main/definition-v1.json",
				"name": "booking",
				"timeZone": "Australia/Sydney",
				"fields": [
					{"type": "enum", "name": "service", "cases": ["standard", "extended"]},
					{"type": "slot", "name": "appointment", "source": "standard_consult", "slotType": "date-time"},
					{"type": "text", "name": "notes", "maxLength": 500, "optional": true},
					{"type": "text", "name": "deposit_reference", "optional": true}
				],
				"rules": [
					{
						"when": {"type": "all_of", "conditions": [
							{"type": "equals", "scope": "#/fields/service/value", "expected": "extended"}
						]},
						"then": [
							{"action": "reconfigure", "field": "#/fields/appointment", "changes": {"source": "extended_consult"}}
						]
					},
					{
						"when": {"type": "all_of", "conditions": [
							{
								"type": "between",
								"scope": "#/fields/appointment/value",
								"atLeast": "2026-12-21T00:00",
								"atMost": "2027-01-04T23:59"
							}
						]},
						"then": [
							{"action": "reconfigure", "field": "#/fields/deposit_reference", "changes": {"optional": false}}
						],
						"else": [
							{"action": "ignore", "field": "#/fields/deposit_reference"}
						]
					}
				]
			}
			JSON,
			(string) json_encode($schema),
		);

		// And back again, with the sources handed over by id — including the one a rule swaps in.
		$read = (new Reader(sources: [$standard, $extended]))->read((string) json_encode($schema));

		$this->assertJsonStringEqualsJsonString((string) json_encode($schema), (string) json_encode($read));
		$this->assertSame(
			'extended_consult',
			$read->validate((object) ['service' => 'extended', 'appointment' => '2026-10-13T09:40'])
				->forField('appointment')->forConstraint('available')->bound,
		);
	}

	/**
	 * Configuration narrows; a baseline is what a field already is before anyone configures it.
	 * A document carries the narrowing and never the baseline, so raising a baseline in the
	 * library reaches every stored document — and a fresh field writes only what it takes to
	 * build one.
	 */
	#[Test]
	public function a_field_writes_what_was_configured_and_never_its_baseline(): void
	{
		$password = new Field\Password(new FieldName('secret'));

		$this->assertSame(['type' => 'password', 'name' => 'secret'], $password->jsonSerialize());
		$this->assertSame(
			['type' => 'password', 'name' => 'secret', 'minLength' => 12],
			$password->minLengthOf(12)->jsonSerialize(),
		);
	}

	/**
	 * A cross-field comparison names the other side by scope, marked so it cannot be mistaken
	 * for a string that happens to look like a path.
	 */
	#[Test]
	public function a_comparison_with_another_field_writes_its_scope(): void
	{
		$schema = new Definition('UTC', 'shipping');
		$schema->add(
			$billing = $schema->createTextField('billing_postcode'),
			$schema->createTextField('shipping_postcode'),
			$same = $schema->createBooleanField('same_as_billing')->makeOptional(),
		);
		$schema->addRule(
			$billing->when()->equals(ValueScope::of('shipping_postcode'))->then($same->makeRequired()),
		);

		$written = json_decode((string) json_encode($schema), true);

		$this->assertSame(
			['$scope' => '#/fields/shipping_postcode/value'],
			$written['rules'][0]['when']['conditions'][0]['expected'],
		);
	}

	/**
	 * The format describes the field types this library ships and no others, so a reader in any
	 * language knows every type it can meet. Writing one it would refuse to read is refused here
	 * instead, where the author can do something about it.
	 */
	#[Test]
	public function a_field_type_the_format_does_not_describe_is_refused(): void
	{
		$custom = new readonly class(new FieldName('weight')) extends AtomicField {
			public function __construct(public FieldName $name)
			{
				parent::__construct();

				$this->constraints = $this->defineConstraints();
			}

			public function when(): Matcher\Basic
			{
				return new Matcher\Basic(ValueScope::of($this->name));
			}

			protected function parse(mixed $value): Field\ParsedValue
			{
				return new Field\Text\Value((string) $value);
			}

			protected function defineConstraints(): Field\Constraint\Set
			{
				return new Field\Constraint\Set();
			}
		};

		$this->expectException(Unwritable::class);

		json_encode($custom, JSON_THROW_ON_ERROR);
	}
}
