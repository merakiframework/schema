<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule;

use Meraki\Schema\Definition;
use Meraki\Schema\Field;
use Meraki\Schema\Rule\Outcome\MergePatch;
use Meraki\Schema\Rule\Outcome\Reconfigure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two rules that change different entries of one map both take effect.
 *
 * An outcome stores what a rule changed rather than the field it was handed, so that two rules
 * touching one field compose. That held for a property holding one value and failed for a map:
 * the whole map was stored, so a rule raising the AUD minimum also carried the USD minimum as it
 * was authored, and put it back over whatever another rule had raised it to. Whichever rule ran
 * last won the entire map.
 *
 * A map keyed by name is now stored as the entries a rule changed — a JSON Merge Patch, with a
 * removed entry as null — and laid over the field as it stands. A list still replaces whole: its
 * entries have no names to merge by.
 */
#[Group('rule')]
#[CoversClass(Reconfigure::class)]
#[CoversClass(MergePatch::class)]
final class MapChangesTest extends TestCase
{
	/**
	 * Gold members owe at least 20 AUD, VIPs at least 30 USD, and the author's floor is 10 AUD.
	 */
	private static function depositSchema(): Definition
	{
		$schema = new Definition('UTC', 'booking');
		$tier = $schema->createEnumField('tier', ['gold', 'standard']);
		$vip = $schema->createBooleanField('vip');
		$deposit = $schema->createMoneyField('deposit', ['AUD' => 2, 'USD' => 2])->minAmountOf('AUD', '10.00');

		$schema->add($tier, $vip, $deposit);
		$schema->addRules(
			$schema->when($tier)->equals('gold')->then($deposit->minAmountOf('AUD', '20.00')),
			$schema->when($vip)->equals(true)->then($deposit->minAmountOf('USD', '30.00')),
		);

		return $schema;
	}

	private static function booking(string $tier, bool $vip, string $currency, string $amount): object
	{
		return (object) [
			'tier' => $tier,
			'vip' => $vip,
			'deposit' => (object) ['currency' => $currency, 'amount' => $amount],
		];
	}

	#[Test]
	public function two_rules_changing_different_entries_of_one_map_both_take_effect(): void
	{
		$schema = self::depositSchema();

		$this->assertTrue(
			$schema->validate(self::booking('gold', true, 'AUD', '15.00'))->anyFailed(),
			'The gold rule raised the AUD floor to 20; the VIP rule, which ran after it, must not put it back to 10.',
		);
		$this->assertTrue(
			$schema->validate(self::booking('gold', true, 'USD', '25.00'))->anyFailed(),
			'The VIP rule raised the USD floor to 30.',
		);
		$this->assertFalse($schema->validate(self::booking('gold', true, 'AUD', '20.00'))->anyFailed());
		$this->assertFalse($schema->validate(self::booking('gold', true, 'USD', '30.00'))->anyFailed());
	}

	#[Test]
	public function an_entry_no_rule_changed_keeps_its_authored_value(): void
	{
		$schema = self::depositSchema();

		$this->assertTrue($schema->validate(self::booking('standard', true, 'AUD', '5.00'))->anyFailed());
		$this->assertFalse($schema->validate(self::booking('standard', true, 'AUD', '10.00'))->anyFailed());
	}

	#[Test]
	public function two_rules_changing_the_same_entry_leave_the_later_ones_value(): void
	{
		$schema = new Definition('UTC', 'booking');
		$tier = $schema->createEnumField('tier', ['gold', 'standard']);
		$vip = $schema->createBooleanField('vip');
		$deposit = $schema->createMoneyField('deposit', ['AUD' => 2]);

		$schema->add($tier, $vip, $deposit);
		$schema->addRules(
			$schema->when($tier)->equals('gold')->then($deposit->minAmountOf('AUD', '40.00')),
			$schema->when($vip)->equals(true)->then($deposit->minAmountOf('AUD', '20.00')),
		);

		$this->assertFalse(
			$schema->validate(self::booking('gold', true, 'AUD', '25.00'))->anyFailed(),
			'An entry two rules both set is a value like any other: the later rule decides it.',
		);
	}

	#[Test]
	public function an_outcome_records_only_the_entries_it_changed(): void
	{
		$applied = self::depositSchema()
			->validate(self::booking('gold', false, 'AUD', '25.00'))
			->forField('deposit')
			->appliedOutcomes;

		$this->assertCount(1, $applied);
		$this->assertJsonStringEqualsJsonString(
			'{"minAmounts": {"AUD": "20.00"}}',
			(string) json_encode($applied[0]->outcome->changes),
		);
	}

	#[Test]
	public function a_removed_entry_is_recorded_as_null(): void
	{
		$schema = new Definition('UTC', 'booking');
		$local = $schema->createBooleanField('local');
		$deposit = $schema->createMoneyField('deposit', ['AUD' => 2, 'USD' => 2])->minAmountOf('AUD', '10.00');

		$schema->add($local, $deposit);
		$schema->addRule(
			$schema->when($local)->equals(true)->then($deposit->clearAllowedCurrencies()->allowCurrencies(['NZD'])),
		);

		$applied = $schema
			->validate((object) ['local' => true, 'deposit' => (object) ['currency' => 'NZD', 'amount' => '1.00']])
			->forField('deposit')
			->appliedOutcomes;

		$this->assertJsonStringEqualsJsonString(
			'{"allowedCurrencies": {"AUD": null, "USD": null, "NZD": 2}, "minAmounts": {"AUD": null}}',
			(string) json_encode($applied[0]->outcome->changes),
		);
	}

	#[Test]
	public function a_removed_entry_is_gone_once_the_rule_applies(): void
	{
		$schema = new Definition('UTC', 'booking');
		$local = $schema->createBooleanField('local');
		$deposit = $schema->createMoneyField('deposit', ['AUD' => 2, 'USD' => 2]);

		$schema->add($local, $deposit);
		$schema->addRule(
			$schema->when($local)->equals(true)->then($deposit->clearAllowedCurrencies()->allowCurrencies(['NZD'])),
		);

		$usd = (object) ['local' => true, 'deposit' => (object) ['currency' => 'USD', 'amount' => '1.00']];
		$nzd = (object) ['local' => true, 'deposit' => (object) ['currency' => 'NZD', 'amount' => '1.00']];

		$this->assertTrue($schema->validate($usd)->anyFailed(), 'USD was removed from the currencies allowed.');
		$this->assertFalse($schema->validate($nzd)->anyFailed());
	}

	#[Test]
	public function a_rule_adding_an_entry_leaves_the_others_in_place(): void
	{
		$schema = new Definition('UTC', 'booking');
		$overseas = $schema->createBooleanField('overseas');
		$deposit = $schema->createMoneyField('deposit', ['AUD' => 2])->minAmountOf('AUD', '10.00');

		$schema->add($overseas, $deposit);
		$schema->addRule($schema->when($overseas)->equals(true)->then($deposit->allowCurrencies(['NZD'])));

		$result = $schema->validate(
			(object) ['overseas' => true, 'deposit' => (object) ['currency' => 'AUD', 'amount' => '5.00']],
		);

		$this->assertTrue($result->anyFailed(), 'Allowing NZD does not take away the AUD floor.');
		$this->assertJsonStringEqualsJsonString(
			'{"allowedCurrencies": {"NZD": 2}}',
			(string) json_encode($result->forField('deposit')->appliedOutcomes[0]->outcome->changes),
		);
	}

	/**
	 * A list's entries have no names, so there is nothing to lay one rule's entries over another's
	 * by. The later rule's list is the list.
	 */
	#[Test]
	public function a_list_is_still_replaced_whole(): void
	{
		$schema = new Definition('UTC', 'signup');
		$staff = $schema->createBooleanField('staff');
		$partner = $schema->createBooleanField('partner');
		$email = $schema->createEmailAddressField('email')->allowDomains('example.test');

		$schema->add($staff, $partner, $email);
		$schema->addRules(
			$schema->when($staff)->equals(true)->then($email->allowDomains('staff.example.test')),
			$schema->when($partner)->equals(true)->then($email->allowDomains('partner.example.test')),
		);

		$staffAddress = (object) ['staff' => true, 'partner' => true, 'email' => 'kim@staff.example.test'];
		$partnerAddress = (object) ['staff' => true, 'partner' => true, 'email' => 'kim@partner.example.test'];

		$this->assertTrue($schema->validate($staffAddress)->anyFailed(), 'The partner rule ran last and its list replaced the staff rule\'s.');
		$this->assertFalse($schema->validate($partnerAddress)->anyFailed());
	}

	#[Test]
	public function a_value_that_is_not_an_array_is_still_stored_whole(): void
	{
		$schema = new Definition('UTC', 'lesson');
		$hasLogBook = $schema->createBooleanField('has_log_book');
		$completed = $schema->createTimeField('completed')->makeOptional();

		$schema->add($hasLogBook, $completed);
		$schema->addRule($schema->when($hasLogBook)->equals(true)->then($completed->makeRequired()));

		$applied = $schema->validate((object) ['has_log_book' => true])->forField('completed')->appliedOutcomes;

		$this->assertSame(['optional' => false], $applied[0]->outcome->changes);
	}
}
