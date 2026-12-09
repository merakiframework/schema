<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Definition;
use Meraki\Schema\Field\Address;
use Meraki\Schema\Field\CreditCard;
use Meraki\Schema\Field\Password;
use Meraki\Schema\Field\Slot\FixedSource;
use Meraki\Schema\Field\Slot\Type;
use Meraki\Schema\Message\Mf2\Mf2Provider;
use Meraki\Schema\SchemaValidationResult;
use Brick\DateTime\Clock\FixedClock;
use Brick\DateTime\Instant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What one request came to, written down for a UI in any language.
 *
 * The definition document says what the author wrote. This one says what the schema made of one
 * request: each field *as it stood* after the rules, what was given, every verdict with the limit
 * it applied, and the messages already worded. A UI draws from this and nothing else — it never
 * applies a rule, knows a baseline or reads a language pack — which is what lets a form be drawn
 * in JavaScript, Swift or anything else without rebuilding this library there.
 *
 * Pinned exactly, for the reason {@see DocumentTest} is: a key renamed here is a UI somewhere else
 * that stops working, with nothing on the PHP side going red.
 */
#[Group('json')]
#[CoversClass(SchemaValidationResult::class)]
#[CoversClass(Encode::class)]
#[CoversClass(ResolutionVersion::class)]
#[CoversClass(Password\Result::class)]
final class ResolutionDocumentTest extends TestCase
{
	private const string PACK = __DIR__ . '/../fixtures/lang/basic';

	/** 2026-12-06T01:00:00Z */
	private const int NOW = 1_796_518_800;

	private static function booking(): Definition
	{
		$schema = new Definition('Australia/Sydney', 'booking', clock: new FixedClock(Instant::of(self::NOW)));

		$schema->add(
			$service = $schema->createEnumField('service', ['standard', 'extended']),
			$appointment = $schema->createSlotField(
				'appointment',
				FixedSource::named('standard_consult', Type::DateTime, '2026-10-13T09:00'),
			),
			$schema->createTextField('username')->minLengthOf(3),
			$schema->createPasswordField('secret'),
		);
		$schema->addRule(
			$service->when()->equals('extended')->then($appointment->offeredBy(
				FixedSource::named('extended_consult', Type::DateTime, '2026-10-13T09:40'),
			)),
		);

		return $schema;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function written(SchemaValidationResult $result): array
	{
		return json_decode((string) json_encode($result, JSON_THROW_ON_ERROR), true);
	}

	#[Test]
	public function a_result_is_written_as_the_document_a_ui_draws_from(): void
	{
		$schema = self::booking();

		$result = $schema->validate(
			(object) ['service' => 'extended', 'appointment' => '2026-10-13T10:20', 'username' => 'jo', 'secret' => 'hunter2'],
			locale: 'en',
			messages: Mf2Provider::fromDirectory(self::PACK),
		);

		$this->assertJsonStringEqualsJsonString(
			<<<JSON
			{
				"\$schema": "https://raw.githubusercontent.com/merakiframework/schema-spec/main/resolution-v1.json",
				"definition": {"name": "booking", "timeZone": "Australia/Sydney", "fingerprint": "{$schema->fingerprint()}"},
				"locale": "en",
				"evaluatedAt": "2026-12-06T01:00:00Z",
				"status": "failed",
				"fields": [
					{
						"field": {"type": "enum", "name": "service", "cases": ["standard", "extended"]},
						"given": "extended",
						"source": "submitted",
						"status": "passed",
						"shape": "passed",
						"constraints": [],
						"messages": [],
						"alteredByRule": false,
						"ignored": false
					},
					{
						"field": {"type": "slot", "name": "appointment", "source": "extended_consult", "slotType": "date-time"},
						"given": "2026-10-13T10:20",
						"source": "submitted",
						"status": "failed",
						"shape": "passed",
						"constraints": [{"name": "available", "status": "failed", "bound": "extended_consult"}],
						"messages": [],
						"alteredByRule": true,
						"ignored": false
					},
					{
						"field": {"type": "text", "name": "username", "minLength": 3},
						"given": "jo",
						"source": "submitted",
						"status": "failed",
						"shape": "passed",
						"constraints": [
							{"name": "minLength", "status": "failed", "bound": 3},
							{"name": "maxLength", "status": "skipped"},
							{"name": "pattern", "status": "skipped"}
						],
						"messages": ["Use at least 3 characters."],
						"alteredByRule": false,
						"ignored": false
					},
					{
						"field": {"type": "password", "name": "secret"},
						"given": null,
						"source": "submitted",
						"status": "failed",
						"shape": "passed",
						"constraints": [
							{"name": "minLength", "status": "failed", "bound": 8},
							{"name": "maxLength", "status": "skipped"},
							{"name": "minStrength", "status": "skipped"},
							{"name": "minUppercaseChars", "status": "skipped"},
							{"name": "minLowercaseChars", "status": "skipped"},
							{"name": "minDigits", "status": "skipped"},
							{"name": "minSymbols", "status": "skipped"}
						],
						"messages": ["Choose a passphrase of at least 8 characters."],
						"alteredByRule": false,
						"ignored": false,
						"strength": null
					}
				]
			}
			JSON,
			(string) json_encode($result),
		);
	}

	/**
	 * A form is drawn before anything is submitted, and that is the same document: every field
	 * pending, and every constraint listed with the limit it will apply — the baselines included,
	 * which the definition document never carries. That is where a UI gets `minlength="8"` for a
	 * password nobody configured.
	 */
	#[Test]
	public function the_blank_form_is_the_same_document_with_nothing_judged(): void
	{
		$written = self::written(self::booking()->resolve());

		$this->assertSame('pending', $written['status']);
		$this->assertNull($written['locale']);
		$this->assertSame(
			[
				'field' => ['type' => 'password', 'name' => 'secret'],
				'given' => null,
				'source' => 'none',
				'status' => 'pending',
				'shape' => 'pending',
				'constraints' => [
					['name' => 'minLength', 'status' => 'pending', 'bound' => 8],
					['name' => 'maxLength', 'status' => 'pending'],
					['name' => 'minStrength', 'status' => 'pending'],
					['name' => 'minUppercaseChars', 'status' => 'pending'],
					['name' => 'minLowercaseChars', 'status' => 'pending'],
					['name' => 'minDigits', 'status' => 'pending'],
					['name' => 'minSymbols', 'status' => 'pending'],
				],
				'messages' => [],
				'alteredByRule' => false,
				'ignored' => false,
				'strength' => null,
			],
			$written['fields'][3],
		);
	}

	/**
	 * The rules have already run, so the field a UI is handed is the one to draw. Asking for the
	 * extended consult moved the slot to the other source; a UI reading `source` fetches the right
	 * weeks without knowing a rule exists.
	 */
	#[Test]
	public function a_field_is_written_as_the_rules_left_it(): void
	{
		$schema = self::booking();

		$standard = self::written($schema->resolve((object) ['service' => 'standard']))['fields'][1];
		$extended = self::written($schema->resolve((object) ['service' => 'extended']))['fields'][1];

		$this->assertSame('standard_consult', $standard['field']['source']);
		$this->assertFalse($standard['alteredByRule']);
		$this->assertSame('extended_consult', $extended['field']['source']);
		$this->assertTrue($extended['alteredByRule']);
	}

	/**
	 * A document is a thing that gets logged, cached and stored. A secret written into one has
	 * left the request, so the fields that hold secrets withhold them: whatever was typed into a
	 * password comes back as nothing.
	 */
	#[Test]
	public function a_password_is_never_written_back(): void
	{
		$schema = new Definition('UTC', 'login');
		$schema->add($schema->createPasswordField('secret'));

		$json = (string) json_encode($schema->validate((object) ['secret' => 'correct horse battery staple']));

		$this->assertStringNotContainsString('correct horse', $json);
		$this->assertNull(json_decode($json, true)['fields'][0]['given']);
	}

	/**
	 * Only the parts that are secret: the expiry and the name are what the user typed and can be
	 * shown again, while the number and the security code have to be typed again.
	 */
	#[Test]
	public function a_cards_number_and_security_code_are_never_written_back(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createCreditCardField('card'));

		$json = (string) json_encode($schema->validate((object) ['card' => (object) [
			'number' => '4111 1111 1111 1111',
			'expiry' => '2030-12',
			'name' => 'J Citizen',
			'security_code' => '737',
		]]));

		// Compared value by value, not as one string: the document also carries a timestamp and a
		// hash, whose digits are anybody's, so "737" can turn up in them by chance.
		$written = self::scalarsIn(json_decode($json, true));

		$this->assertNotContains('737', $written);
		$this->assertEmpty(preg_grep('/4111\D?1111\D?1111\D?1111/', $written));
		$this->assertSame(
			['expiry' => '2030-12', 'name' => 'J Citizen'],
			json_decode($json, true)['fields'][0]['given'],
		);
	}

	/**
	 * Every value a decoded document holds, as text, however deep.
	 *
	 * @return list<string>
	 */
	private static function scalarsIn(mixed $decoded): array
	{
		if (is_array($decoded)) {
			return array_merge([], ...array_map(self::scalarsIn(...), array_values($decoded)));
		}

		return is_scalar($decoded) ? [(string) $decoded] : [];
	}

	/**
	 * A strength meter needs to know how strong the secret was, not the secret. A password's entry
	 * says which tier it reached — the tiers an author asks for with `minStrength` — and not the
	 * bits behind it: those are on one estimator's scale, so another implementation of this format
	 * could not reproduce them, and a UI would need the thresholds to label them.
	 */
	#[Test]
	public function a_password_entry_says_which_tier_the_secret_reached_and_nothing_more(): void
	{
		$schema = new Definition('UTC', 'signup');
		$schema->add($schema->createPasswordField('secret'));

		$entry = self::written($schema->validate((object) ['secret' => 'correct horse battery staple']))['fields'][0];

		$this->assertSame('paranoid', $entry['strength']);
		$this->assertNull($entry['given']);
		$this->assertArrayNotHasKey('entropy', $entry);
	}

	/**
	 * Null is "no tier to report": nothing was measured, or the secret fell below the weakest
	 * tier. The shape tells the two apart — a blank form is pending, a guessable secret passed it.
	 */
	#[Test]
	public function a_password_with_no_tier_to_report_has_a_strength_of_null(): void
	{
		$schema = new Definition('UTC', 'signup');
		$schema->add($schema->createPasswordField('secret'));

		$blank = self::written($schema->resolve())['fields'][0];
		$guessable = self::written($schema->validate((object) ['secret' => 'password']))['fields'][0];

		// Present and null, not left out: a missing key reads as null too, and says nothing.
		$this->assertArrayHasKey('strength', $blank);
		$this->assertNull($blank['strength']);
		$this->assertSame('pending', $blank['shape']);
		$this->assertArrayHasKey('strength', $guessable);
		$this->assertNull($guessable['strength']);
		$this->assertSame('passed', $guessable['shape']);
	}

	/**
	 * Measured whether or not the field asks for a floor, and whatever the verdict: a secret that
	 * failed a different constraint still moves the meter.
	 */
	#[Test]
	public function the_strength_is_written_whatever_the_verdict(): void
	{
		$schema = new Definition('UTC', 'signup');
		$schema->add($schema->createPasswordField('secret')->maxLengthOf(12));

		$entry = self::written($schema->validate((object) ['secret' => 'correct horse battery staple']))['fields'][0];

		$this->assertSame('failed', $entry['status']);
		$this->assertSame('paranoid', $entry['strength']);
	}

	#[Test]
	public function only_a_password_entry_has_a_strength(): void
	{
		foreach (self::written(self::booking()->resolve())['fields'] as $entry) {
			$this->assertSame(
				$entry['field']['type'] === 'password',
				array_key_exists('strength', $entry),
				$entry['field']['name'],
			);
		}
	}

	/**
	 * How present each part of a value is on this request, so a form draws a box for every part it
	 * wants and none for a part it would throw away, without knowing any country's format.
	 */
	#[Test]
	public function an_address_entry_says_how_present_each_part_is(): void
	{
		$schema = new Definition('UTC', 'enrolment');
		$schema->add($schema->createAddressField('home', ['AU'])->makePartOptional(Address\Part::DependentLocality));

		$this->assertSame(
			[
				'street' => 'required',
				'dependent_locality' => 'optional',
				'locality' => 'required',
				'subdivision' => 'required',
				'postal_code' => 'required',
				'country' => 'required',
			],
			self::written($schema->resolve())['fields'][0]['parts'],
		);
	}

	/**
	 * Null is "it depends on what is submitted": a form offering several countries cannot know
	 * whether to draw a postcode box until somebody picks one.
	 */
	#[Test]
	public function a_part_that_waits_on_the_country_is_null_until_there_is_one(): void
	{
		$schema = new Definition('UTC', 'enrolment');
		$schema->add($schema->createAddressField('home'));

		$this->assertSame(
			['street' => null, 'dependent_locality' => null, 'locality' => null, 'subdivision' => null, 'postal_code' => null, 'country' => 'required'],
			self::written($schema->resolve())['fields'][0]['parts'],
		);

		$entry = self::written($schema->validate((object) ['home' => (object) [
			'street' => ['1 Queen St'],
			'locality' => 'Auckland',
			'postal_code' => '1010',
			'country' => 'NZ',
		]]))['fields'][0];

		$this->assertSame(
			['street' => 'required', 'dependent_locality' => 'optional', 'locality' => 'required', 'subdivision' => 'ignored', 'postal_code' => 'required', 'country' => 'required'],
			$entry['parts'],
		);
	}

	#[Test]
	public function a_card_entry_says_the_name_and_security_code_are_optional(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createCreditCardField('card')->makePartRequired(CreditCard\Part::SecurityCode));

		$this->assertSame(
			['number' => 'required', 'expiry' => 'required', 'name' => 'optional', 'security_code' => 'required'],
			self::written($schema->resolve())['fields'][0]['parts'],
		);
	}

	/**
	 * Every part of these is essential, so each is always required. Written all the same, so a
	 * reader drawing parts never has to know which kinds of value have a say in it.
	 */
	#[Test]
	public function a_value_whose_every_part_is_essential_requires_every_part(): void
	{
		$schema = new Definition('UTC', 'listing');
		$schema->add(
			$schema->createMoneyField('price', ['AUD' => 2]),
			$schema->createPhoneNumberField('phone', ['AU']),
			$schema->createFileField('photo'),
		);

		$fields = self::written($schema->resolve())['fields'];

		$this->assertSame(['currency' => 'required', 'amount' => 'required'], $fields[0]['parts']);
		$this->assertSame(['number' => 'required', 'country' => 'required'], $fields[1]['parts']);
		$this->assertSame(['name' => 'required', 'type' => 'required', 'size' => 'required'], $fields[2]['parts']);
	}

	#[Test]
	public function only_an_entry_for_a_value_with_parts_says_how_present_they_are(): void
	{
		foreach (self::written(self::booking()->resolve())['fields'] as $entry) {
			$this->assertArrayNotHasKey('parts', $entry, $entry['field']['name']);
		}
	}

	/**
	 * A collection carries a result per row, and each row's fields are written the way any field
	 * is — so a password inside a row is withheld there, and from the collection's own copy of
	 * what was given.
	 */
	#[Test]
	public function a_collection_writes_every_row_and_withholds_secrets_inside_them(): void
	{
		$schema = new Definition('UTC', 'household');
		$schema->add($schema->createCollectionField(
			'members',
			$schema->createTextField('name'),
			$schema->createPasswordField('pin'),
		));

		$json = (string) json_encode($schema->validate((object) ['members' => [
			'first' => (object) ['name' => 'Ann', 'pin' => 'ann-secret-pin'],
		]]));
		$members = json_decode($json, true)['fields'][0];

		$this->assertStringNotContainsString('ann-secret-pin', $json);
		$this->assertSame(['first' => ['name' => 'Ann', 'pin' => null]], $members['given']);
		$this->assertSame('first', $members['items'][0]['key']);
		$this->assertSame('passed', $members['items'][0]['status']);
		$this->assertSame(['name', 'pin'], array_column(array_column($members['items'][0]['fields'], 'field'), 'name'));
		$this->assertSame('Ann', $members['items'][0]['fields'][0]['given']);
		$this->assertNull($members['items'][0]['fields'][1]['given']);
		$this->assertArrayHasKey('strength', $members['items'][0]['fields'][1]);
		$this->assertArrayNotHasKey('strength', $members);
	}

	/**
	 * A field made of parts gets its messages grouped by part, as {@see \Meraki\Schema\Message\PartedSet}
	 * groups them, so a UI can put each beside the input it is about.
	 */
	#[Test]
	public function messages_about_a_part_are_written_under_that_part(): void
	{
		$schema = new Definition('UTC', 'signup');
		$schema->add($schema->createAddressField('billing', ['AU']));

		$result = $schema->validate(
			(object) ['billing' => (object) [
				'street' => ['12 Denham Street'],
				'locality' => 'Rockhampton',
				'postal_code' => '99',
				'country' => 'AU',
			]],
			locale: 'en-AU',
			messages: Mf2Provider::fromDirectory(self::PACK),
		);
		$written = self::written($result);

		$this->assertSame('en-AU', $written['locale']);
		$this->assertSame(
			['whole' => [], 'parts' => ['postal_code' => ['That is not a valid postcode for the country you chose.']]],
			$written['fields'][0]['messages'],
		);
		$this->assertContains(
			['name' => 'postalCodeFormat', 'status' => 'failed', 'part' => 'postal_code', 'bound' => '\d{4}'],
			$written['fields'][0]['constraints'],
		);
	}

	/**
	 * With nothing to say, a part-grouped field still writes the grouped shape — the field decides
	 * the shape, never what happened to fail — and `parts` is still an object, so a reader never
	 * meets a list where it expected a map.
	 */
	#[Test]
	public function a_field_with_parts_keeps_its_message_shape_when_nothing_failed(): void
	{
		$schema = new Definition('UTC', 'signup');
		$schema->add($schema->createAddressField('billing', ['AU']));

		$this->assertStringContainsString(
			'"messages":{"whole":[],"parts":{}}',
			(string) json_encode($schema->resolve()),
		);
	}

	/**
	 * A language the provider does not have leaves every message out, and the document says so
	 * rather than naming a language nothing was written in.
	 */
	#[Test]
	public function the_locale_is_the_language_the_messages_are_in(): void
	{
		$schema = self::booking();
		$data = (object) ['username' => 'jo'];

		$this->assertNull(self::written($schema->validate($data))['locale']);
		$this->assertNull(
			self::written($schema->validate($data, locale: 'fr', messages: Mf2Provider::fromDirectory(self::PACK)))['locale'],
		);
	}

	/**
	 * Where the value came from is part of what a form shows: a prefilled field is marked, and one
	 * standing on the author's default shows that default from the field it is handed.
	 */
	#[Test]
	public function the_source_of_each_value_is_written(): void
	{
		$schema = new Definition('UTC', 'profile');
		$schema->add(
			$schema->createTextField('nickname')->defaultsTo('friend'),
			$schema->createTextField('email'),
			$schema->createTextField('city')->makeOptional(),
		);

		$fields = self::written($schema->resolve(
			(object) ['email' => 'ann@example.test'],
			prefilledWith: (object) ['email' => 'old@example.test', 'city' => 'Rockhampton'],
		))['fields'];

		$this->assertSame(['default', 'submitted', 'prefilled'], array_column($fields, 'source'));
		$this->assertSame([null, 'ann@example.test', 'Rockhampton'], array_column($fields, 'given'));
		$this->assertSame('friend', $fields[0]['field']['defaultValue']);
	}

	/**
	 * The document names the definition it came from by fingerprint, so a UI that stored the
	 * definition can tell whether this answer was given against the one it holds.
	 */
	#[Test]
	public function the_definition_is_named_by_its_fingerprint(): void
	{
		$schema = self::booking();

		$written = self::written($schema->resolve());

		$this->assertSame($schema->fingerprint(), $written['definition']['fingerprint']);
		$this->assertMatchesRegularExpression('/^sha256:[0-9a-f]{64}$/', $written['definition']['fingerprint']);
	}

	/**
	 * A result records what it was judged against. A field added to the schema afterwards is a
	 * different definition, and an answer given before it must not start claiming otherwise.
	 */
	#[Test]
	public function a_result_keeps_the_fingerprint_of_the_definition_it_was_judged_against(): void
	{
		$schema = self::booking();
		$before = $schema->fingerprint();
		$result = $schema->resolve();

		$schema->add($schema->createTextField('notes'));

		$this->assertNotSame($before, $schema->fingerprint());
		$this->assertSame($before, self::written($result)['definition']['fingerprint']);
	}

	/**
	 * RFC 3339, always with seconds and always in UTC. ISO 8601 lets the seconds go when they are
	 * zero, and some languages' parsers then refuse the string; the schema's own zone is in
	 * `definition`, for a UI that wants to show the instant locally.
	 */
	#[Test]
	public function the_instant_is_written_with_seconds_and_in_utc(): void
	{
		$schema = new Definition('Australia/Sydney', 'clocked', clock: new FixedClock(Instant::of(self::NOW, 250_000_000)));
		$schema->add($schema->createTextField('a'));

		$this->assertSame('2026-12-06T01:00:00.25Z', self::written($schema->resolve())['evaluatedAt']);
	}
}
