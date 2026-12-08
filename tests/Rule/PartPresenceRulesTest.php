<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule;

use Meraki\Schema\Definition;
use Meraki\Schema\Field\Address;
use Meraki\Schema\Field\Presence;
use Meraki\Schema\FieldName;
use Meraki\Schema\Rule\Outcome\MergePatch;
use Meraki\Schema\Rule\Outcome\Reconfigure;
use Meraki\Schema\ValueScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How present a part is, said for one request by a rule.
 *
 * What the author says of a part holds for every country. What one country needs is a rule on the
 * address's own country, which is how a form asks Australians for a local government area that
 * Australia's postal format has no place for, without asking anybody else.
 */
#[Group('rule')]
#[CoversClass(Reconfigure::class)]
#[CoversClass(MergePatch::class)]
final class PartPresenceRulesTest extends TestCase
{
	private static function schema(): Definition
	{
		$schema = new Definition('UTC', 'enrolment');
		$remote = $schema->createBooleanField('remote');
		$address = $schema->createAddressField('home');

		$schema->add($remote, $address);
		$schema->addRules(
			// Lake Macquarie: the council area, which an Australian address has nowhere to put.
			$schema->when(ValueScope::of('home', Address\Part::Country))->equals('AU')
				->then($address->makePartOptional(Address\Part::DependentLocality)),
			$schema->when($remote)->equals(true)->then($address->ignorePart(Address\Part::PostalCode)),
		);

		return $schema;
	}

	/** @param array<string, mixed> $home */
	private static function enrolment(array $home, bool $remote = false): object
	{
		return (object) ['remote' => $remote, 'home' => (object) $home];
	}

	/** @return array<string, mixed> */
	private static function cardiff(): array
	{
		return [
			'street' => ['12 Macquarie Rd'],
			'dependent_locality' => 'Lake Macquarie',
			'locality' => 'Cardiff',
			'subdivision' => 'NSW',
			'postal_code' => '2285',
			'country' => 'AU',
		];
	}

	#[Test]
	public function a_rule_on_the_country_says_how_present_a_part_is_there(): void
	{
		$result = self::schema()->validate(self::enrolment(self::cardiff()))->forField('home');

		$this->assertFalse($result->anyFailed());
		$this->assertSame('Lake Macquarie', $result->value->dependentLocality);
		$this->assertSame(Presence::Optional, $result->field->partPresence->of(Address\Part::DependentLocality));
	}

	#[Test]
	public function every_other_country_keeps_its_own_format(): void
	{
		$result = self::schema()->validate(self::enrolment([
			'street' => ['10 Downing St'],
			'dependent_locality' => 'Whitehall',
			'locality' => 'London',
			'postal_code' => 'SW1A 2AA',
			'country' => 'GB',
		]))->forField('home');

		$this->assertFalse($result->anyFailed());
		$this->assertNull($result->value->dependentLocality);
		$this->assertCount(0, $result->field->partPresence);
	}

	#[Test]
	public function two_rules_saying_how_present_different_parts_are_both_take_effect(): void
	{
		$result = self::schema()->validate(self::enrolment(['postal_code' => 'not one'] + self::cardiff(), remote: true))->forField('home');

		$this->assertFalse($result->anyFailed());
		$this->assertSame('Lake Macquarie', $result->value->dependentLocality);
		$this->assertNull($result->value->postalCode);
		$this->assertSame(Presence::Optional, $result->field->partPresence->of(Address\Part::DependentLocality));
		$this->assertSame(Presence::Ignored, $result->field->partPresence->of(Address\Part::PostalCode));
	}

	#[Test]
	public function a_rule_keeps_only_the_parts_it_said_something_about(): void
	{
		$address = new Address(new FieldName('home'));
		$authored = $address->ignorePart(Address\Part::Street);

		$changes = Reconfigure::from($authored, $authored->makePartOptional(Address\Part::DependentLocality))->changes;

		$this->assertInstanceOf(MergePatch::class, $changes['partPresence']);
		$this->assertSame(['dependent_locality' => Presence::Optional], $changes['partPresence']->set);
		$this->assertSame([], $changes['partPresence']->removed);
	}

	#[Test]
	public function a_rule_is_written_as_the_parts_it_changed(): void
	{
		$address = new Address(new FieldName('home'));

		$this->assertJsonStringEqualsJsonString(
			'{"action": "reconfigure", "field": "#/fields/home", "changes": {"partPresence": {"dependent_locality": "optional"}}}',
			(string) json_encode(Reconfigure::from($address, $address->makePartOptional(Address\Part::DependentLocality))),
		);
	}
}
