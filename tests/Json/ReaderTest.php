<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Exception\InvalidConfiguration;
use Meraki\Schema\Exception\MalformedDocument;
use Meraki\Schema\Field;
use Meraki\Schema\Field\Slot\FixedSource;
use Meraki\Schema\Field\Slot\Type;
use Brick\DateTime\Clock\FixedClock;
use Brick\DateTime\Instant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A document is data from somewhere else, so the reader trusts none of it.
 *
 * Every field is rebuilt through its own constructor and withers, so a document cannot describe a
 * field that code could not have built. Everything the withers cannot check — a key nobody
 * defined, a value of the wrong JSON type, a type the format does not have — is refused before a
 * wither is called, as a {@see MalformedDocument} saying where.
 */
#[Group('json')]
#[CoversClass(Reader::class)]
#[CoversClass(Read::class)]
#[CoversClass(MalformedDocument::class)]
#[CoversClass(Version::class)]
final class ReaderTest extends TestCase
{
	/**
	 * @param list<array<string, mixed>> $fields
	 * @param list<array<string, mixed>> $rules
	 */
	private static function document(array $fields, array $rules = []): string
	{
		return (string) json_encode([
			'$schema' => Version::V1->value,
			'name' => 'test',
			'timeZone' => 'UTC',
			'fields' => $fields,
			'rules' => $rules,
		]);
	}

	#[Test]
	public function it_reads_a_schema(): void
	{
		$schema = (new Reader())->read(self::document([
			['type' => 'text', 'name' => 'username', 'minLength' => 3],
		]));

		$this->assertSame('test', (string) $schema->name);
		$this->assertSame(3, $schema->fields->getByName('username')->minLength);
	}

	/**
	 * The definition format was first published as v1.json, and every document written before it
	 * was renamed definition-v1.json names that. It is the same edition under its first name, so
	 * those documents read as they always did.
	 */
	#[Test]
	public function it_reads_a_document_naming_the_format_by_its_first_name(): void
	{
		$schema = (new Reader())->read((string) json_encode([
			'$schema' => 'https://raw.githubusercontent.com/merakiframework/schema-spec/main/v1.json',
			'name' => 'test',
			'timeZone' => 'UTC',
			'fields' => [['type' => 'text', 'name' => 'username']],
			'rules' => [],
		]));

		$this->assertSame('test', (string) $schema->name);
		$this->assertSame(Version::V1, Version::named('https://raw.githubusercontent.com/merakiframework/schema-spec/main/v1.json'));
		$this->assertSame(Version::V1, Version::named('https://raw.githubusercontent.com/merakiframework/schema-spec/main/definition-v1.json'));
		$this->assertNull(Version::named('https://raw.githubusercontent.com/merakiframework/schema-spec/main/resolution-v1.json'));
	}

	/** @return iterable<string, array{string}> */
	public static function documentsThatAreNotSchemas(): iterable
	{
		yield 'not JSON' => ['{"name": '];
		yield 'not an object' => ['["a"]'];
		yield 'no version' => ['{"name": "test", "timeZone": "UTC", "fields": [], "rules": []}'];
		yield 'a version this library does not read' => [
			'{"$schema": "https://example.test/v9.json", "name": "test", "timeZone": "UTC", "fields": [], "rules": []}',
		];
		yield 'a resolution, which is an answer and not a schema' => [
			'{"$schema": "' . ResolutionVersion::V1->value . '", "name": "test", "timeZone": "UTC", "fields": [], "rules": []}',
		];
		yield 'a key the format does not have' => [
			'{"$schema": "' . Version::V1->value . '", "name": "test", "timeZone": "UTC", "fields": [], "rules": [], "extra": 1}',
		];
		yield 'no name' => ['{"$schema": "' . Version::V1->value . '", "timeZone": "UTC", "fields": [], "rules": []}'];
		yield 'no time zone' => ['{"$schema": "' . Version::V1->value . '", "name": "t", "fields": [], "rules": []}'];
		yield 'fields that are not a list' => [
			'{"$schema": "' . Version::V1->value . '", "name": "t", "timeZone": "UTC", "fields": {}, "rules": []}',
		];
	}

	#[Test]
	#[DataProvider('documentsThatAreNotSchemas')]
	public function it_refuses_a_document_that_is_not_a_schema(string $json): void
	{
		$this->expectException(MalformedDocument::class);

		(new Reader())->read($json);
	}

	/**
	 * Unknown types are refused outright rather than skipped or guessed at. The format describes
	 * every type there is, so one it does not describe is a document from somewhere else.
	 */
	#[Test]
	public function it_refuses_a_field_type_the_format_does_not_describe(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('parcel-weight');

		(new Reader())->read(self::document([['type' => 'parcel-weight', 'name' => 'weight']]));
	}

	#[Test]
	public function it_refuses_a_property_the_field_does_not_have(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('minValue');

		(new Reader())->read(self::document([['type' => 'text', 'name' => 'username', 'minValue' => 3]]));
	}

	#[Test]
	public function it_refuses_a_value_of_the_wrong_json_type(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('/fields/0/minLength');

		(new Reader())->read(self::document([['type' => 'text', 'name' => 'username', 'minLength' => '3']]));
	}

	/**
	 * Well formed, and something the field itself refuses. The reader does not repeat the field's
	 * checks; it calls the wither, which raises exactly what it raises for code.
	 */
	#[Test]
	public function it_refuses_what_the_field_would_refuse_in_code(): void
	{
		$this->expectException(InvalidConfiguration::class);

		(new Reader())->read(self::document([['type' => 'password', 'name' => 'secret', 'minLength' => 4]]));
	}

	/**
	 * One bound said two ways. Replaying both withers would keep whichever came second and say
	 * nothing about the first.
	 */
	#[Test]
	public function it_refuses_both_an_inclusive_and_an_exclusive_lower_bound(): void
	{
		$this->expectException(MalformedDocument::class);

		(new Reader())->read(self::document([
			['type' => 'date', 'name' => 'starts', 'from' => '2026-01-01', 'after' => '2026-01-01'],
		]));
	}

	#[Test]
	public function a_slot_is_rebuilt_with_the_source_its_id_names(): void
	{
		$source = FixedSource::named('consults', Type::DateTime, '2026-10-13T09:40');

		$schema = (new Reader(sources: [$source]))->read(self::document([
			['type' => 'slot', 'name' => 'appointment', 'source' => 'consults', 'slotType' => 'date-time'],
		]));

		$this->assertSame($source, $schema->fields->getByName('appointment')->source);
	}

	#[Test]
	public function it_refuses_a_slot_whose_source_it_was_not_given(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('consults');

		(new Reader())->read(self::document([
			['type' => 'slot', 'name' => 'appointment', 'source' => 'consults', 'slotType' => 'date-time'],
		]));
	}

	/**
	 * A reader in another language takes the type from the document. If the source here offers
	 * something else, the two would validate different things under one name.
	 */
	#[Test]
	public function it_refuses_a_slot_type_its_source_does_not_offer(): void
	{
		$this->expectException(MalformedDocument::class);

		(new Reader(sources: [FixedSource::named('consults', Type::Time)]))->read(self::document([
			['type' => 'slot', 'name' => 'appointment', 'source' => 'consults', 'slotType' => 'date-time'],
		]));
	}

	#[Test]
	public function two_sources_cannot_share_an_id(): void
	{
		$this->expectException(InvalidConfiguration::class);

		new Reader(sources: [FixedSource::named('consults', Type::Time), FixedSource::named('consults', Type::Date)]);
	}

	/**
	 * The clock is not part of a document — it is where *now* comes from on this machine — so the
	 * reader is handed one, as a schema is.
	 */
	#[Test]
	public function a_card_is_judged_against_the_readers_clock(): void
	{
		$clock = new FixedClock(Instant::of(1_900_000_000));

		$schema = (new Reader(clock: $clock))->read(self::document([
			['type' => 'credit-card', 'name' => 'card', 'mustExpireInFuture' => true],
		]));

		$card = $schema->fields->getByName('card');

		$this->assertInstanceOf(Field\CreditCard::class, $card);
		$this->assertSame($clock, $card->clock);
	}

	/**
	 * Read as code would take it, so a zone the time zone database does not name is refused the
	 * same way.
	 */
	#[Test]
	public function it_refuses_a_time_zone_that_is_not_a_region(): void
	{
		$this->expectException(InvalidConfiguration::class);

		(new Reader())->read(str_replace('"UTC"', '"+10:00"', self::document([])));
	}

	/**
	 * The zone is the document's, so a card read from it counts days where the schema is, whatever
	 * machine reads it.
	 */
	#[Test]
	public function a_card_counts_days_in_the_documents_time_zone(): void
	{
		$json = str_replace('"UTC"', '"Australia/Sydney"', self::document([
			['type' => 'credit-card', 'name' => 'card'],
		]));

		$card = (new Reader())->read($json)->fields->getByName('card');

		$this->assertInstanceOf(Field\CreditCard::class, $card);
		$this->assertSame('Australia/Sydney', $card->timeZone->getId());
	}

	#[Test]
	public function it_refuses_a_condition_the_format_does_not_describe(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('is_roughly');

		(new Reader())->read(self::document(
			[['type' => 'number', 'name' => 'age'], ['type' => 'text', 'name' => 'flag', 'optional' => true]],
			[[
				'when' => ['type' => 'is_roughly', 'scope' => '#/fields/age/value', 'expected' => 18],
				'then' => [['action' => 'ignore', 'field' => '#/fields/flag']],
			]],
		));
	}

	#[Test]
	public function it_refuses_an_outcome_the_format_does_not_describe(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('delete');

		(new Reader())->read(self::document(
			[['type' => 'number', 'name' => 'age'], ['type' => 'text', 'name' => 'flag', 'optional' => true]],
			[[
				'when' => ['type' => 'equals', 'scope' => '#/fields/age/value', 'expected' => 18],
				'then' => [['action' => 'delete', 'field' => '#/fields/flag']],
			]],
		));
	}

	/**
	 * A rule's change goes through the target field's own withers too, so a document cannot make
	 * a rule do what no author could have written.
	 */
	#[Test]
	public function a_rule_cannot_change_what_no_wither_changes(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('cases');

		(new Reader())->read(self::document(
			[['type' => 'number', 'name' => 'age'], ['type' => 'enum', 'name' => 'size', 'cases' => ['s', 'm']]],
			[[
				'when' => ['type' => 'equals', 'scope' => '#/fields/age/value', 'expected' => 18],
				'then' => [['action' => 'reconfigure', 'field' => '#/fields/size', 'changes' => ['cases' => ['xl']]]],
			]],
		));
	}

	// ── a change to a map ─────────────────────────────────────────────────────────────────

	/**
	 * A deposit in AUD or USD, at least 10 AUD, and a rule making the given change to it.
	 *
	 * @param array<string, mixed> $changes
	 */
	private static function depositDocument(array $changes): string
	{
		return self::document(
			[
				['type' => 'boolean', 'name' => 'flag'],
				[
					'type' => 'money',
					'name' => 'deposit',
					'allowedCurrencies' => ['AUD' => 2, 'USD' => 2],
					'minAmounts' => ['AUD' => '10.00'],
				],
			],
			[[
				'when' => ['type' => 'equals', 'scope' => '#/fields/flag/value', 'expected' => true],
				'then' => [['action' => 'reconfigure', 'field' => '#/fields/deposit', 'changes' => $changes]],
			]],
		);
	}

	private static function depositOf(string $currency, string $amount): object
	{
		return (object) ['flag' => true, 'deposit' => (object) ['currency' => $currency, 'amount' => $amount]];
	}

	/**
	 * A change to a map is a JSON Merge Patch (RFC 7386): the entries it names are set, and the
	 * rest of the map is left as it is.
	 */
	#[Test]
	public function a_change_to_a_map_sets_the_entries_it_names_and_keeps_the_rest(): void
	{
		$schema = (new Reader())->read(self::depositDocument(['allowedCurrencies' => ['NZD' => 2]]));

		$this->assertFalse($schema->validate(self::depositOf('NZD', '1.00'))->anyFailed(), 'NZD is allowed.');
		$this->assertTrue($schema->validate(self::depositOf('AUD', '5.00'))->anyFailed(), 'The AUD floor is kept.');
		$this->assertFalse($schema->validate(self::depositOf('USD', '1.00'))->anyFailed(), 'USD is still allowed.');
	}

	#[Test]
	public function a_null_entry_in_a_change_removes_it(): void
	{
		$schema = (new Reader())->read(self::depositDocument(['minAmounts' => ['AUD' => null]]));

		$this->assertFalse($schema->validate(self::depositOf('AUD', '5.00'))->anyFailed());
	}

	/**
	 * Removing an entry goes round the withers, since no wither removes one. So the field it leaves
	 * has to be one the withers could build, or a document could describe what no author could:
	 * here, a floor for a currency that is no longer allowed.
	 */
	#[Test]
	public function a_change_cannot_remove_an_entry_that_another_still_needs(): void
	{
		$this->expectException(InvalidConfiguration::class);
		$this->expectExceptionMessage('AUD');

		(new Reader())->read(self::depositDocument(['allowedCurrencies' => ['AUD' => null]]));
	}

	/**
	 * Null means "remove" only in a change, where there is something to remove it from. A field's
	 * own document describes every entry it has.
	 */
	#[Test]
	public function a_field_document_cannot_hold_a_null_entry(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('/fields/0/minAmounts/AUD');

		(new Reader())->read(self::document([
			['type' => 'money', 'name' => 'deposit', 'allowedCurrencies' => ['AUD' => 2], 'minAmounts' => ['AUD' => null]],
		]));
	}

	/**
	 * A list's entries have no names to patch by, so a change to one is still the whole list.
	 */
	#[Test]
	public function a_change_to_a_list_cannot_be_written_as_a_patch(): void
	{
		$this->expectException(MalformedDocument::class);

		(new Reader())->read(self::document(
			[['type' => 'boolean', 'name' => 'flag'], ['type' => 'email_address', 'name' => 'email', 'allowedDomains' => ['example.test']]],
			[[
				'when' => ['type' => 'equals', 'scope' => '#/fields/flag/value', 'expected' => true],
				'then' => [['action' => 'reconfigure', 'field' => '#/fields/email', 'changes' => ['allowedDomains' => ['0' => null]]]],
			]],
		));
	}

	// ── how present each part is ──────────────────────────────────────────────────────────

	#[Test]
	public function how_present_each_part_is_is_read_through_the_withers(): void
	{
		$schema = (new Reader())->read(self::document([
			['type' => 'address', 'name' => 'home', 'partPresence' => ['dependent_locality' => 'optional', 'postal_code' => 'ignored']],
			['type' => 'credit-card', 'name' => 'card', 'partPresence' => ['name' => 'required']],
		]));

		$home = $schema->fields->getByName('home');
		$card = $schema->fields->getByName('card');

		$this->assertInstanceOf(Field\Address::class, $home);
		$this->assertInstanceOf(Field\CreditCard::class, $card);
		$this->assertSame(Field\Presence::Optional, $home->partPresence->of(Field\Address\Part::DependentLocality));
		$this->assertSame(Field\Presence::Ignored, $home->partPresence->of(Field\Address\Part::PostalCode));
		$this->assertSame(Field\Presence::Required, $card->partPresence->of(Field\CreditCard\Part::Name));
	}

	#[Test]
	public function a_part_the_value_does_not_have_is_refused(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('/fields/0/partPresence/postcode');

		(new Reader())->read(self::document([
			['type' => 'address', 'name' => 'home', 'partPresence' => ['postcode' => 'ignored']],
		]));
	}

	#[Test]
	public function a_presence_the_format_does_not_describe_is_refused(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('/fields/0/partPresence/postal_code');

		(new Reader())->read(self::document([
			['type' => 'address', 'name' => 'home', 'partPresence' => ['postal_code' => 'maybe']],
		]));
	}

	/**
	 * The country is essential to an address, so no wither changes how present it is and neither
	 * can a document.
	 */
	#[Test]
	public function an_essential_part_cannot_be_given_a_presence(): void
	{
		$this->expectException(InvalidConfiguration::class);
		$this->expectExceptionMessage('country');

		(new Reader())->read(self::document([
			['type' => 'address', 'name' => 'home', 'partPresence' => ['country' => 'optional']],
		]));
	}

	/**
	 * No wither takes a part back to the presence its type would give it, so a change cannot
	 * either. A rule that wants it back says what it should be.
	 */
	#[Test]
	public function a_change_cannot_take_a_parts_presence_out(): void
	{
		$this->expectException(MalformedDocument::class);
		$this->expectExceptionMessage('partPresence/street');

		(new Reader())->read(self::document(
			[['type' => 'boolean', 'name' => 'flag'], ['type' => 'address', 'name' => 'home', 'partPresence' => ['street' => 'ignored']]],
			[[
				'when' => ['type' => 'equals', 'scope' => '#/fields/flag/value', 'expected' => true],
				'then' => [['action' => 'reconfigure', 'field' => '#/fields/home', 'changes' => ['partPresence' => ['street' => null]]]],
			]],
		));
	}
}
