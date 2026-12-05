<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Definition;
use Meraki\Schema\Exception\InvalidConfiguration;
use Meraki\Schema\Exception\InvalidDefault;
use Meraki\Schema\Exception\InvalidRule;
use Meraki\Schema\Exception\MalformedDocument;
use Meraki\Schema\Field;
use Meraki\Schema\FieldName;
use Meraki\Schema\FieldScope;
use Meraki\Schema\Rule;
use Meraki\Schema\Rule\Condition;
use Meraki\Schema\Scope;
use Brick\DateTime\Clock;
use Brick\DateTime\TimeZoneRegion;
use Closure;
use JsonException;
use stdClass;

/**
 * Builds a schema from a document.
 *
 * ### A document is rebuilt the way code builds a schema
 *
 * Every field goes through its own constructor and withers, every rule through the same
 * {@see Rule\Draft} an author writes, and every rule is added with {@see Definition::addRule()}.
 * Nothing is set directly. So a document cannot describe a field that code could not have built:
 * a minimum below a baseline, a bound past its own maximum, a currency that does not exist — each
 * raises exactly what it raises for code. What a wither cannot check — a key the format does not
 * have, a value of the wrong JSON type, a type it does not describe — is refused before any wither
 * is called, as a {@see MalformedDocument} naming where.
 *
 * ### What the document cannot carry
 *
 * Two things, both handed to the reader rather than written down:
 *
 * - **Slot sources.** A source is the application's code; the document names it by id.
 * - **A clock.** Where *now* comes from on this machine, as {@see Definition} takes one.
 *
 * The time zone days are counted in is *not* one of them. It is the schema's, written in the
 * document, so a card is judged against the same day whatever machine reads it.
 *
 * Neither needs anything beyond this library and the data it already ships with.
 */
final readonly class Reader
{
	/** @var array<string, Field\Slot\Source> by id */
	private array $sources;

	/**
	 * @param iterable<Field\Slot\Source> $sources every source a slot field may name
	 * @param Clock|null $clock where *now* comes from, for the schema and every field that asks
	 * @throws InvalidConfiguration if two sources share an id
	 */
	public function __construct(
		iterable $sources = [],
		private ?Clock $clock = null,
	) {
		$byId = [];

		foreach ($sources as $source) {
			$id = (string) $source->id;

			if (isset($byId[$id])) {
				throw InvalidConfiguration::sourceIdIsUsedTwice($id);
			}

			$byId[$id] = $source;
		}

		$this->sources = $byId;
	}

	/**
	 * Raises what code building the same schema would raise, and {@see MalformedDocument} for what
	 * only a document can get wrong.
	 *
	 * @throws MalformedDocument if the document does not describe a schema
	 * @throws InvalidConfiguration if a field refuses what the document configures
	 * @throws InvalidDefault if a default is not one its field can hold
	 * @throws InvalidRule if a rule could never hold, or changes a field that is not there
	 */
	public function read(string $json): Definition
	{
		try {
			$decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $notJson) {
			throw MalformedDocument::isNotJson($notJson->getMessage());
		}

		$document = Read::object($decoded, '');
		Read::onlyKeys($document, ['$schema', 'name', 'timeZone', 'fields', 'rules'], '', 'a schema');

		$version = Read::stringIn($document, '$schema', '');

		if (Version::tryFrom($version) === null) {
			throw MalformedDocument::namesAnUnreadableVersion(
				$version,
				array_map(static fn(Version $known): string => $known->value, Version::cases()),
			);
		}

		$schema = new Definition(
			Read::stringIn($document, 'timeZone', ''),
			Read::stringIn($document, 'name', ''),
			clock: $this->clock,
		);

		foreach (Read::objectsIn($document, 'fields', '') as $index => $field) {
			$schema->add($this->field($field, $schema->timeZone, "/fields/{$index}"));
		}

		foreach (Read::objectsIn($document, 'rules', '') as $index => $rule) {
			$schema->addRule($this->rule($rule, $schema->fields, "/rules/{$index}"));
		}

		return $schema;
	}

	/**
	 * @throws MalformedDocument
	 */
	private function field(stdClass $document, TimeZoneRegion $timeZone, string $at): Field
	{
		$type = Read::stringIn($document, 'type', $at);
		$class = Types::FIELDS[$type] ?? throw MalformedDocument::namesAnUnknownFieldType(
			"{$at}/type",
			$type,
			array_keys(Types::FIELDS),
		);
		$name = new FieldName(Read::stringIn($document, 'name', $at));

		[$field, $built] = $this->construct($class, $name, $document, $timeZone, $at);

		return $this->configure($field, $document, $at, "a {$type} field", ['type', 'name', ...$built]);
	}

	/**
	 * The field, built from the constructor arguments the document carries, and which keys those
	 * were. An argument the document leaves out takes the constructor's own default.
	 *
	 * @param class-string<Field> $class
	 * @return array{Field, list<string>}
	 * @throws MalformedDocument
	 */
	private function construct(
		string $class,
		FieldName $name,
		stdClass $document,
		TimeZoneRegion $timeZone,
		string $at,
	): array {
		$given = static fn(string $key): bool => property_exists($document, $key);

		return match ($class) {
			Field\Address::class, Field\PhoneNumber::class => [
				new $class($name, Read::strings($document->allowedCountries ?? [], "{$at}/allowedCountries")),
				['allowedCountries'],
			],
			Field\Collection::class => [
				new Field\Collection($name, ...$this->template($document, $timeZone, $at)),
				['template'],
			],
			Field\CreditCard::class => [new Field\CreditCard($name, $timeZone, $this->clock), []],
			Field\DateTime::class => [
				new Field\DateTime($name, ...array_filter([
					'precision' => $given('precision')
						? Read::enum(
							Field\DateTime\TimePrecision::class,
							$document->precision,
							"{$at}/precision",
						)
						: null,
					'policy' => $given('policy')
						? Read::enum(Field\DateTime\PrecisionPolicy::class, $document->policy, "{$at}/policy")
						: null,
				])),
				['precision', 'policy'],
			],
			Field\Enum::class => [
				new Field\Enum($name, Read::strings(Read::required($document, 'cases', $at), "{$at}/cases")),
				['cases'],
			],
			Field\Money::class => [
				new Field\Money(
					$name,
					$this->scales($document->allowedCurrencies ?? [], "{$at}/allowedCurrencies"),
				),
				['allowedCurrencies'],
			],
			Field\Number::class => [
				new Field\Number($name, Read::nullableInt($document->scale ?? null, "{$at}/scale")),
				['scale'],
			],
			Field\Slot::class => [
				new Field\Slot($name, $this->slotSource($document, $at)),
				['source', 'slotType'],
			],
			Field\Time::class => [
				new Field\Time($name, ...array_filter([
					'precision' => $given('precision')
						? Read::enum(Field\Time\Precision::class, $document->precision, "{$at}/precision")
						: null,
					'policy' => $given('policy')
						? Read::enum(Field\Time\PrecisionPolicy::class, $document->policy, "{$at}/policy")
						: null,
				])),
				['precision', 'policy'],
			],
			default => [new $class($name), []],
		};
	}

	/**
	 * @return list<Field>
	 * @throws MalformedDocument
	 */
	private function template(stdClass $document, TimeZoneRegion $timeZone, string $at): array
	{
		$fields = [];

		foreach (Read::objectsIn($document, 'template', $at) as $index => $field) {
			$fields[] = $this->field($field, $timeZone, "{$at}/template/{$index}");
		}

		return $fields;
	}

	/**
	 * @return array<string, int>
	 * @throws MalformedDocument
	 */
	private function scales(mixed $value, string $at): array
	{
		$scales = [];

		foreach (Read::map($value, $at) as $currency => $scale) {
			$scales[$currency] = Read::int($scale, "{$at}/{$currency}");
		}

		return $scales;
	}

	/**
	 * The source a slot field names, checked against the type the document says it offers — the
	 * one thing a reader in another language takes on trust from the document.
	 *
	 * @throws MalformedDocument
	 */
	private function slotSource(stdClass $document, string $at): Field\Slot\Source
	{
		$source = $this->source(Read::required($document, 'source', $at), "{$at}/source");

		if (property_exists($document, 'slotType')) {
			$documented = Read::enum(Field\Slot\Type::class, $document->slotType, "{$at}/slotType");

			if ($documented !== $source->slotType) {
				throw MalformedDocument::disagreesWithItsSource(
					"{$at}/slotType",
					$documented->value,
					(string) $source->id,
					$source->slotType->value,
				);
			}
		}

		return $source;
	}

	/**
	 * @throws MalformedDocument
	 */
	private function source(mixed $id, string $at): Field\Slot\Source
	{
		$id = Read::string($id, $at);

		return $this->sources[$id] ?? throw MalformedDocument::namesAnUnknownSource(
			$at,
			$id,
			array_map('strval', array_keys($this->sources)),
		);
	}

	/**
	 * Applies every key the constructor did not take, each through the wither that sets it, then
	 * whether it is optional, then its default — last, because every wither re-checks the default
	 * against the constraints so far.
	 *
	 * Shared by fields and by the changes a rule makes, so a rule can do through a document exactly
	 * what an author could do through the withers, and nothing more.
	 *
	 * @param list<string> $skip keys already dealt with
	 * @throws MalformedDocument
	 */
	private function configure(Field $field, stdClass $document, string $at, string $what, array $skip): Field
	{
		$appliers = self::appliers($field);
		$allowed = [...$skip, ...array_keys($appliers), 'optional', 'defaultValue'];

		Read::onlyKeys($document, $allowed, $at, $what);
		self::assertEachBoundIsSaidOnce($field, $document, $at);

		foreach (get_object_vars($document) as $key => $value) {
			if (in_array($key, $skip, true) || !isset($appliers[$key])) {
				continue;
			}

			$field = $appliers[$key]($field, $value, "{$at}/{$key}", $this);
		}

		if (property_exists($document, 'optional')) {
			$field = Read::bool($document->optional, "{$at}/optional")
				? $field->makeOptional()
				: $field->makeRequired();
		}

		if (property_exists($document, 'defaultValue')) {
			$field = $field->defaultsTo($document->defaultValue);
		}

		return $field;
	}

	/**
	 * @throws MalformedDocument
	 */
	private static function assertEachBoundIsSaidOnce(Field $field, stdClass $document, string $at): void
	{
		$hasBounds = $field instanceof Field\Date
			|| $field instanceof Field\DateTime
			|| $field instanceof Field\Time;

		if (!$hasBounds) {
			return;
		}

		foreach ([['from', 'after'], ['until', 'through']] as [$one, $other]) {
			if (($document->{$one} ?? null) !== null && ($document->{$other} ?? null) !== null) {
				throw MalformedDocument::statesABoundTwice($at, $one, $other);
			}
		}
	}

	/**
	 * For each property a field's withers can set, how to set it from a document.
	 *
	 * One entry per property, and the wither named in it is the one an author calls — so this
	 * table is the configuration surface of every field, said once more in terms of a document.
	 *
	 * @return array<string, Closure(mixed, mixed, string, self): Field>
	 */
	private static function appliers(Field $field): array
	{
		$length = [
			'minLength' => static fn($f, $v, $at) => $f->minLengthOf(Read::int($v, $at)),
			'maxLength' => static fn($f, $v, $at) => $f->maxLengthOf(Read::nullableInt($v, $at)),
		];
		$countries = self::replaced(
			static fn($f) => $f->clearAllowedCountries(),
			static fn($f, string ...$codes) => $f->allowCountries(...$codes),
			Read::strings(...),
		);

		return match (true) {
			$field instanceof Field\Address => [
				'allowedCountries' => $countries,
				'precision' => static fn($f, $v, $at) => $f->minPrecisionOf(
					Read::enum(Field\Address\Precision::class, $v, $at),
				),
				'streetVisitable' => self::flag(
					static fn($f) => $f->streetVisitable,
					static fn($f) => $f->mustBeVisitable(),
				),
			],
			$field instanceof Field\Boolean => [
				'requiresAcceptance' => self::flag(
					static fn($f) => $f->requiresAcceptance,
					static fn($f) => $f->mustBeAccepted(),
				),
			],
			$field instanceof Field\Collection => [
				'minCount' => static fn($f, $v, $at) => $f->minCountOf(Read::int($v, $at)),
				'maxCount' => static fn($f, $v, $at) => $f->maxCountOf(Read::nullableInt($v, $at)),
				'allowsDuplicates' => self::flag(
					static fn($f) => $f->allowsDuplicates,
					static fn($f) => $f->allowDuplicates(),
				),
				'rowRules' => static fn($f, $v, $at, self $reader) => $reader->rowRules($f, $v, $at),
			],
			$field instanceof Field\CreditCard => [
				'mustExpireInFuture' => self::flag(
					static fn($f) => $f->mustExpireInFuture,
					static fn($f) => $f->mustExpireInFuture(),
				),
			],
			$field instanceof Field\Date, $field instanceof Field\DateTime, $field instanceof Field\Time => [
				'from' => self::bound(
					static fn($f) => $f->from,
					static fn($f, $p) => $f->from($p),
					Read::string(...),
				),
				'after' => self::bound(
					static fn($f) => $f->after,
					static fn($f, $p) => $f->after($p),
					Read::string(...),
				),
				'until' => self::bound(
					static fn($f) => $f->until,
					static fn($f, $p) => $f->until($p),
					Read::string(...),
				),
				'through' => self::bound(
					static fn($f) => $f->through,
					static fn($f, $p) => $f->through($p),
					Read::string(...),
				),
				'interval' => static fn($f, $v, $at) => $f->atIntervalsOf(Read::string($v, $at)),
			],
			$field instanceof Field\Duration => [
				'minValue' => self::bound(
					static fn($f) => $f->minValue,
					static fn($f, $d) => $f->minValueOf($d),
					Read::string(...),
				),
				'maxValue' => self::bound(
					static fn($f) => $f->maxValue,
					static fn($f, $d) => $f->maxValueOf($d),
					Read::string(...),
				),
				'step' => static fn($f, $v, $at) => $v === null
					? $f->clearStep()
					: $f->inIncrementsOf(Read::string($v, $at)),
			],
			$field instanceof Field\EmailAddress => [
				'minLength' => $length['minLength'],
				'maxLength' => static fn($f, $v, $at) => $f->maxLengthOf(Read::int($v, $at)),
				'allowedDomains' => self::replaced(
					static fn($f) => $f->clearAllowedDomains(),
					static fn($f, string ...$domains) => $f->allowDomains(...$domains),
					Read::strings(...),
				),
				'disallowedDomains' => self::replaced(
					static fn($f) => $f->clearDisallowedDomains(),
					static fn($f, string ...$domains) => $f->disallowDomains(...$domains),
					Read::strings(...),
				),
			],
			$field instanceof Field\File => [
				'minSize' => static fn($f, $v, $at) => $f->minSizeOf(Read::int($v, $at)),
				'maxSize' => static fn($f, $v, $at) => $f->maxSizeOf(Read::nullableInt($v, $at)),
				'allowedTypes' => self::replaced(
					static fn($f) => $f->clearAllowedTypes(),
					static fn($f, string ...$types) => $f->allowTypes(...$types),
					Read::strings(...),
				),
				'disallowedTypes' => self::replaced(
					static fn($f) => $f->clearDisallowedTypes(),
					static fn($f, string ...$types) => $f->disallowTypes(...$types),
					Read::strings(...),
				),
			],
			$field instanceof Field\Money => [
				'allowedCurrencies' => static fn($f, $v, $at, self $reader) => self::currencies(
					$f,
					$reader->scales($v, $at),
				),
				'minAmounts' => self::amounts(
					static fn($f, string $code, string $amount) => $f->minAmountOf($code, $amount),
				),
				'maxAmounts' => self::amounts(
					static fn($f, string $code, string $amount) => $f->maxAmountOf($code, $amount),
				),
			],
			$field instanceof Field\Name => $length,
			$field instanceof Field\Number => [
				'scale' => static fn($f, $v, $at) => $f->scaleTo(Read::nullableInt($v, $at)),
				'maxPrecision' => static fn($f, $v, $at) => $f->maxPrecisionOf(Read::nullableInt($v, $at)),
				'minValue' => self::bound(
					static fn($f) => $f->minValue,
					static fn($f, $n) => $f->minValueOf($n),
					Read::number(...),
				),
				'maxValue' => self::bound(
					static fn($f) => $f->maxValue,
					static fn($f, $n) => $f->maxValueOf($n),
					Read::number(...),
				),
				'step' => static fn($f, $v, $at) => $v === null
					? $f->clearStep()
					: $f->inIncrementsOf(Read::number($v, $at)),
			],
			$field instanceof Field\Password => [
				...$length,
				'minStrength' => self::bound(
					static fn($f) => $f->minStrength,
					static fn($f, $strength) => $f->minStrengthOf($strength),
					static fn($v, $at) => Read::enum(Field\Password\Strength::class, $v, $at),
				),
				'minUppercaseChars' => self::bound(
					static fn($f) => $f->minUppercaseChars,
					static fn($f, $n) => $f->minNumberOfUppercaseChars($n),
					Read::int(...),
				),
				'minLowercaseChars' => self::bound(
					static fn($f) => $f->minLowercaseChars,
					static fn($f, $n) => $f->minNumberOfLowercaseChars($n),
					Read::int(...),
				),
				'minDigits' => self::bound(
					static fn($f) => $f->minDigits,
					static fn($f, $n) => $f->minNumberOfDigits($n),
					Read::int(...),
				),
				'minSymbols' => self::bound(
					static fn($f) => $f->minSymbols,
					static fn($f, $n) => $f->minNumberOfSymbols($n),
					Read::int(...),
				),
			],
			$field instanceof Field\PhoneNumber => [
				'allowedCountries' => $countries,
				'numberType' => static fn($f, $v, $at) => $f->ofType(
					Read::enum(Field\PhoneNumber\Type::class, $v, $at),
				),
			],
			$field instanceof Field\Slot => [
				'source' => static fn($f, $v, $at, self $reader) => $f->offeredBy($reader->source($v, $at)),
				'slotType' => static fn($f, $v, $at) => match (Read::enum(Field\Slot\Type::class, $v, $at)) {
					$f->slotType => $f,
					default => throw MalformedDocument::cannotBeUndone($at),
				},
			],
			$field instanceof Field\Text => [
				...$length,
				'pattern' => static fn($f, $v, $at) => $f->mustMatch(Read::nullableString($v, $at)),
			],
			$field instanceof Field\Uri => [
				...$length,
				'allowedSchemes' => self::replaced(
					static fn($f) => $f->clearAllowedSchemes(),
					static fn($f, string ...$schemes) => $f->allowSchemes(...$schemes),
					Read::strings(...),
				),
			],
			$field instanceof Field\Uuid => [
				'allowedVersions' => self::replaced(
					static fn($f) => $f->clearAllowedVersions(),
					static fn($f, int ...$versions) => $f->allowVersions(...$versions),
					Read::ints(...),
				),
			],
			default => [],
		};
	}

	/**
	 * A requirement a wither switches on and none switches off. `false` is accepted where it is
	 * already off, and refused where it is on.
	 *
	 * @param Closure(mixed): bool $isOn
	 * @param Closure(mixed): Field $switchOn
	 * @return Closure(mixed, mixed, string): Field
	 */
	private static function flag(Closure $isOn, Closure $switchOn): Closure
	{
		return static fn($f, $v, $at) => match (true) {
			Read::bool($v, $at) => $switchOn($f),
			$isOn($f) => throw MalformedDocument::cannotBeUndone($at),
			default => $f,
		};
	}

	/**
	 * A bound a wither sets and none removes, so `null` is accepted only where it is already unset.
	 *
	 * @param Closure(mixed): mixed $current
	 * @param Closure(mixed, mixed): Field $set
	 * @param Closure(mixed, string): mixed $read
	 * @return Closure(mixed, mixed, string): Field
	 */
	private static function bound(Closure $current, Closure $set, Closure $read): Closure
	{
		return static fn($f, $v, $at) => match (true) {
			$v !== null => $set($f, $read($v, $at)),
			$current($f) !== null => throw MalformedDocument::cannotBeUndone($at),
			default => $f,
		};
	}

	/**
	 * A list replaced rather than added to. The `allow*()` withers add, so the list is cleared first
	 * and the document's list is the whole of it.
	 *
	 * @param Closure(mixed): Field $clear
	 * @param Closure(mixed, mixed...): Field $add
	 * @param Closure(mixed, string): list<mixed> $read
	 * @return Closure(mixed, mixed, string): Field
	 */
	private static function replaced(Closure $clear, Closure $add, Closure $read): Closure
	{
		return static function ($f, $v, $at) use ($clear, $add, $read): Field {
			$items = $read($v, $at);
			$cleared = $clear($f);

			return $items === [] ? $cleared : $add($cleared, ...$items);
		};
	}

	/**
	 * @param array<string, int> $scales
	 */
	private static function currencies(Field\Money $field, array $scales): Field
	{
		$cleared = $field->clearAllowedCurrencies();

		return $scales === [] ? $cleared : $cleared->allowCurrencies($scales);
	}

	/**
	 * Amounts by currency, each through the wither that sets one.
	 *
	 * @param Closure(mixed, string, string): Field $set
	 * @return Closure(mixed, mixed, string): Field
	 */
	private static function amounts(Closure $set): Closure
	{
		return static function ($f, $v, $at) use ($set): Field {
			foreach (Read::map($v, $at) as $currency => $amount) {
				$f = $set($f, (string) $currency, Read::string($amount, "{$at}/{$currency}"));
			}

			return $f;
		};
	}

	/**
	 * A collection's own rules, read against its template.
	 *
	 * `forEachRow()` adds, so a document — or a rule's change — has to list the rules already there
	 * first, unchanged. A change that drops or rewrites one is something no author could write.
	 *
	 * @throws MalformedDocument
	 */
	private function rowRules(Field\Collection $collection, mixed $value, string $at): Field\Collection
	{
		$documents = Read::objects($value, $at);
		$existing = $collection->rowRules->toArray();

		foreach ($existing as $index => $rule) {
			$unchanged = isset($documents[$index])
				&& Encode::asText($documents[$index], '') === Encode::asText($rule, '');

			if (!$unchanged) {
				throw MalformedDocument::cannotBeUndone("{$at}/{$index}");
			}
		}

		$template = new Field\Set(...$collection->template);
		$added = [];

		foreach (array_slice($documents, count($existing), preserve_keys: true) as $index => $rule) {
			$added[] = $this->rule($rule, $template, "{$at}/{$index}");
		}

		return $added === [] ? $collection : $collection->forEachRow(...$added);
	}

	/**
	 * @throws MalformedDocument
	 */
	private function rule(stdClass $document, Field\Set $against, string $at): Rule\Draft
	{
		Read::onlyKeys($document, ['when', 'then', 'else'], $at, 'a rule');

		$draft = new Rule\Draft($this->condition(Read::objectIn($document, 'when', $at), "{$at}/when"));

		foreach (Read::objectsIn($document, 'then', $at) as $index => $outcome) {
			$draft = $draft->then($this->outcome($outcome, $against, "{$at}/then/{$index}"));
		}

		foreach (Read::objects($document->else ?? [], "{$at}/else") as $index => $outcome) {
			$draft = $draft->else($this->outcome($outcome, $against, "{$at}/else/{$index}"));
		}

		return $draft;
	}

	/**
	 * @throws MalformedDocument
	 */
	private function condition(stdClass $document, string $at): Condition
	{
		$type = Read::stringIn($document, 'type', $at);
		$class = Types::CONDITIONS[$type] ?? throw MalformedDocument::namesAnUnknownCondition(
			"{$at}/type",
			$type,
			array_keys(Types::CONDITIONS),
		);
		$scope = static fn(): string => Read::stringIn($document, 'scope', $at);
		$keys = static fn(string ...$keys) => Read::onlyKeys(
			$document,
			['type', ...$keys],
			$at,
			"a {$type} condition",
		);

		switch ($class) {
			case Condition\AllOf::class:
			case Condition\AnyOf::class:
				$keys('conditions');
				$conditions = [];

				foreach (Read::objectsIn($document, 'conditions', $at) as $index => $condition) {
					$conditions[] = $this->condition($condition, "{$at}/conditions/{$index}");
				}

				return new $class(...$conditions);

			case Condition\IsBetween::class:
				$keys('scope', 'atLeast', 'atMost');

				return new Condition\IsBetween(
					$scope(),
					self::expectation(Read::required($document, 'atLeast', $at), "{$at}/atLeast"),
					self::expectation(Read::required($document, 'atMost', $at), "{$at}/atMost"),
				);

			case Condition\IsIn::class:
				$keys('scope', 'candidates');

				return new Condition\IsIn(
					$scope(),
					(array) self::expectation(Read::listIn($document, 'candidates', $at), "{$at}/candidates"),
				);

			case Condition\Contains::class:
				$keys('scope', 'needle');

				return new Condition\Contains($scope(), Read::stringIn($document, 'needle', $at));

			case Condition\Matches::class:
				$keys('scope', 'pattern');

				return new Condition\Matches($scope(), Read::stringIn($document, 'pattern', $at));

			case Condition\IsEmpty::class:
			case Condition\IsNotEmpty::class:
				$keys('scope');

				return new $class($scope());

			case Condition\Quantified::class:
				$keys('quantifier', 'condition');
				$of = $this->condition(Read::objectIn($document, 'condition', $at), "{$at}/condition");

				$quantifier = Read::required($document, 'quantifier', $at);

				return $of instanceof Rule\Scoped
					? new Condition\Quantified(
						Read::enum(Rule\Quantifier::class, $quantifier, "{$at}/quantifier"),
						$of,
					)
					: throw MalformedDocument::isNotA("{$at}/condition", 'a condition about one field', $of);

			default:
				$keys('scope', 'expected');

				$expected = Read::required($document, 'expected', $at);

				return new $class($scope(), self::expectation($expected, "{$at}/expected"));
		}
	}

	/**
	 * What a condition compares against: a value as written, or `{"$scope": …}` for another field.
	 */
	private static function expectation(mixed $value, string $at): mixed
	{
		if ($value instanceof stdClass && array_keys(get_object_vars($value)) === ['$scope']) {
			return Scope::parse(Read::string($value->{'$scope'}, "{$at}/\$scope"));
		}

		if (is_array($value)) {
			return array_map(static fn(mixed $item): mixed => self::expectation($item, $at), $value);
		}

		return $value;
	}

	/**
	 * @throws MalformedDocument
	 */
	private function outcome(stdClass $document, Field\Set $against, string $at): Field|Rule\Outcome
	{
		$action = Read::stringIn($document, 'action', $at);
		$path = Read::stringIn($document, 'field', $at);

		if ($action === 'ignore') {
			Read::onlyKeys($document, ['action', 'field'], $at, 'an ignore outcome');

			return new Rule\Outcome\Ignore($path);
		}

		if ($action !== 'reconfigure') {
			throw MalformedDocument::namesAnUnknownOutcome(
				"{$at}/action",
				$action,
				['ignore', 'reconfigure'],
			);
		}

		Read::onlyKeys($document, ['action', 'field', 'changes'], $at, 'a reconfigure outcome');

		$scope = Scope::parse($path);

		if (!$scope instanceof FieldScope) {
			throw MalformedDocument::doesNotAddressAField("{$at}/field", $path);
		}

		$target = $against->findByName($scope->field)
			?? throw MalformedDocument::targetsAFieldThatIsNotThere("{$at}/field", $path);
		$changes = Read::objectIn($document, 'changes', $at);

		// A copy even when nothing changes: an outcome is read by comparing the field it is given
		// against the one on the schema, and the very same instance reads as one never configured.
		return $this->configure(
			$target->reconfiguredWith([]),
			$changes,
			"{$at}/changes",
			'a change to a field',
			[],
		);
	}
}
