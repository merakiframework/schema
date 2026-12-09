<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Definition;
use Meraki\Schema\Field\Slot\FixedSource;
use Meraki\Schema\Field\Slot\Type;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A definition's fingerprint: the SHA-256 of its document in RFC 8785 canonical form.
 *
 * Canonical because the point is that another language can work it out too. A UI that stored a
 * definition and is later handed a resolution document checks the two belong together by hashing
 * what it holds — so the bytes hashed cannot depend on how this library happened to order keys or
 * space them, or on PHP's way of printing a float. RFC 8785 (JSON Canonicalization Scheme) fixes
 * all three, and has an implementation in most languages already.
 *
 * The number and ordering cases below are the RFC's own test vectors.
 */
#[Group('json')]
#[CoversClass(Canonical::class)]
final class FingerprintTest extends TestCase
{
	/**
	 * Written out by hand rather than worked out by the code under test, so this pins the
	 * algorithm: keys sorted, no whitespace, then SHA-256 over the UTF-8 bytes.
	 */
	#[Test]
	public function the_fingerprint_is_the_sha256_of_the_canonical_document(): void
	{
		$schema = new Definition('UTC', 'tiny');
		$schema->add($schema->createTextField('a')->minLengthOf(2));

		$canonical = '{"$schema":"https://raw.githubusercontent.com/merakiframework/schema-spec/main/definition-v1.json",'
			. '"fields":[{"minLength":2,"name":"a","type":"text"}],"name":"tiny","rules":[],"timeZone":"UTC"}';

		$this->assertSame($canonical, Canonical::of($schema));
		$this->assertSame('sha256:' . hash('sha256', $canonical), $schema->fingerprint());
	}

	/**
	 * Two definitions that say the same thing are the same definition, however each was built.
	 * Reading a document back gives the fingerprint it was written with — the case a UI holding
	 * the stored document depends on.
	 */
	#[Test]
	public function a_definition_read_back_has_the_fingerprint_it_was_written_with(): void
	{
		$schema = new Definition('Australia/Sydney', 'booking');
		$source = FixedSource::named('consults', Type::DateTime);
		$schema->add(
			$schema->createSlotField('appointment', $source),
			$schema->createTextField('notes')->maxLengthOf(500)->makeOptional(),
		);

		$read = (new Reader(sources: [$source]))->read((string) json_encode($schema));

		$this->assertSame($schema->fingerprint(), $read->fingerprint());
	}

	#[Test]
	public function a_change_to_the_definition_changes_its_fingerprint(): void
	{
		$before = new Definition('UTC', 'signup');
		$before->add($before->createTextField('username')->minLengthOf(3));

		$after = new Definition('UTC', 'signup');
		$after->add($after->createTextField('username')->minLengthOf(4));

		$elsewhere = new Definition('Australia/Sydney', 'signup');
		$elsewhere->add($elsewhere->createTextField('username')->minLengthOf(3));

		$this->assertNotSame($before->fingerprint(), $after->fingerprint());
		$this->assertNotSame($before->fingerprint(), $elsewhere->fingerprint());
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function numbers(): iterable
	{
		yield 'zero' => ['0000000000000000', '0'];
		yield 'minus zero' => ['8000000000000000', '0'];
		yield 'min pos number' => ['0000000000000001', '5e-324'];
		yield 'min neg number' => ['8000000000000001', '-5e-324'];
		yield 'max pos number' => ['7fefffffffffffff', '1.7976931348623157e+308'];
		yield 'max neg number' => ['ffefffffffffffff', '-1.7976931348623157e+308'];
		yield 'max pos int' => ['4340000000000000', '9007199254740992'];
		yield 'max neg int' => ['c340000000000000', '-9007199254740992'];
		yield '~2**68' => ['4430000000000000', '295147905179352830000'];
		yield 'just under 1e+23' => ['44b52d02c7e14af5', '9.999999999999997e+22'];
		yield '1e+23' => ['44b52d02c7e14af6', '1e+23'];
		yield 'just over 1e+23' => ['44b52d02c7e14af7', '1.0000000000000001e+23'];
		yield 'high, below exponent form' => ['444b1ae4d6e2ef4e', '999999999999999700000'];
		yield 'high, still below' => ['444b1ae4d6e2ef4f', '999999999999999900000'];
		yield 'high, exponent form' => ['444b1ae4d6e2ef50', '1e+21'];
		yield 'low, exponent form' => ['3eb0c6f7a0b5ed8c', '9.999999999999997e-7'];
		yield 'low, decimal form' => ['3eb0c6f7a0b5ed8d', '0.000001'];
		yield 'round to even' => ['41b3de4355555553', '333333333.3333332'];
		yield 'round to even, 2' => ['41b3de4355555554', '333333333.33333325'];
		yield 'round to even, 3' => ['41b3de4355555555', '333333333.3333333'];
		yield 'round to even, 4' => ['41b3de4355555556', '333333333.3333334'];
		yield 'round to even, 5' => ['41b3de4355555557', '333333333.33333343'];
		yield 'small negative' => ['becbf647612f3696', '-0.0000033333333333333333'];
		yield 'precision loss' => ['43143ff3c1cb0959', '1424953923781206.2'];
	}

	/**
	 * Numbers are written as ECMAScript writes them, which is the one rule that differs most from
	 * PHP's own: `1e+21` rather than `1.0e+21`, and no trailing `.0`.
	 */
	#[Test]
	#[DataProvider('numbers')]
	public function a_number_is_written_as_ecmascript_writes_it(string $ieee754, string $expected): void
	{
		$number = unpack('E', (string) hex2bin($ieee754));

		$this->assertIsArray($number);
		$this->assertSame($expected, Canonical::of($number[1]));
	}

	/**
	 * An integer past 2^53 is a number no JavaScript reader holds exactly, so it is written the
	 * way one would print what it holds.
	 */
	#[Test]
	public function an_integer_too_large_for_a_double_is_written_as_the_double_it_becomes(): void
	{
		$this->assertSame('9223372036854776000', Canonical::of(PHP_INT_MAX));
		$this->assertSame('42', Canonical::of(42));
	}

	/**
	 * Keys are sorted by their UTF-16 code units, not by bytes or code points. The two differ for
	 * the emoji and the Hebrew letter below: by code point the emoji sorts last; by UTF-16 unit its
	 * leading surrogate sorts it first.
	 */
	#[Test]
	public function keys_are_sorted_by_utf16_code_units(): void
	{
		$object = (object) [
			"\u{20ac}" => 'Euro Sign',
			"\r" => 'Carriage Return',
			"\u{fb33}" => 'Hebrew Letter Dalet With Dagesh',
			'1' => 'One',
			"\u{1f600}" => 'Emoji: Grinning Face',
			"\u{80}" => 'Control',
			"\u{f6}" => 'Latin Small Letter O With Diaeresis',
		];

		$this->assertSame(
			"{\"\\r\":\"Carriage Return\",\"1\":\"One\",\"\u{80}\":\"Control\",\"\u{f6}\":\"Latin Small Letter O With Diaeresis\","
			. "\"\u{20ac}\":\"Euro Sign\",\"\u{1f600}\":\"Emoji: Grinning Face\",\"\u{fb33}\":\"Hebrew Letter Dalet With Dagesh\"}",
			Canonical::of($object),
		);
	}

	/**
	 * Strings escape only what JSON requires: quotes, backslashes and control characters, the
	 * last as `\u00xx` in lower case where no short form exists. Slashes and everything outside
	 * ASCII are written as themselves.
	 */
	#[Test]
	public function strings_escape_only_what_json_requires(): void
	{
		$this->assertSame(
			"\"\u{20ac}\$\\u000f\\nA'B\\\"\\\\\\\\\\\"/\u{2028}\"",
			Canonical::of("\u{20ac}\$\u{0f}\nA'B\"\\\\\"/\u{2028}"),
		);
	}

	/**
	 * Nested all the way down, and an empty object stays an object.
	 */
	#[Test]
	public function every_level_is_sorted_and_empty_containers_keep_their_kind(): void
	{
		$this->assertSame(
			'{"a":{"x":[3,{"m":true,"n":null}],"y":{}},"b":[]}',
			Canonical::of(['b' => [], 'a' => ['y' => new \stdClass(), 'x' => [3, (object) ['n' => null, 'm' => true]]]]),
		);
	}
}
