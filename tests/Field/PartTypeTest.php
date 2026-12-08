<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Comparison\Order;
use Meraki\Schema\Exception\IncomparableValues;
use Brick\DateTime\LocalDate;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The three parts a rule compares in their own terms: an amount, a card's expiry, a file's size.
 *
 * Each knows its equality and its order, reads an expectation the way its value reads input,
 * prints as text for the textual verbs, and is written in a document exactly as the bare value it
 * wraps was, so nothing a resolution writes changes.
 */
#[Group('field')]
#[CoversClass(Money\Amount::class)]
#[CoversClass(CreditCard\Expiry::class)]
#[CoversClass(File\Size::class)]
final class PartTypeTest extends TestCase
{
	#[Test]
	public function an_amount_is_a_number_whatever_its_scale(): void
	{
		$twelveFifty = new Money\Amount(BigDecimal::of('12.50'));

		$this->assertTrue($twelveFifty->equals(new Money\Amount(BigDecimal::of('12.5'))));
		$this->assertFalse($twelveFifty->equals(new Money\Amount(BigDecimal::of('12.51'))));
		$this->assertSame(Order::Greater, $twelveFifty->compareTo(new Money\Amount(BigDecimal::of('9.99'))));
		$this->assertSame(Order::Equal, $twelveFifty->compareTo(new Money\Amount(BigDecimal::of('12.5'))));
		$this->assertSame('12.50', (string) $twelveFifty);
	}

	#[Test]
	public function an_expiry_is_ordered_by_day(): void
	{
		$september = new CreditCard\Expiry(LocalDate::of(2026, 9, 30));

		$this->assertTrue($september->equals(new CreditCard\Expiry(LocalDate::of(2026, 9, 30))));
		$this->assertSame(Order::Less, $september->compareTo(new CreditCard\Expiry(LocalDate::of(2026, 10, 31))));
		$this->assertSame('2026-09-30', (string) $september);
	}

	#[Test]
	public function a_size_is_a_count_of_bytes(): void
	{
		$size = new File\Size(2048);

		$this->assertTrue($size->equals(new File\Size(2048)));
		$this->assertSame(Order::Greater, $size->compareTo(new File\Size(1024)));
		$this->assertSame('2048', (string) $size);
	}

	#[Test]
	public function a_negative_size_is_not_one(): void
	{
		$this->expectException(MalformedValue::class);

		new File\Size(-1);
	}

	/** In a document each is what the bare value was: an amount and an expiry text, a size a number. */
	#[Test]
	public function each_is_written_as_the_value_it_holds(): void
	{
		$this->assertSame('"12.50"', json_encode(new Money\Amount(BigDecimal::of('12.50'))));
		$this->assertSame('"2026-09-30"', json_encode(new CreditCard\Expiry(LocalDate::of(2026, 9, 30))));
		$this->assertSame('2048', json_encode(new File\Size(2048)));
	}

	/**
	 * @param class-string<OrderedPart> $type
	 */
	#[Test]
	#[DataProvider('expectations')]
	public function an_expectation_is_read_the_way_the_value_reads_input(string $type, mixed $expectation, ?OrderedPart $expected): void
	{
		$this->assertEquals($expected, $type::tryFrom($expectation));
	}

	/** @return iterable<string, array{class-string<OrderedPart>, mixed, OrderedPart|null}> */
	public static function expectations(): iterable
	{
		$amount = static fn(string $amount): Money\Amount => new Money\Amount(BigDecimal::of($amount));
		$expiry = static fn(int $year, int $month, int $day): CreditCard\Expiry => new CreditCard\Expiry(LocalDate::of($year, $month, $day));

		yield 'an amount from an int' => [Money\Amount::class, 10, $amount('10')];
		yield 'an amount from a float' => [Money\Amount::class, 12.5, $amount('12.5')];
		yield 'an amount from a string' => [Money\Amount::class, '12.50', $amount('12.50')];
		yield 'an amount from a BigDecimal' => [Money\Amount::class, BigDecimal::of('3'), $amount('3')];
		yield 'an amount from an amount' => [Money\Amount::class, $amount('7'), $amount('7')];
		yield 'no amount from words' => [Money\Amount::class, 'ten', null];
		yield 'no amount from a list' => [Money\Amount::class, ['10'], null];
		yield 'no amount from true' => [Money\Amount::class, true, null];

		yield 'an expiry from a month is its last day' => [CreditCard\Expiry::class, '2026-02', $expiry(2026, 2, 28)];
		yield 'an expiry from a date' => [CreditCard\Expiry::class, '2026-09-15', $expiry(2026, 9, 15)];
		yield 'an expiry from a LocalDate' => [CreditCard\Expiry::class, LocalDate::of(2026, 9, 15), $expiry(2026, 9, 15)];
		yield 'no expiry from month 13' => [CreditCard\Expiry::class, '2026-13', null];
		yield 'no expiry from words' => [CreditCard\Expiry::class, 'next year', null];
		yield 'no expiry from a number' => [CreditCard\Expiry::class, 202609, null];

		yield 'a size from an int' => [File\Size::class, 1024, new File\Size(1024)];
		yield 'a size from digits' => [File\Size::class, '1024', new File\Size(1024)];
		yield 'a size from a whole float' => [File\Size::class, 1024.0, new File\Size(1024)];
		yield 'no size below nothing' => [File\Size::class, -1, null];
		yield 'no size from a fraction' => [File\Size::class, '1.5', null];
		yield 'no size from a fractional float' => [File\Size::class, 1.5, null];
		yield 'no size from words' => [File\Size::class, 'big', null];
	}

	#[Test]
	public function none_of_them_is_the_same_as_another_kind(): void
	{
		$amount = new Money\Amount(BigDecimal::of('2048'));
		$size = new File\Size(2048);

		// Equality never raises: a different kind is simply not equal.
		$this->assertFalse($amount->equals($size));
		$this->assertFalse($size->equals($amount));
	}

	#[Test]
	public function an_amount_is_not_ordered_against_another_kind(): void
	{
		$this->expectException(IncomparableValues::class);
		$this->expectExceptionMessage('An amount can only be ordered against another amount.');

		new Money\Amount(BigDecimal::of('1'))->compareTo(new File\Size(1));
	}

	#[Test]
	public function an_expiry_is_not_ordered_against_another_kind(): void
	{
		$this->expectException(IncomparableValues::class);
		$this->expectExceptionMessage('A card expiry can only be ordered against another card expiry.');

		new CreditCard\Expiry(LocalDate::of(2026, 9, 30))->compareTo(new File\Size(1));
	}

	#[Test]
	public function a_size_is_not_ordered_against_another_kind(): void
	{
		$this->expectException(IncomparableValues::class);
		$this->expectExceptionMessage('A file size can only be ordered against another file size.');

		new File\Size(1)->compareTo(new Money\Amount(BigDecimal::of('1')));
	}
}
