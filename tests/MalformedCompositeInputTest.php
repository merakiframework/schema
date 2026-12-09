<?php
declare(strict_types=1);

namespace Meraki\Schema;

use Meraki\Schema\Exception\BrokenInputContract;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Form input is attacker-controlled, so a composite handed something that is not a set of
 * sub-field values must report a failure rather than raise. Previously each of these
 * raised an uncaught exception, turning a bad request into a 500.
 */
#[Group('field')]
#[CoversClass(Field\Address::class)]
#[CoversClass(Field\Collection::class)]
#[CoversClass(Field\CreditCard::class)]
#[CoversClass(Field\File::class)]
#[CoversClass(Field\Money::class)]
#[CoversClass(Field\PhoneNumber::class)]
final class MalformedCompositeInputTest extends TestCase
{
	/** @return array<string, array{mixed}> */
	public static function unusableValues(): array
	{
		return [
			'string'  => ['not-an-array'],
			'integer' => [123],
			'float'   => [1.5],
			'boolean' => [true],
		];
	}

	private function schema(): Definition
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createMoneyField('price', ['AUD' => 2]));
		$schema->add($schema->createAddressField('billing', ['AU']));
		$schema->add($schema->createCreditCardField('card'));
		$schema->add($schema->createCollectionField('items', $schema->createTextField('sku')));

		return $schema;
	}

	/**
	 * Asserted against the field itself, not against `anyFailed()` on the whole schema.
	 *
	 * These four read `assertTrue($this->schema()->validate(…)->anyFailed())` for a long time,
	 * and sixteen cases could not fail: the fixture holds four required fields and each test
	 * submits one, so the other three are absent and `anyFailed()` is true whatever the value
	 * under test does. A *valid* price gave `true` just as readily. The "rather than raises"
	 * half still did its job — an exception errors the test — but the "fails" half asserted
	 * nothing at all.
	 */
	#[Test]
	#[DataProvider('unusableValues')]
	public function a_money_field_fails_rather_than_raises(mixed $value): void
	{
		$this->assertTrue($this->schema()->validate((object)['price' => $value])->forField('price')->wasUnreadable());
	}

	#[Test]
	#[DataProvider('unusableValues')]
	public function an_address_field_fails_rather_than_raises(mixed $value): void
	{
		$this->assertTrue($this->schema()->validate((object)['billing' => $value])->forField('billing')->wasUnreadable());
	}

	#[Test]
	#[DataProvider('unusableValues')]
	public function a_credit_card_field_fails_rather_than_raises(mixed $value): void
	{
		$this->assertTrue($this->schema()->validate((object)['card' => $value])->forField('card')->wasUnreadable());
	}

	#[Test]
	#[DataProvider('unusableValues')]
	public function a_collection_field_fails_rather_than_raises(mixed $value): void
	{
		$this->assertTrue($this->schema()->validate((object)['items' => $value])->forField('items')->shape->failed());
	}

	#[Test]
	public function an_optional_composite_still_fails_on_unusable_input(): void
	{
		// Optional excuses an absent value, never a bad one.
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createMoneyField('price', ['AUD' => 2])->makeOptional());

		$this->assertTrue($schema->validate((object)['price' => 'not-an-array'])->anyFailed());
	}

	#[Test]
	public function an_optional_composite_left_out_is_still_skipped(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createMoneyField('price', ['AUD' => 2])->makeOptional());

		$this->assertFalse($schema->validate((object)[])->anyFailed());
	}

	#[Test]
	public function a_list_where_an_item_is_unusable_fails(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createCollectionField('items', $schema->createTextField('sku')));

		$this->assertTrue($schema->validate((object)['items' => ['not-an-item']])->anyFailed());
	}

	#[Test]
	public function well_formed_input_still_passes(): void
	{
		$result = $this->schema()->validate((object)[
			'price'   => (object)['amount' => '99.95', 'currency' => 'AUD'],
			'billing' => (object)['street' => ['1 Queen St'], 'locality' => 'Brisbane', 'subdivision' => 'QLD', 'postal_code' => '4000', 'country' => 'AU'],
			'card'    => (object)['name' => 'Jane Doe', 'number' => '4111111111111111', 'expiry' => '2030-01', 'security_code' => '123'],
			'items'   => ['only' => (object)['sku' => 'ABC']],
		]);

		$this->assertFalse($result->anyFailed());
	}

	#[Test]
	public function an_object_is_still_accepted(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createMoneyField('price', ['AUD' => 2]));

		$this->assertFalse($schema->validate((object)['price' => (object) ['amount' => '99.95', 'currency' => 'AUD']])->anyFailed());
	}

	#[Test]
	public function the_failure_is_reported_against_the_field_itself(): void
	{
		$schema = new Definition('UTC', 'checkout');
		$schema->add($schema->createMoneyField('price', ['AUD' => 2]));

		$resolved = $schema->validate((object)['price' => 'not-an-array'])->forField('price');

		// One field, one failure. This used to walk a tree of sub-field results looking for a
		// constraint named `type`, and assert that `price` failed it while `price.amount` and
		// `price.currency` were skipped — three verdicts for one unreadable value, with the
		// real problem the only one that mattered.
		//
		// A structured field owns its whole value now, so there are no sub-results to bury it
		// under, and readability is no longer a constraint at all: it is the *shape*, which is
		// the precondition every constraint depends on rather than one more rule among them.
		$this->assertTrue($resolved->shape->failed());
		$this->assertNotContains('type', $resolved->constraintNames, '`type` is not a constraint.');

		// Nothing could be checked against a value that could not be read, so every constraint
		// the field does have stands skipped rather than failed.
		foreach ($resolved->constraintNames as $name) {
			$this->assertTrue(
				$resolved->forConstraint($name)->status->skipped(),
				sprintf('"%s" should be skipped when the value is unreadable.', $name),
			);
		}
	}

	/**
	 * Every record-shaped field answers the same three questions the same way.
	 *
	 * The invariant: a part the value **cannot be without** that is absent, or present and
	 * `null`, makes the shape `incomplete` and names the part, so a form can mark the box —
	 * half an amount is not an amount, and no constraint is asked of one. A part the author
	 * **made required** names itself the same way through that part's `*Required` constraint,
	 * because the value is whole without it. A part that was *sent* and holds nothing is
	 * `unreadable` either way — `''` was a decision somebody made, and reading it as absence
	 * would let whitespace satisfy a requiredness check.
	 *
	 * Only `Address` once honoured this. `Money`, `CreditCard` and `PhoneNumber` collapsed all
	 * three cases into `unreadable`, so "you left the amount out" and "the amount is gibberish"
	 * were one verdict with no part on it — which is why `schema-html` ended up collapsing blank
	 * records to null before handing them over.
	 *
	 * One provider across all four, because the point is that they agree: a fifth record field
	 * that disagrees fails here rather than being discovered by a port.
	 *
	 * @param array<string, mixed> $complete
	 */
	#[Test]
	#[DataProvider('recordFields')]
	public function a_required_part_that_is_absent_names_itself(
		callable $make,
		array $complete,
		string $part,
		string $check,
		bool $essential,
	): void {
		$schema = new Definition('UTC', 's');
		$schema->add($make($schema));

		$without = $complete;
		unset($without[$part]);

		foreach (['absent' => $without, 'null' => [$part => null] + $complete] as $how => $given) {
			$result = $schema->validate((object) ['f' => (object) $given])->forField('f');

			if ($essential) {
				$this->assertTrue($result->shape->wasIncomplete(), "{$check}: {$how} should be incomplete");
				$this->assertSame([$part], array_map(static fn(Field\Part $p): string => (string) $p->value, $result->shape->missingParts));
				$this->assertNull($result->forConstraint($check), "{$check}: {$how} is the shape's to report");
			} else {
				$this->assertTrue($result->shape->passed(), "{$check}: {$how} should still be readable");
				$this->assertTrue($result->forConstraint($check)->failed(), "{$check}: {$how} should fail");
			}

			// Either way, the verdict names the part and the check, in one list a form reads.
			$this->assertSame([$check], array_map(static fn(Field\Violation $v): string => $v->name, $result->violations));
			$this->assertSame($part, $result->violations[0]->part?->value, "{$check}: {$how} should name the part");
		}

		// Sent and holding nothing is the other case, and it is a shape failure.
		$blank = $schema->validate((object) ['f' => (object) ([$part => ''] + $complete)])->forField('f');

		$this->assertTrue($blank->wasUnreadable(), "{$check}: blank should be unreadable");
	}

	/** @return iterable<string, array{callable, array<string, mixed>, string, string, bool}> */
	public static function recordFields(): iterable
	{
		yield 'Money' => [
			static fn(Definition $s): Field => $s->createMoneyField('f', ['AUD' => 2]),
			['currency' => 'AUD', 'amount' => '10.00'],
			'amount',
			'amountRequired',
			true,
		];

		yield 'Address' => [
			static fn(Definition $s): Field => $s->createAddressField('f', ['AU']),
			['street' => ['1 Main St'], 'locality' => 'Bne', 'subdivision' => 'QLD', 'postal_code' => '4000', 'country' => 'AU'],
			'locality',
			'localityRequired',
			false,
		];

		yield 'Address without a country' => [
			static fn(Definition $s): Field => $s->createAddressField('f', ['AU']),
			['street' => ['1 Main St'], 'locality' => 'Bne', 'subdivision' => 'QLD', 'postal_code' => '4000', 'country' => 'AU'],
			'country',
			'countryRequired',
			true,
		];

		yield 'CreditCard' => [
			static fn(Definition $s): Field => $s->createCreditCardField('f'),
			['number' => '4111111111111111', 'expiry' => '2030-01', 'name' => 'A B'],
			'expiry',
			'expiryRequired',
			true,
		];

		yield 'PhoneNumber' => [
			static fn(Definition $s): Field => $s->createPhoneNumberField('f', ['AU']),
			['number' => '0411222333', 'country' => 'AU'],
			'number',
			'numberRequired',
			true,
		];
	}

	/**
	 * And the qualifier that makes it an invariant rather than a rule of thumb: none of it
	 * applies to a field nobody has to fill in.
	 */
	#[Test]
	#[DataProvider('recordFields')]
	public function an_optional_field_is_skipped_rather_than_missing(callable $make): void
	{
		$schema = new Definition('UTC', 's');
		$schema->add($make($schema)->makeOptional());

		foreach ([(object) [], (object) ['f' => null]] as $payload) {
			$this->assertTrue($schema->validate($payload)->forField('f')->shape->skipped());
		}
	}
	/**
	 * A key the value does not declare **stops the request**, rather than being reported on it.
	 *
	 * This is the one input failure that is not the submitter's, in any protocol. Keys are
	 * vocabulary rather than data — something always maps a payload onto them, whether that is a
	 * form port, a JSON client or a producer on a queue — so `ammount` is that mapping being
	 * wrong, on every request, for every submitter, until somebody edits a line of code.
	 *
	 * No verdict can say that. A verdict says *this is reportable to whoever submitted*, and
	 * this library cannot see whether that is a person, a peer implementation or a deploy that
	 * went out wrong. One of those wants a 500, one a 400 naming the key, one an alert.
	 *
	 * So it raises and `validate()` stops, with a trace pointing at the line that built the
	 * record, and each port maps that to whatever its protocol means by "the caller is wrong".
	 *
	 * Both halves are asserted, so this cannot pass by refusing everything.
	 *
	 * @param array<string, mixed> $complete
	 */
	#[Test]
	#[DataProvider('recordsWithAStrayKey')]
	public function a_key_the_value_does_not_declare_stops_the_request(callable $make, array $complete, string $stray): void
	{
		$schema = new Definition('UTC', 's');
		$schema->add($make($schema));

		// The same payload without it reads, so the stray key is what this is about.
		$this->assertTrue($schema->validate((object) ['f' => (object) $complete])->forField('f')->shape->passed());

		$this->expectException(BrokenInputContract::class);
		$this->expectExceptionMessageMatches('/\b' . preg_quote($stray, '/') . '\b/');

		$schema->validate((object) ['f' => (object) ([$stray => 'x'] + $complete)]);
	}

	/**
	 * And it stops a `resolve()` too — drawing a form reads the same record as judging one.
	 */
	#[Test]
	public function a_stray_key_stops_a_resolve_as_well(): void
	{
		$schema = new Definition('UTC', 's');
		$schema->add($schema->createMoneyField('f', ['AUD' => 2]));

		$this->expectException(BrokenInputContract::class);

		$schema->resolve((object) ['f' => (object) ['currency' => 'AUD', 'ammount' => '10.00']]);
	}

	/**
	 * It carries the keys, so a port asserts on them rather than parsing English.
	 */
	#[Test]
	public function the_refusal_names_the_keys_it_did_not_accept(): void
	{
		$schema = new Definition('UTC', 's');
		$schema->add($schema->createMoneyField('f', ['AUD' => 2]));

		try {
			$schema->validate((object) ['f' => (object) ['currency' => 'AUD', 'ammount' => '1', 'xyz' => '2']]);
			$this->fail('A stray key should have raised.');
		} catch (BrokenInputContract $broken) {
			$this->assertSame(['ammount', 'xyz'], $broken->unknownKeys);
			$this->assertSame(Field\Money\Value::class, $broken->valueClass);
		}
	}

	/** @return iterable<string, array{callable, array<string, mixed>, string}> */
	public static function recordsWithAStrayKey(): iterable
	{
		// The stray keys are the mistakes that actually happen: a typo, and a part that was
		// renamed out from under a port.
		yield 'Money' => [
			static fn(Definition $s): Field => $s->createMoneyField('f', ['AUD' => 2]),
			['currency' => 'AUD', 'amount' => '10.00'],
			'ammount',
		];

		yield 'Address' => [
			static fn(Definition $s): Field => $s->createAddressField('f', ['AU']),
			['street' => ['1 Main St'], 'locality' => 'Bne', 'subdivision' => 'QLD', 'postal_code' => '4000', 'country' => 'AU'],
			'line1',
		];

		yield 'CreditCard' => [
			static fn(Definition $s): Field => $s->createCreditCardField('f'),
			['number' => '4111111111111111', 'expiry' => '2030-01', 'name' => 'A B'],
			'securty_code',
		];

		yield 'PhoneNumber' => [
			static fn(Definition $s): Field => $s->createPhoneNumberField('f', ['AU']),
			['number' => '0411222333', 'country' => 'AU'],
			'e164',
		];

		yield 'File' => [
			static fn(Definition $s): Field => $s->createFileField('f'),
			['name' => 'cv.pdf', 'type' => 'application/pdf', 'size' => 1024],
			'tmp_name',
		];
	}

	/**
	 * A `$_FILES` entry is not what a file field takes, and `tmp_name` is the proof.
	 *
	 * It is PHP's temporary path: a detail of how one language's web SAPI receives an upload,
	 * beside an `error` code that is that SAPI's verdict on whether the upload finished. A
	 * schema says what a file *is* — a name, a claimed type, a reported size — and a port in
	 * another language has no `$_FILES` to hand over at all.
	 *
	 * This was briefly tolerated on the grounds that a port should not have to strip them. That
	 * had it backwards: taking the three it needs out of an upload is exactly a port's job, and
	 * accepting PHP's plumbing would put one web SAPI's internals in a document meant to be read
	 * by anything.
	 */
	#[Test]
	public function a_raw_php_upload_is_not_a_file(): void
	{
		$schema = new Definition('UTC', 's');
		$schema->add($schema->createFileField('f'));

		$this->expectException(BrokenInputContract::class);

		$schema->validate((object) ['f' => (object) [
			'name' => 'cv.pdf',
			'full_path' => 'documents/cv.pdf',
			'type' => 'application/pdf',
			'tmp_name' => '/tmp/php1234',
			'error' => 0,
			'size' => 1024,
		]]);
	}
}
