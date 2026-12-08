<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Exception\InvalidConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What an author, and any rule, said about how present each part of a value is.
 *
 * PHP cannot key an array by an enum case, so a plain array would have keyed this by the part's
 * name, and the one thing a reader of it is sure to want — which part — would have come back as a
 * string. This holds the same entries and hands every one back as a case.
 */
#[Group('field')]
#[CoversClass(PartPresence::class)]
#[CoversClass(Presence::class)]
final class PartPresenceTest extends TestCase
{
	#[Test]
	public function nothing_is_said_about_any_part_to_begin_with(): void
	{
		$presence = PartPresence::none(Address\Part::class);

		$this->assertCount(0, $presence);
		$this->assertNull($presence->of(Address\Part::DependentLocality));
		$this->assertSame(Address\Part::class, $presence->partType);
	}

	#[Test]
	public function saying_how_present_a_part_is_hands_back_a_copy(): void
	{
		$none = PartPresence::none(Address\Part::class);
		$some = $none->with(Address\Part::DependentLocality, Presence::Optional);

		$this->assertNull($none->of(Address\Part::DependentLocality));
		$this->assertSame(Presence::Optional, $some->of(Address\Part::DependentLocality));
	}

	#[Test]
	public function a_part_said_twice_keeps_the_later(): void
	{
		$presence = PartPresence::none(Address\Part::class)
			->with(Address\Part::PostalCode, Presence::Required)
			->with(Address\Part::PostalCode, Presence::Ignored);

		$this->assertSame(Presence::Ignored, $presence->of(Address\Part::PostalCode));
		$this->assertCount(1, $presence);
	}

	#[Test]
	public function every_entry_is_handed_back_as_a_case(): void
	{
		$presence = PartPresence::none(Address\Part::class)
			->with(Address\Part::PostalCode, Presence::Ignored)
			->with(Address\Part::DependentLocality, Presence::Optional);

		$seen = [];

		foreach ($presence as $part => $value) {
			$seen[] = [$part, $value];
		}

		// In the order the enum declares its parts, whatever order they were said in, so two
		// that say the same thing write the same document.
		$this->assertSame(
			[[Address\Part::DependentLocality, Presence::Optional], [Address\Part::PostalCode, Presence::Ignored]],
			$seen,
		);
	}

	#[Test]
	public function the_parts_given_each_presence_are_listed_as_cases(): void
	{
		$presence = PartPresence::none(Address\Part::class)
			->with(Address\Part::PostalCode, Presence::Ignored)
			->with(Address\Part::Locality, Presence::Required)
			->with(Address\Part::DependentLocality, Presence::Optional)
			->with(Address\Part::Subdivision, Presence::Ignored);

		$this->assertSame([Address\Part::Locality], $presence->required());
		$this->assertSame([Address\Part::DependentLocality], $presence->optional());
		$this->assertSame([Address\Part::Subdivision, Address\Part::PostalCode], $presence->ignored());
	}

	#[Test]
	public function a_part_of_another_kind_of_value_is_refused(): void
	{
		$this->expectException(InvalidConfiguration::class);

		PartPresence::none(Address\Part::class)->with(CreditCard\Part::Name, Presence::Optional);
	}

	#[Test]
	public function a_part_type_that_is_not_a_part_enum_is_refused(): void
	{
		$this->expectException(InvalidConfiguration::class);

		PartPresence::none(Presence::class);
	}

	#[Test]
	public function it_is_written_keyed_by_each_parts_name(): void
	{
		$presence = PartPresence::none(Address\Part::class)
			->with(Address\Part::PostalCode, Presence::Ignored)
			->with(Address\Part::DependentLocality, Presence::Optional);

		$this->assertSame('{"dependent_locality":"optional","postal_code":"ignored"}', json_encode($presence));
		$this->assertSame('{}', json_encode(PartPresence::none(Address\Part::class)));
	}

	#[Test]
	public function its_entries_are_keyed_by_name_for_code_that_has_to_speak_text(): void
	{
		$presence = PartPresence::none(Address\Part::class)->with(Address\Part::PostalCode, Presence::Ignored);

		$this->assertSame(['postal_code' => Presence::Ignored], $presence->entries());
	}

	#[Test]
	public function it_is_rebuilt_from_entries_keyed_by_name(): void
	{
		$presence = PartPresence::none(Address\Part::class)->withEntries([
			'postal_code' => Presence::Ignored,
			'dependent_locality' => Presence::Optional,
		]);

		$this->assertSame(Presence::Ignored, $presence->of(Address\Part::PostalCode));
		$this->assertSame(['dependent_locality', 'postal_code'], array_keys($presence->entries()));
	}

	#[Test]
	public function an_entry_naming_no_part_is_refused(): void
	{
		$this->expectException(InvalidConfiguration::class);

		PartPresence::none(Address\Part::class)->withEntries(['postcode' => Presence::Ignored]);
	}

	#[Test]
	public function an_entry_that_is_not_a_presence_is_refused(): void
	{
		$this->expectException(InvalidConfiguration::class);

		PartPresence::none(Address\Part::class)->withEntries(['postal_code' => 'ignored']);
	}
}
