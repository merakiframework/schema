<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Definition;
use Meraki\Schema\Field;
use Composer\InstalledVersions;
use Brick\DateTime\TimeZoneRegion;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * The documents this library writes are the documents the format describes.
 *
 * The format is defined outside this library, by JSON Schema in meraki/schema-spec, because every
 * implementation reads the same documents and none of them owns it. This holds the PHP side to
 * that definition from both directions: everything written conforms to it, and for every field
 * type the keys it allows are exactly the keys the reader reads. A key added to one and not the
 * other is the drift a reader in another language would meet first.
 */
#[Group('json')]
#[Group('api')]
#[CoversNothing]
final class SpecificationTest extends TestCase
{
	/**
	 * @return stdClass the definition, decoded
	 */
	private static function definition(): stdClass
	{
		$file = InstalledVersions::getInstallPath('meraki/schema-spec') . '/v1.json';
		$definition = json_decode((string) file_get_contents($file));

		self::assertInstanceOf(stdClass::class, $definition, "{$file} is not a JSON object.");

		return $definition;
	}

	#[Test]
	public function the_definition_is_the_edition_this_library_writes(): void
	{
		$this->assertSame(Version::CURRENT->value, self::definition()->{'$id'});
	}

	/**
	 * Every schema the round-trip sweep builds: one field of each type, configured, and one rule
	 * for each condition and outcome.
	 *
	 * @return iterable<string, array{Definition}>
	 */
	public static function writtenSchemas(): iterable
	{
		foreach (RoundTripTest::configuredFields() as $type => [$field]) {
			yield "a {$type} field" => [(new Definition('UTC', 'written'))->add($field)];
		}

		foreach (RoundTripTest::rules() as $name => [$addRule]) {
			$schema = RoundTripTest::ruleSchema();
			$addRule($schema);

			yield "a rule: {$name}" => [$schema];
		}
	}

	#[Test]
	#[DataProvider('writtenSchemas')]
	public function every_document_this_library_writes_is_one_the_format_describes(Definition $schema): void
	{
		$validator = new Validator();
		$validator->resolver()?->registerRaw(self::definition(), Version::CURRENT->value);

		$result = $validator->validate(json_decode((string) json_encode($schema)), Version::CURRENT->value);
		$errors = $result->error() === null ? [] : (new ErrorFormatter())->format($result->error());

		$this->assertTrue($result->isValid(), (string) json_encode($errors, JSON_PRETTY_PRINT));
	}

	/**
	 * Read off the reader itself rather than restated here: the keys its constructor step takes
	 * and the keys it has a wither for, which together are everything it accepts.
	 */
	#[Test]
	#[DataProvider('everyFieldType')]
	public function the_format_allows_a_field_exactly_the_keys_the_reader_reads(Field $field): void
	{
		$type = Types::ofField($field);
		$document = json_decode((string) json_encode($field));

		[$built, $configurable] = self::keysTheReaderReads($field, $document);
		$reads = [...['type', 'name', 'optional', 'defaultValue'], ...$built, ...$configurable];

		$allows = [
			...array_keys(get_object_vars(self::definition()->{'$defs'}->{"field.{$type}"}->properties)),
			...array_keys(get_object_vars(self::definition()->{'$defs'}->configuration->properties)),
		];

		sort($reads);
		sort($allows);

		$this->assertSame(array_values(array_unique($reads)), array_values(array_unique($allows)), $type);
	}

	/** @return iterable<string, array{Field}> */
	public static function everyFieldType(): iterable
	{
		foreach (RoundTripTest::configuredFields() as $type => [$field]) {
			yield $type => [$field];
		}
	}

	/**
	 * @return array{list<string>, list<string>}
	 */
	private static function keysTheReaderReads(Field $field, stdClass $document): array
	{
		$reader = RoundTripTest::reader();

		[$rebuilt, $built] = (new ReflectionMethod(Reader::class, 'construct'))->invoke(
			$reader,
			$field::class,
			$field->name,
			$document,
			TimeZoneRegion::of('UTC'),
			'',
		);

		$appliers = (new ReflectionMethod(Reader::class, 'appliers'))->invoke(null, $rebuilt);

		return [$built, array_keys($appliers)];
	}
}
