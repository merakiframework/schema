<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule;

use Meraki\Schema\Definition;
use Meraki\Schema\Field\Collection;
use Meraki\Schema\ResolvedField;
use Meraki\Schema\SchemaValidationResult;
use Meraki\Schema\ValueSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rule asks about the value a field will be judged on: what was submitted, else the prefill,
 * else the authored default — the same precedence the field itself follows.
 *
 * It used to skip the prefill. A default switched a rule on, and so did a submitted answer, but
 * a prefill did not, so a returning customer whose saved choice was email was still shown the
 * phone field — which vanished once they sent the form, because by then the answer had been
 * submitted. The first page now matches what will be judged.
 */
#[Group('rule')]
#[CoversClass(Definition::class)]
#[CoversClass(Application::class)]
final class RulesSeeTheValueUsedTest extends TestCase
{
	private static function contact(?string $defaultMethod = null): Definition
	{
		$schema = new Definition('UTC', 'contact');
		$method = $schema->createEnumField('method', ['email', 'phone']);
		$schema->add(
			$method = $defaultMethod === null ? $method : $method->defaultsTo($defaultMethod),
			$email = $schema->createEmailAddressField('email'),
			$phone = $schema->createTextField('phone'),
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

	#[Test]
	public function a_prefill_switches_a_rule_on_when_nothing_was_submitted(): void
	{
		$result = self::contact()->resolve(prefilledWith: (object) ['method' => 'email']);

		$this->assertTrue(self::field($result, 'phone')->wasIgnored());
		$this->assertFalse(self::field($result, 'email')->wasIgnored());
	}

	#[Test]
	public function it_does_so_when_validating_too(): void
	{
		$result = self::contact()->validate((object) ['email' => 'ada@example.com'], prefilledWith: (object) ['method' => 'email']);

		$this->assertFalse($result->anyFailed());
		$this->assertTrue(self::field($result, 'phone')->wasIgnored());
	}

	#[Test]
	public function what_was_submitted_beats_the_prefill_for_a_rule_as_for_the_field(): void
	{
		$result = self::contact()->resolve((object) ['method' => 'phone'], prefilledWith: (object) ['method' => 'email']);

		$this->assertTrue(self::field($result, 'email')->wasIgnored());
		$this->assertFalse(self::field($result, 'phone')->wasIgnored());
	}

	#[Test]
	public function the_prefill_beats_the_default_for_a_rule_as_for_the_field(): void
	{
		$result = self::contact(defaultMethod: 'email')->resolve(prefilledWith: (object) ['method' => 'phone']);

		$this->assertTrue(self::field($result, 'email')->wasIgnored());
		$this->assertFalse(self::field($result, 'phone')->wasIgnored());
	}

	#[Test]
	public function the_default_still_switches_a_rule_on_when_there_is_neither(): void
	{
		$result = self::contact(defaultMethod: 'email')->resolve();

		$this->assertTrue(self::field($result, 'phone')->wasIgnored());
	}

	#[Test]
	public function the_prefill_is_still_reported_as_a_prefill(): void
	{
		$method = self::field(self::contact()->resolve(prefilledWith: (object) ['method' => 'email']), 'method');

		$this->assertSame(ValueSource::Prefilled, $method->source);
	}

	#[Test]
	public function a_prefilled_list_switches_its_row_rules_on(): void
	{
		$schema = new Definition('UTC', 'order');
		$kind = $schema->createEnumField('kind', ['digital', 'physical']);
		$address = $schema->createTextField('address');
		$schema->add(
			$schema->createCollectionField('lines', $kind, $address)
				->forEachRow($kind->when()->equals('digital')->thenIgnore($address)),
		);

		$lines = $schema->resolve(prefilledWith: (object) ['lines' => ['download' => (object) ['kind' => 'digital']]])->forField('lines');

		$this->assertInstanceOf(Collection\Result::class, $lines);
		$this->assertTrue($lines->itemAt('download')?->forField('address')?->wasIgnored());
	}
}
