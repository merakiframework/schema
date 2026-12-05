<?php
declare(strict_types=1);

namespace Meraki\Schema\Api;

use Meraki\Schema\Definition;
use Meraki\Schema\Exception\InvalidConfiguration;
use Meraki\Schema\Field;
use Meraki\Schema\ValidationStatus;
use Brick\DateTime\Clock\FixedClock;
use Brick\DateTime\ZonedDateTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A schema says which time zone its days are counted in, and has to.
 *
 * "Has this card expired" depends on what day it is, and at one instant it is two different days
 * depending on where you stand. Counting in UTC was a choice nobody made: it called a card expired
 * in New York on the evening of its last valid day, and valid in Sydney the morning after.
 */
#[Group('api')]
#[CoversClass(Definition::class)]
#[CoversClass(Field\CreditCard::class)]
final class TimeZoneTest extends TestCase
{
	/** 1 August, 01:00 in Sydney; still 31 July in UTC. */
	private const SYDNEY_IS_IN_AUGUST = '2026-07-31T15:00:00Z';

	/** 1 August in UTC; still 31 July, 22:00, in New York. */
	private const NEW_YORK_IS_IN_JULY = '2026-08-01T02:00:00Z';

	#[Test]
	public function a_schema_declares_the_zone_its_days_are_counted_in(): void
	{
		$this->assertSame('Australia/Sydney', (new Definition('Australia/Sydney', 'checkout'))->timeZone->getId());
	}

	#[Test]
	public function a_card_the_schema_builds_counts_days_in_the_schemas_zone(): void
	{
		$schema = new Definition('America/New_York', 'checkout');

		$this->assertSame('America/New_York', $schema->createCreditCardField('card')->timeZone->getId());
	}

	/** @return iterable<string, array{string, string, ValidationStatus}> */
	public static function lastDaysOfJuly(): iterable
	{
		yield 'August in Sydney' => ['Australia/Sydney', self::SYDNEY_IS_IN_AUGUST, ValidationStatus::Failed];
		yield 'still July in UTC' => ['UTC', self::SYDNEY_IS_IN_AUGUST, ValidationStatus::Passed];
		yield 'July in New York' => ['America/New_York', self::NEW_YORK_IS_IN_JULY, ValidationStatus::Passed];
		yield 'already August in UTC' => ['UTC', self::NEW_YORK_IS_IN_JULY, ValidationStatus::Failed];
	}

	/**
	 * A card is good through the last day of its expiry month — the last day where the schema is.
	 */
	#[Test]
	#[DataProvider('lastDaysOfJuly')]
	public function a_card_expires_at_the_end_of_its_month_where_the_schema_is(
		string $zone,
		string $now,
		ValidationStatus $expected,
	): void {
		$schema = new Definition($zone, 'checkout', clock: new FixedClock(ZonedDateTime::parse($now)->getInstant()));
		$schema->add($schema->createCreditCardField('card')->mustExpireInFuture());

		$verdict = $schema->validate((object) ['card' => (object) [
			'number' => '4014 1828 2909 8807',
			'expiry' => '2026-07',
			'name' => 'K Miller',
			'security_code' => '936',
		]])->forField('card')->forConstraint('expiryInFuture');

		$this->assertSame($expected, $verdict->status);
	}

	/**
	 * A region from the time zone database, spelled the way it spells it. An offset is not a zone —
	 * it is right for half the year where daylight saving applies — and a misspelling that PHP
	 * happens to forgive is one another language might not.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function notZones(): iterable
	{
		yield 'an offset' => ['+10:00'];
		yield 'not a region' => ['Nowhere/Land'];
		yield 'not the database spelling' => ['australia/sydney'];
		yield 'nothing' => [''];
	}

	#[Test]
	#[DataProvider('notZones')]
	public function a_time_zone_is_a_region_named_as_the_database_names_it(string $zone): void
	{
		$this->expectException(InvalidConfiguration::class);

		new Definition($zone, 'checkout');
	}

	#[Test]
	public function utc_is_a_zone_like_any_other_when_it_is_chosen(): void
	{
		$this->assertSame('UTC', (new Definition('UTC', 'checkout'))->timeZone->getId());
	}
}
