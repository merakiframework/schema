<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Address;

use Meraki\Schema\Exception\InvalidConfiguration;
use Meraki\Schema\Field\Address;
use Meraki\Schema\Field\PartPresence;
use Meraki\Schema\Field\Presence;
use Meraki\Schema\FieldName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Required, optional or ignored, said of each part of an address rather than of the whole of it.
 *
 * The country's own format is the default: a part it requires is required, a part it has a place
 * for is optional, and a part it has no place for is ignored. The author may say otherwise for any
 * part but the country, and a rule may say otherwise for one request. The country is never
 * anything but required, because without one nothing else about an address can be judged.
 *
 * An ignored part is thrown away before the address is read, so it is judged on nothing, even when
 * what was sent in it could not have been read. That is what took the place of `dependentLocalityUsed`
 * and its three siblings, which failed an address for carrying a part its country has no place for:
 * a form hiding a box when the country changes still posts whatever was left in it.
 */
#[Group('field')]
#[CoversClass(Address::class)]
#[CoversClass(PartPresence::class)]
final class PresenceTest extends TestCase
{
	private static function field(string ...$countries): Address
	{
		return new Address(new FieldName('billing'), $countries);
	}

	/**
	 * Rockhampton, plus whatever the case needs.
	 *
	 * @param array<string, mixed> $overrides
	 */
	private static function au(array $overrides = []): object
	{
		return (object) array_merge([
			'street' => ['1 Denham St'],
			'locality' => 'Rockhampton',
			'subdivision' => 'QLD',
			'postal_code' => '4700',
			'country' => 'AU',
		], $overrides);
	}

	// ── what the country says ─────────────────────────────────────────────────────────────

	/** @return array<string, array{string, Part, Presence}> */
	public static function defaults(): array
	{
		return [
			'Australia requires a postcode' => ['AU', Part::PostalCode, Presence::Required],
			'Australia requires a state' => ['AU', Part::Subdivision, Presence::Required],
			// The Australian trap: a "suburb" is the locality, and there is no place for a
			// dependent locality at all.
			'Australia has no dependent locality' => ['AU', Part::DependentLocality, Presence::Ignored],
			'New Zealand may have a suburb' => ['NZ', Part::DependentLocality, Presence::Optional],
			'New Zealand has no region in an address' => ['NZ', Part::Subdivision, Presence::Ignored],
			'Ireland may have a county' => ['IE', Part::Subdivision, Presence::Optional],
			'Ireland may have an Eircode' => ['IE', Part::PostalCode, Presence::Optional],
			'Great Britain has no subdivision' => ['GB', Part::Subdivision, Presence::Ignored],
			'Hong Kong has no postcode' => ['HK', Part::PostalCode, Presence::Ignored],
			'Hong Kong may have a district' => ['HK', Part::Locality, Presence::Optional],
			'every country requires a street' => ['US', Part::Street, Presence::Required],
		];
	}

	#[Test]
	#[DataProvider('defaults')]
	public function each_country_decides_how_present_each_part_is(string $country, Part $part, Presence $expected): void
	{
		$this->assertSame($expected, self::field()->presenceOf($part, $country));
	}

	#[Test]
	public function the_country_is_asked_about_in_any_spelling_the_field_accepts(): void
	{
		$this->assertSame(Presence::Ignored, self::field()->presenceOf(Part::DependentLocality, 'Australia'));
		$this->assertSame(Presence::Ignored, self::field()->presenceOf(Part::DependentLocality, 'aus'));
	}

	#[Test]
	public function a_country_the_field_would_not_accept_is_refused(): void
	{
		$this->expectException(InvalidConfiguration::class);

		self::field('AU')->presenceOf(Part::PostalCode, 'NZ');
	}

	#[Test]
	public function a_country_nobody_has_heard_of_is_refused(): void
	{
		$this->expectException(InvalidConfiguration::class);

		self::field()->presenceOf(Part::PostalCode, 'Zorbia');
	}

	#[Test]
	public function the_country_is_always_required(): void
	{
		$this->assertSame(Presence::Required, self::field()->presenceOf(Part::Country));
		$this->assertSame(Presence::Required, self::field()->presenceOf(Part::Country, 'AU'));
	}

	#[Test]
	public function a_part_the_country_decides_is_unknown_until_there_is_one(): void
	{
		// Null rather than a guess: a form offering more than one country cannot know whether to
		// draw a postcode box until somebody picks one.
		$this->assertNull(self::field()->presenceOf(Part::PostalCode));
		$this->assertNull(self::field('AU', 'NZ')->presenceOf(Part::DependentLocality));
	}

	#[Test]
	public function one_allowed_country_settles_every_part_before_a_request(): void
	{
		$this->assertSame(Presence::Required, self::field('AU')->presenceOf(Part::PostalCode));
		$this->assertSame(Presence::Ignored, self::field('AU')->presenceOf(Part::DependentLocality));
	}

	#[Test]
	public function a_submitted_address_is_asked_about_with_its_own_country(): void
	{
		$address = Value::of(street: ['1 Queen St'], locality: 'Auckland', postalCode: '1010', country: 'NZ');

		$this->assertSame(Presence::Ignored, self::field()->presenceOf(Part::Subdivision, $address));
		$this->assertSame(Presence::Optional, self::field()->presenceOf(Part::DependentLocality, $address));
	}

	#[Test]
	public function a_submitted_address_with_no_usable_country_settles_nothing_the_country_decides(): void
	{
		// `allowedCountries` reports this one. Every part the country would have decided waits
		// for one this field takes rather than borrowing the field's. An address with no country
		// at all is not one of these: it is half an address, and there is no value to ask about.
		$this->assertNull(self::field('AU')->presenceOf(Part::PostalCode, Value::of('NZ', locality: 'Auckland')));
		$this->assertNull(self::field('AU', 'NZ')->presenceOf(Part::PostalCode));
	}

	#[Test]
	public function a_part_above_the_floor_is_optional_where_the_country_has_one(): void
	{
		// The floor declines to inherit a requirement. It does not say the part is unwanted, so
		// a street given to a locality-deep field is kept and judged.
		$field = self::field()->minPrecisionOf(Precision::Locality);

		$this->assertSame(Presence::Optional, $field->presenceOf(Part::Street, 'AU'));
		$this->assertSame(Presence::Required, $field->presenceOf(Part::Locality, 'AU'));
		$this->assertSame(Presence::Ignored, $field->presenceOf(Part::DependentLocality, 'AU'));
	}

	// ── what the author says ──────────────────────────────────────────────────────────────

	#[Test]
	public function nothing_is_said_about_any_part_to_begin_with(): void
	{
		$this->assertCount(0, self::field('AU')->partPresence);
	}

	#[Test]
	public function the_author_may_ask_for_a_part_the_country_has_no_place_for(): void
	{
		// Lake Macquarie: a local government area an Australian form may want to record, which
		// Australia's postal format has nowhere to put.
		$field = self::field('AU')->makePartOptional(Part::DependentLocality);

		$this->assertSame(Presence::Optional, $field->partPresence->of(Part::DependentLocality));
		$this->assertSame(Presence::Optional, $field->presenceOf(Part::DependentLocality));

		$kept = $field->validate(self::au(['dependent_locality' => 'Lake Macquarie']));

		$this->assertFalse($kept->anyFailed());
		$this->assertSame('Lake Macquarie', $kept->value->dependentLocality);
		$this->assertFalse($field->validate(self::au())->anyFailed());
	}

	#[Test]
	public function what_the_author_says_holds_whatever_the_country(): void
	{
		$field = self::field()->makePartOptional(Part::DependentLocality);

		$this->assertSame(Presence::Optional, $field->presenceOf(Part::DependentLocality, 'AU'));
		$this->assertSame(Presence::Optional, $field->presenceOf(Part::DependentLocality, 'GB'));
		$this->assertSame(Presence::Optional, $field->presenceOf(Part::DependentLocality));
	}

	#[Test]
	public function a_part_made_required_fails_where_it_is_missing(): void
	{
		$field = self::field('AU')->makePartRequired(Part::DependentLocality);

		$failed = $field->validate(self::au())->forConstraint('dependentLocalityRequired');

		$this->assertTrue($failed->failed());
		$this->assertSame(Part::DependentLocality, $failed->part);
		$this->assertTrue($field->validate(self::au(['dependent_locality' => 'Lake Macquarie']))->forConstraint('dependentLocalityRequired')->passed());
	}

	#[Test]
	public function a_part_made_optional_may_be_left_out_and_is_still_judged_when_given(): void
	{
		$field = self::field('AU')->makePartOptional(Part::PostalCode);
		$without = (array) self::au();
		unset($without['postal_code']);

		$left = $field->validate((object) $without);

		$this->assertFalse($left->anyFailed());
		$this->assertTrue($left->forConstraint('postalCodeRequired')->skipped());
		$this->assertTrue($field->validate(self::au(['postal_code' => 'ABCD']))->forConstraint('postalCodeFormat')->failed());
	}

	#[Test]
	public function an_ignored_part_is_discarded_and_judged_on_nothing(): void
	{
		$field = self::field('AU')->ignorePart(Part::PostalCode);

		$result = $field->validate(self::au(['postal_code' => 'ABCD']));

		$this->assertFalse($result->anyFailed());
		$this->assertNull($result->value->postalCode);
		$this->assertTrue($result->forConstraint('postalCodeRequired')->skipped());
		$this->assertTrue($result->forConstraint('postalCodeFormat')->skipped());
	}

	#[Test]
	public function a_part_the_country_has_no_place_for_is_discarded_and_judged_on_nothing(): void
	{
		$result = self::field('AU')->validate(self::au(['dependent_locality' => 'Newcastle']));

		$this->assertFalse($result->anyFailed());
		$this->assertNull($result->value->dependentLocality);
	}

	#[Test]
	public function an_ignored_part_is_discarded_even_when_it_could_not_have_been_read(): void
	{
		// Read, it would make the whole address unreadable. Nobody asked for it, so it is not
		// read.
		$this->assertFalse(self::field('AU')->validate(self::au(['dependent_locality' => '   ']))->anyFailed());
		$this->assertFalse(self::field()->ignorePart(Part::Street)->validate(self::au(['street' => 'one line']))->anyFailed());
	}

	#[Test]
	public function an_ignored_part_is_discarded_from_an_address_built_in_code_too(): void
	{
		$value = Value::of(street: ['1 Denham St'], locality: 'Rockhampton', subdivision: 'QLD', postalCode: '4700', country: 'AU', dependentLocality: 'Newcastle');

		$this->assertNull(self::field('AU')->resolve($value)->value->dependentLocality);
	}

	#[Test]
	public function a_part_is_discarded_only_once_the_country_says_so(): void
	{
		// Nothing is thrown away on a guess. With no country, the parts wait for one, kept as
		// they were submitted, and the shape says what is missing.
		$field = self::field();
		$given = (object) ['locality' => 'Cardiff', 'dependent_locality' => 'Newcastle'];
		$result = $field->validate($given);

		$this->assertTrue($result->shape->wasIncomplete());
		$this->assertSame([Part::Country], $result->shape->missingParts);
		$this->assertNull($result->value);
		$input = $field->resolvedInputFor($given);

		$this->assertInstanceOf(Input::class, $input);
		$this->assertSame('Newcastle', $input->dependentLocality);
	}

	/** @return array<string, array{string}> */
	public static function withers(): array
	{
		return [
			'required' => ['makePartRequired'],
			'optional' => ['makePartOptional'],
			'ignored' => ['ignorePart'],
		];
	}

	#[Test]
	#[DataProvider('withers')]
	public function the_country_is_not_the_authors_to_change(string $wither): void
	{
		$this->expectException(InvalidConfiguration::class);

		self::field()->{$wither}(Part::Country);
	}

	#[Test]
	public function saying_how_present_a_part_is_leaves_the_field_it_was_said_of_alone(): void
	{
		$field = self::field('AU');
		$field->ignorePart(Part::PostalCode);

		$this->assertCount(0, $field->partPresence);
		$this->assertSame(Presence::Required, $field->presenceOf(Part::PostalCode));
	}

	// ── what a port reads before a request ───────────────────────────────────────────────

	#[Test]
	public function the_declared_bound_says_whether_the_part_is_required(): void
	{
		$au = self::field('AU');

		$this->assertTrue($au->constraints->named('postalCodeRequired')->bound);
		$this->assertFalse($au->constraints->named('dependentLocalityRequired')->bound);
		$this->assertNull(self::field()->constraints->named('postalCodeRequired')->bound);
		$this->assertTrue(self::field()->makePartRequired(Part::DependentLocality)->constraints->named('dependentLocalityRequired')->bound);
		$this->assertFalse(self::field()->ignorePart(Part::PostalCode)->constraints->named('postalCodeRequired')->bound);
	}

	#[Test]
	public function the_bound_that_applied_is_the_submitted_countrys(): void
	{
		$result = self::field()->validate((object) ['street' => ['1 Queen St'], 'locality' => 'Auckland', 'postal_code' => '1010', 'country' => 'NZ']);

		$this->assertFalse($result->forConstraint('subdivisionRequired')->bound);
		$this->assertTrue($result->forConstraint('postalCodeRequired')->bound);
	}
}
