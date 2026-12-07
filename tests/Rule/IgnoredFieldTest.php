<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule;

use Meraki\Schema\Definition;
use Meraki\Schema\Field\Collection;
use Meraki\Schema\ResolvedField;
use Meraki\Schema\Rule\Outcome\Ignore;
use Meraki\Schema\SchemaValidationResult;
use Meraki\Schema\ValidationStatus;
use Meraki\Schema\ValueSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rule that ignores a field takes it out of this request: whatever was sent never reaches it,
 * and it is judged on nothing.
 *
 * It used to be judged as empty, so an ignored field that was still required failed as missing —
 * a failure the user could not fix, because anything typed into the field was thrown away. The
 * way round it was to make the field optional in the same rule; that still works, and is no
 * longer needed.
 *
 * The document says so on every entry, so a form can leave out what the rules ignored without
 * re-running them.
 */
#[Group('rule')]
#[CoversClass(Definition::class)]
#[CoversClass(ResolvedField::class)]
#[CoversClass(Collection::class)]
#[CoversClass(Ignore::class)]
final class IgnoredFieldTest extends TestCase
{
	private static function contact(): Definition
	{
		$schema = new Definition('UTC', 'contact');
		$schema->add(
			$method = $schema->createEnumField('method', ['email', 'phone']),
			$email = $schema->createEmailAddressField('email'),
			$phone = $schema->createTextField('phone')->minLengthOf(8),
		);
		$schema->addRules(
			$method->when()->equals('email')->thenIgnore($phone),
			$method->when()->equals('phone')->thenIgnore($email),
		);

		return $schema;
	}

	private static function field(SchemaValidationResult $result, string $name): ResolvedField
	{
		$field = $result->forField($name);

		self::assertInstanceOf(ResolvedField::class, $field);

		return $field;
	}

	/**
	 * @return array<string, array<string, mixed>> each entry of the document, by field name
	 */
	private static function entries(SchemaValidationResult $result): array
	{
		$entries = [];

		foreach (json_decode((string) json_encode($result), true)['fields'] as $entry) {
			$entries[$entry['field']['name']] = $entry;
		}

		return $entries;
	}

	#[Test]
	public function a_required_field_a_rule_ignored_does_not_hold_the_form_up(): void
	{
		$result = self::contact()->validate((object) ['method' => 'email', 'email' => 'ada@example.com']);

		$this->assertFalse($result->anyFailed());
		$this->assertSame(ValidationStatus::Skipped, self::field($result, 'phone')->status);
	}

	#[Test]
	public function its_shape_and_every_constraint_are_skipped(): void
	{
		$phone = self::field(self::contact()->validate((object) ['method' => 'email', 'phone' => '12']), 'phone');

		$this->assertSame(ValidationStatus::Skipped, $phone->shape->status);
		$this->assertSame(ValidationStatus::Skipped, $phone->forConstraint('minLength')?->status);
	}

	#[Test]
	public function whatever_was_sent_is_discarded(): void
	{
		$phone = self::field(self::contact()->validate((object) ['method' => 'email', 'phone' => '0412 345 678']), 'phone');

		$this->assertNull($phone->value);
		$this->assertSame(ValueSource::None, $phone->source);
		$this->assertTrue($phone->wasIgnored());
	}

	#[Test]
	public function a_field_no_rule_ignored_is_judged_as_ever(): void
	{
		$result = self::contact()->validate((object) ['method' => 'email']);

		$this->assertFalse(self::field($result, 'email')->wasIgnored());
		$this->assertTrue(self::field($result, 'email')->wasMissing());
	}

	#[Test]
	public function a_field_a_rule_only_made_optional_is_not_ignored(): void
	{
		$schema = new Definition('UTC', 'booking');
		$schema->add(
			$who = $schema->createEnumField('who', ['me', 'someone_else']),
			$guardian = $schema->createNameField('guardian'),
		);
		$schema->addRule($who->when()->equals('me')->then($guardian->makeOptional()));

		$guardian = self::field($schema->validate((object) ['who' => 'me']), 'guardian');

		$this->assertTrue($guardian->wasAlteredByRule());
		$this->assertFalse($guardian->wasIgnored());
	}

	#[Test]
	public function every_entry_in_the_document_says_whether_it_was_ignored(): void
	{
		$entries = self::entries(self::contact()->validate((object) ['method' => 'email', 'email' => 'ada@example.com']));

		$this->assertSame(['method' => false, 'email' => false, 'phone' => true], array_map(
			static fn(array $entry): mixed => $entry['ignored'] ?? 'absent',
			$entries,
		));
		$this->assertSame('skipped', $entries['phone']['status']);
	}

	#[Test]
	public function a_form_resolved_to_be_drawn_says_so_too(): void
	{
		$entries = self::entries(self::contact()->resolve((object) ['method' => 'phone']));

		$this->assertTrue($entries['email']['ignored']);
		$this->assertFalse($entries['phone']['ignored']);
		$this->assertSame('pending', $entries['phone']['status']);
	}

	#[Test]
	public function a_field_ignored_in_one_row_is_judged_in_the_next(): void
	{
		$schema = new Definition('UTC', 'order');
		$kind = $schema->createEnumField('kind', ['digital', 'physical']);
		$address = $schema->createTextField('address');
		$schema->add(
			$schema->createCollectionField('lines', $kind, $address)
				->forEachRow($kind->when()->equals('digital')->thenIgnore($address)),
		);

		$result = $schema->validate((object) ['lines' => [
			'download' => (object) ['kind' => 'digital'],
			'parcel' => (object) ['kind' => 'physical'],
		]]);
		$lines = $result->forField('lines');

		$this->assertInstanceOf(Collection\Result::class, $lines);
		$this->assertSame(ValidationStatus::Skipped, $lines->itemAt('download')?->forField('address')?->status);
		$this->assertTrue($lines->itemAt('parcel')?->forField('address')?->wasMissing());

		$rows = self::entries($result)['lines']['items'];
		$this->assertTrue($rows[0]['fields'][1]['ignored']);
		$this->assertFalse($rows[1]['fields'][1]['ignored']);
	}

	#[Test]
	public function an_ignored_list_is_not_counted(): void
	{
		$schema = new Definition('UTC', 'household');
		$schema->add(
			$alone = $schema->createBooleanField('alone'),
			$schema->createCollectionField('members', $schema->createNameField('member'))->minCountOf(1),
		);
		$schema->addRule($alone->when()->equals(true)->thenIgnore('members'));

		$members = $schema->validate((object) ['alone' => true])->forField('members');

		$this->assertSame(ValidationStatus::Skipped, $members?->status);
	}
}
