<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Definition;
use Meraki\Schema\Field;
use Meraki\Schema\Field\Password\Strength;
use Meraki\Schema\Field\ShapeProblem;
use Meraki\Schema\Field\Unreceived;
use Meraki\Schema\Message\Mf2\Mf2Provider;
use Meraki\Schema\Message\Vocabulary;
use Meraki\Schema\SchemaValidationResult;
use Brick\DateTime\TimeZoneRegion;
use Composer\InstalledVersions;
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
		$file = InstalledVersions::getInstallPath('meraki/schema-spec') . '/definition-v1.json';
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
	 * The format was first published as v1.json, and documents written then name it. The file
	 * stays as an alias of definition-v1.json, so what this library writes is valid under either
	 * name, which is what lets the reader treat them as one edition.
	 */
	#[Test]
	#[DataProvider('writtenSchemas')]
	public function a_document_naming_the_format_by_its_first_name_is_still_one_it_describes(Definition $schema): void
	{
		$firstName = 'https://raw.githubusercontent.com/merakiframework/schema-spec/main/v1.json';
		$alias = json_decode((string) file_get_contents(InstalledVersions::getInstallPath('meraki/schema-spec') . '/v1.json'));
		self::assertInstanceOf(stdClass::class, $alias);
		self::assertSame($firstName, $alias->{'$id'});

		$validator = new Validator();
		$validator->resolver()?->registerRaw(self::definition(), Version::CURRENT->value);
		$validator->resolver()?->registerRaw($alias, $firstName);

		$document = json_decode((string) json_encode($schema));
		self::assertInstanceOf(stdClass::class, $document);
		$document->{'$schema'} = $firstName;

		$result = $validator->validate($document, $firstName);
		$errors = $result->error() === null ? [] : (new ErrorFormatter())->format($result->error());

		$this->assertTrue($result->isValid(), (string) json_encode($errors, JSON_PRETTY_PRINT));
		$this->assertSame(Version::V1, Version::named($firstName));
	}

	/**
	 * @return stdClass the resolution format's definition, decoded
	 */
	private static function resolutionDefinition(): stdClass
	{
		$file = InstalledVersions::getInstallPath('meraki/schema-spec') . '/resolution-v1.json';
		$definition = json_decode((string) file_get_contents($file));

		self::assertInstanceOf(stdClass::class, $definition, "{$file} is not a JSON object.");

		return $definition;
	}

	/**
	 * @return stdClass the language pack format, whose $defs are the message vocabulary, decoded
	 */
	private static function vocabularyDefinition(): stdClass
	{
		$file = InstalledVersions::getInstallPath('meraki/schema-spec') . '/language-pack-v1.json';
		$definition = json_decode((string) file_get_contents($file));

		self::assertInstanceOf(stdClass::class, $definition, "{$file} is not a JSON object.");

		return $definition;
	}

	/**
	 * One enum from the vocabulary's definitions, sorted, so a test compares sets rather than the
	 * order somebody happened to write them in.
	 *
	 * @return list<mixed>
	 */
	private static function vocabularyList(string $definition): array
	{
		$listed = self::vocabularyDefinition()->{'$defs'}->{$definition}->enum ?? null;

		self::assertIsArray($listed, "language-pack-v1.json has no '{$definition}' list.");
		sort($listed);

		return array_values($listed);
	}

	/**
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function sorted(array $names): array
	{
		sort($names);

		return array_values($names);
	}

	#[Test]
	public function the_resolution_definition_is_the_edition_this_library_writes(): void
	{
		$this->assertSame(ResolutionVersion::CURRENT->value, self::resolutionDefinition()->{'$id'});
	}

	/**
	 * A resolution of every field type, drawn blank and judged against nothing at all, plus the
	 * shapes only some requests reach: failures worded in a language, messages grouped by part,
	 * a rule's change, and a collection's rows.
	 *
	 * @return iterable<string, array{SchemaValidationResult}>
	 */
	public static function writtenResolutions(): iterable
	{
		$pack = Mf2Provider::fromDirectory(__DIR__ . '/../fixtures/lang/basic');

		foreach (RoundTripTest::configuredFields() as $type => [$field]) {
			$schema = (new Definition('UTC', 'written'))->add($field);

			yield "a blank {$type} field" => [$schema->resolve()];
			yield "a {$type} field given nothing" => [$schema->validate(locale: 'en', messages: $pack)];
		}

		$address = new Definition('UTC', 'signup');
		$address->add($address->createAddressField('billing', ['AU']));

		yield 'an address with a bad postcode' => [$address->validate(
			(object) ['billing' => (object) [
				'street' => ['12 Denham Street'],
				'locality' => 'Rockhampton',
				'postal_code' => '99',
				'country' => 'AU',
			]],
			locale: 'en',
			messages: $pack,
		)];

		$checkout = new Definition('UTC', 'checkout');
		$checkout->add($checkout->createMoneyField('price', ['AUD' => 2]));

		yield 'money without an amount' => [$checkout->validate(
			(object) ['price' => (object) ['currency' => 'AUD']],
			locale: 'en',
			messages: $pack,
		)];

		$household = new Definition('UTC', 'household');
		$household->add($household->createCollectionField(
			'members',
			$household->createTextField('name')->minLengthOf(2),
			$household->createPasswordField('pin'),
		));

		yield 'a collection with rows' => [$household->validate(
			(object) ['members' => ['first' => (object) ['name' => 'A', 'pin' => 'short']]],
			locale: 'en',
			messages: $pack,
		)];

		$login = new Definition('UTC', 'login');
		$login->add($login->createPasswordField('secret'));

		yield 'a password reaching a tier' => [$login->validate((object) ['secret' => 'correct horse battery staple'])];
		yield 'a password below every tier' => [$login->validate((object) ['secret' => 'password'])];

		$application = new Definition('UTC', 'apply');
		$application->add(
			$application->createFileField('cv'),
			$application->createCollectionField('references', $application->createFileField('letter')),
		);

		yield 'uploads that never arrived' => [$application->validate(
			(object) [
				'cv' => Unreceived::oversized(),
				'references' => ['first' => (object) ['letter' => Unreceived::interrupted()]],
			],
			locale: 'en',
			messages: $pack,
		)];

		$contact = new Definition('UTC', 'contact');
		$contact->add(
			$method = $contact->createEnumField('method', ['email', 'phone']),
			$phone = $contact->createTextField('phone'),
		);
		$contact->addRule($method->when()->equals('email')->thenIgnore($phone));

		yield 'a field a rule ignored' => [$contact->validate((object) ['method' => 'email', 'phone' => '0412'])];

		foreach (RoundTripTest::rules() as $name => [$addRule, $matching]) {
			$schema = RoundTripTest::ruleSchema();
			$addRule($schema);

			yield "a request matching a rule: {$name}" => [$schema->resolve($matching)];
		}
	}

	#[Test]
	#[DataProvider('writtenResolutions')]
	public function every_resolution_this_library_writes_is_one_the_format_describes(SchemaValidationResult $result): void
	{
		$validator = new Validator();
		$validator->resolver()?->registerRaw(self::definition(), Version::CURRENT->value);
		$validator->resolver()?->registerRaw(self::resolutionDefinition(), ResolutionVersion::CURRENT->value);
		$validator->resolver()?->registerRaw(self::vocabularyDefinition(), (string) self::vocabularyDefinition()->{'$id'});

		$outcome = $validator->validate(json_decode((string) json_encode($result)), ResolutionVersion::CURRENT->value);
		$errors = $outcome->error() === null ? [] : (new ErrorFormatter())->format($outcome->error());

		$this->assertTrue($outcome->isValid(), (string) json_encode($errors, JSON_PRETTY_PRINT));
	}

	/**
	 * A password's entry reports the tier its secret reached, so the tiers the format allows are
	 * the tiers an author can ask for — in the same order, weakest first — and null for none.
	 */
	#[Test]
	public function the_resolution_format_allows_exactly_the_strength_tiers_there_are(): void
	{
		$this->assertSame(
			[...array_map(static fn(Strength $tier): string => $tier->value, Strength::cases()), null],
			self::resolutionDefinition()->{'$defs'}->strength->enum ?? null,
		);
	}

	/**
	 * Every way a shape can fail is a word a reader has to be ready for, so the format lists
	 * exactly those, beside the three verdicts that are not failures.
	 *
	 * Read from the enum rather than from the pack's `shape.*` keys, because one problem has no
	 * key: an incomplete value is worded part by part, by the `*Required` check of each part
	 * that did not arrive.
	 */
	#[Test]
	public function the_resolution_format_allows_exactly_the_shape_words_there_are(): void
	{
		$this->assertSame(
			['passed', 'pending', 'skipped', ...array_map(static fn(ShapeProblem $problem): string => lcfirst($problem->name), ShapeProblem::cases())],
			self::resolutionDefinition()->{'$defs'}->shape->enum ?? null,
		);
		$this->assertSame(
			array_values(array_diff(array_map(static fn(ShapeProblem $problem): string => lcfirst($problem->name), ShapeProblem::cases()), ['incomplete'])),
			Vocabulary::SHAPE_PROBLEMS,
		);
	}

	/**
	 * A language pack is written against the format's vocabulary, not this library's classes, so
	 * the keys a pack may define here are exactly the keys the format lists — kind by kind, in the
	 * same three families, each naming the same variables. A check added to a field is a key the
	 * format has to gain before this passes, which is what keeps a pack in another language from
	 * being a release behind.
	 */
	#[Test]
	public function a_pack_may_define_exactly_the_keys_the_format_lists(): void
	{
		$families = ['word' => [], 'shapeMessage' => [], 'violationMessage' => []];

		foreach (Vocabulary::keys() as $key) {
			$family = match (Vocabulary::variablesFor($key)) {
				[] => 'word',
				Vocabulary::SHAPE_VARIABLES => 'shapeMessage',
				Vocabulary::CONSTRAINT_VARIABLES => 'violationMessage',
				default => self::fail("{$key} names variables no family of keys names."),
			};

			$families[$family][] = $key;
		}

		foreach ($families as $family => $keys) {
			$this->assertSame(self::sorted($keys), self::vocabularyList($family), $family);
		}
	}

	#[Test]
	public function a_message_may_name_exactly_the_variables_the_format_lists(): void
	{
		$this->assertSame(self::sorted(Vocabulary::SHAPE_VARIABLES), self::vocabularyList('shapeVariable'));
		$this->assertSame(self::sorted(Vocabulary::CONSTRAINT_VARIABLES), self::vocabularyList('violationVariable'));
	}

	/**
	 * The names a key is built from, each against the format: a kind is the type a definition
	 * writes, a check is what a resolution calls a constraint, a part is what input arrives under.
	 */
	#[Test]
	public function a_key_is_built_from_the_names_the_documents_use(): void
	{
		$this->assertSame(self::sorted(array_keys(Types::FIELDS)), self::vocabularyList('kind'));
		$this->assertSame(self::sorted(Vocabulary::kinds()), self::vocabularyList('kind'));
		$this->assertSame(Vocabulary::constraintNames(), self::vocabularyList('check'));
		$this->assertSame(Vocabulary::partNames(), self::vocabularyList('part'));
		$this->assertSame(self::sorted(Vocabulary::SHAPE_PROBLEMS), self::vocabularyList('shapeProblem'));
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
