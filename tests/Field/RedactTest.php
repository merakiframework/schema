<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\FieldName;
use Brick\DateTime\TimeZoneRegion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What of a submission may be repeated anywhere outside the request that carried it.
 *
 * A field decides, because only the field knows which of its inputs is a secret. Everything is
 * repeatable by default. A password is not, at all; a card's number and security code are not,
 * though its expiry and name are. A collection asks each of its template's fields about its own
 * cell.
 *
 * Whatever cannot be told apart is withheld whole. A card submitted as a bare string is unreadable
 * — and may well be the number — so "when in doubt" means nothing comes back.
 */
#[Group('field')]
#[CoversClass(Password::class)]
#[CoversClass(CreditCard::class)]
#[CoversClass(Collection::class)]
#[CoversClass(Text::class)]
final class RedactTest extends TestCase
{
	private static function card(): CreditCard
	{
		return new CreditCard(new FieldName('card'), TimeZoneRegion::of('UTC'));
	}

	#[Test]
	public function a_field_holding_no_secret_repeats_what_it_was_given(): void
	{
		$given = (object) ['anything' => ['at' => 'all']];

		$this->assertSame($given, (new Text(new FieldName('notes')))->redact($given));
	}

	#[Test]
	public function a_password_repeats_nothing(): void
	{
		$password = new Password(new FieldName('secret'));

		$this->assertNull($password->redact('correct horse battery staple'));
		$this->assertNull($password->redact(['not', 'even', 'a', 'string']));
	}

	#[Test]
	public function a_card_keeps_its_expiry_and_name_and_drops_the_rest(): void
	{
		$given = (object) ['number' => '4111111111111111', 'expiry' => '2030-12', 'name' => 'J Citizen', 'security_code' => '737'];

		$this->assertEquals((object) ['expiry' => '2030-12', 'name' => 'J Citizen'], self::card()->redact($given));
		$this->assertSame('4111111111111111', $given->number, 'the submission itself is left alone');
	}

	#[Test]
	public function a_card_built_in_code_is_repeated_as_its_safe_parts(): void
	{
		$this->assertEquals(
			(object) ['expiry' => '2030-12-31', 'name' => 'J Citizen'],
			self::card()->redact(CreditCard\Value::of('4111111111111111', '2030-12', 'J Citizen', '737')),
		);
	}

	#[Test]
	public function a_card_that_is_not_a_record_is_withheld_whole(): void
	{
		$this->assertNull(self::card()->redact('4111111111111111'));
		$this->assertNull(self::card()->redact(['4111111111111111', '2030-12']));
	}

	#[Test]
	public function a_collection_asks_each_template_field_about_its_own_cell(): void
	{
		$members = new Collection(
			new FieldName('members'),
			new Text(new FieldName('name')),
			new Password(new FieldName('pin')),
		);

		$this->assertEquals(
			[
				'first' => (object) ['name' => 'Ann', 'pin' => null],
				'second' => (object) ['name' => 'Bo', 'nickname' => 'b'],
			],
			$members->redact([
				'first' => (object) ['name' => 'Ann', 'pin' => '1234'],
				'second' => (object) ['name' => 'Bo', 'nickname' => 'b'],
			]),
		);
	}

	/**
	 * A row that is not a record names no field, so nothing in it can be told apart as a secret —
	 * and neither can anything in a collection that is not a list of rows.
	 */
	#[Test]
	public function a_collection_withholds_what_it_cannot_match_to_a_field(): void
	{
		$members = new Collection(new FieldName('members'), new Password(new FieldName('pin')));

		$this->assertSame(['first' => null], $members->redact(['first' => '1234']));
		$this->assertNull($members->redact('1234'));
	}
}
