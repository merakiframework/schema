<?php
declare(strict_types=1);

namespace Meraki\Schema\Message;

use Meraki\Schema\Exception\IncompleteVocabulary;
use Meraki\Schema\Field;
use Meraki\Schema\FieldName;
use Brick\DateTime\TimeZoneRegion;
use ReflectionClass;

/**
 * Every key a language pack may define, and what each one is allowed to say.
 *
 * This is what makes a data-only pack type-safe. A pack is `.mfr` files with no PHP in them, so
 * nothing about it can be checked by a compiler — but the *vocabulary* it is written against is
 * entirely knowable from this library: the field kinds, the name each constraint reports under, and
 * the parts a structured value has. Reading it off the classes rather than keeping a list means it
 * cannot go stale, which is the failure this is here to prevent: a pack quietly missing wording for
 * a constraint added two releases ago.
 *
 * The vocabulary is published, too, in `language-pack-v1.json` in meraki/schema-spec, so a pack is
 * written against the format rather than against this library, and an implementation in another
 * language words its verdicts under the same keys. Kinds are named as the documents name field
 * types, by {@see Field\Kind}. A test holds what is read here to exactly what the format lists, so
 * a check added to a field is a key the format gains in the same release.
 *
 *     vendor/bin/schema-lang validate .     # in a pack's own CI
 *     vendor/bin/schema-lang keys           # what a pack may define
 *
 * ### Why it builds one of every field
 *
 * A field's constraints are assembled in its constructor, so there is no way to ask a *class* what
 * it reports under. Some fields need more than a name to build — a currency, a country, a set of
 * cases, a source of slots, a time zone — and those are listed below with the smallest thing that satisfies
 * them. A new field that needs an argument and is not listed raises, which is the point: the
 * vocabulary should refuse to be quietly incomplete.
 */
final class Vocabulary
{
	/** The keys that are wording rather than sentences, and take no variables. */
	public const FIXED_KEYS = ['list.separator', 'list.lastSeparator', 'bound.true', 'bound.false'];

	/** Why a shape can fail; the suffixes of a `shape.*` key. */
	public const SHAPE_PROBLEMS = ['missing', 'unreadable', 'oversized', 'interrupted'];

	/** What a `shape.*` message may name. */
	public const SHAPE_VARIABLES = ['field', 'kind'];

	/** What a constraint message may name. */
	public const CONSTRAINT_VARIABLES = ['field', 'kind', 'part', 'bound'];

	/** @var array<string, Field>|null one of each, built once */
	private static ?array $fields = null;

	/**
	 * One built instance of every field this library ships, keyed by the name a pack calls it —
	 * its kind, `phone-number` for `PhoneNumber`.
	 *
	 * @return array<string, Field>
	 */
	public static function fields(): array
	{
		if (self::$fields !== null) {
			return self::$fields;
		}

		$fields = [];

		foreach (glob(dirname(__DIR__) . '/Field/*.php') ?: [] as $file) {
			$class = Field::class . '\\' . basename($file, '.php');

			if (!class_exists($class) || !is_a($class, Field::class, true)) {
				continue;
			}

			if ((new ReflectionClass($class))->isAbstract()) {
				continue;
			}

			$kind = Field\Kind::ofClass($class)->name;
			$fields[$kind] = self::build($class);
		}

		ksort($fields);

		return self::$fields = $fields;
	}

	/** @return list<string> */
	public static function kinds(): array
	{
		return array_keys(self::fields());
	}

	/**
	 * The names each kind reports a violation under, in the order its checks are declared.
	 *
	 * Read off the kind's {@see Field\Check} enum rather than the constraints it holds, because not
	 * every check is a constraint: `amountRequired` is what an incomplete shape reports for money
	 * with no amount, and still a sentence a pack writes.
	 *
	 * @return array<string, list<string>>
	 */
	public static function constraintsByKind(): array
	{
		return array_map(
			static fn(Field $field): array => array_map(
				static fn(Field\Check $check): string => (string) $check->value,
				self::checksOf($field),
			),
			self::fields(),
		);
	}

	/**
	 * The part each check concerns, for the checks that concern one.
	 *
	 * @return array<string, array<string, string>> kind => check name => part
	 */
	public static function partsByConstraint(): array
	{
		$parts = [];

		foreach (self::fields() as $kind => $field) {
			foreach (self::checksOf($field) as $check) {
				$part = $check->part();

				if ($part !== null) {
					$parts[$kind][(string) $check->value] = (string) $part->value;
				}
			}
		}

		return $parts;
	}

	/**
	 * Every check a field can report: the cases of the enum beside its class, `Money\Check` for
	 * `Money`, or — for a field with none there — the checks its constraints make.
	 *
	 * @return list<Field\Check>
	 */
	private static function checksOf(Field $field): array
	{
		$enum = $field::class . '\\Check';

		if (enum_exists($enum) && is_a($enum, Field\Check::class, true)) {
			return $enum::cases();
		}

		$checks = [];

		foreach ($field->constraints as $constraint) {
			$checks[] = $constraint->code;
		}

		return $checks;
	}

	/**
	 * Every part any value has, whether or not a constraint mentions it.
	 *
	 * Wider than {@see self::partsByConstraint()} on purpose: `{$part}` is translated through a
	 * `part.*` entry, and a pack should be able to name a part that nothing currently fails on.
	 *
	 * @return array<string, list<string>>
	 */
	public static function partsByKind(): array
	{
		$parts = [];

		foreach (self::fields() as $kind => $field) {
			$names = Field\ValueClass::partNamesOf($field);

			if ($names !== []) {
				$parts[$kind] = $names;
			}
		}

		return $parts;
	}

	/** @return list<string> */
	public static function constraintNames(): array
	{
		$names = [];

		foreach (self::constraintsByKind() as $forKind) {
			$names = [...$names, ...$forKind];
		}

		$names = array_values(array_unique($names));
		sort($names);

		return $names;
	}

	/** @return list<string> */
	public static function partNames(): array
	{
		$names = [];

		foreach (self::partsByKind() as $forKind) {
			$names = [...$names, ...$forKind];
		}

		$names = array_values(array_unique($names));
		sort($names);

		return $names;
	}

	/**
	 * Every key a pack may define, sorted.
	 *
	 * Not every key it *should*: most of these are overrides that exist so a pack can say something
	 * more specific when the generic wording is wrong, and leaving one out is how a pack says the
	 * generic wording is fine.
	 *
	 * @return list<string>
	 */
	public static function keys(): array
	{
		$keys = self::FIXED_KEYS;

		foreach (self::SHAPE_PROBLEMS as $problem) {
			$keys[] = "shape.{$problem}";
		}

		foreach (self::constraintNames() as $name) {
			$keys[] = $name;
		}

		foreach (self::partNames() as $part) {
			$keys[] = "part.{$part}";
		}

		$byConstraint = self::partsByConstraint();

		foreach (self::constraintsByKind() as $kind => $names) {
			$keys[] = "kind.{$kind}";

			foreach (self::SHAPE_PROBLEMS as $problem) {
				$keys[] = "{$kind}.shape.{$problem}";
			}

			foreach ($names as $name) {
				$keys[] = "{$kind}.{$name}";

				if (isset($byConstraint[$kind][$name])) {
					$part = $byConstraint[$kind][$name];
					$keys[] = "{$kind}.{$part}.{$name}";
					$keys[] = "{$part}.{$name}";
				}
			}
		}

		$keys = array_values(array_unique($keys));
		sort($keys);

		return $keys;
	}

	/**
	 * What a message under this key is allowed to name.
	 *
	 * Null for a key that is not part of the vocabulary at all, which a caller reports differently:
	 * an unknown key is a typo or a stale pack, while a message naming the wrong variable is a
	 * mistake inside a key that does exist.
	 *
	 * @return list<string>|null
	 */
	public static function variablesFor(string $key): ?array
	{
		if (!in_array($key, self::keys(), true)) {
			return null;
		}

		if (in_array($key, self::FIXED_KEYS, true)
			|| str_starts_with($key, 'kind.')
			|| str_starts_with($key, 'part.')
		) {
			return [];
		}

		return str_contains($key, 'shape.') ? self::SHAPE_VARIABLES : self::CONSTRAINT_VARIABLES;
	}

	/**
	 * The smallest thing that builds each field.
	 *
	 * @param class-string<Field> $class
	 */
	private static function build(string $class): Field
	{
		$name = new FieldName('f');

		return match ($class) {
			Field\Enum::class => new Field\Enum($name, ['a', 'b']),
			Field\Money::class => new Field\Money($name, ['AUD' => 2]),
			Field\Address::class => new Field\Address($name, ['AU']),
			Field\PhoneNumber::class => new Field\PhoneNumber($name, ['AU']),
			Field\Collection::class => new Field\Collection($name, new Field\Text(new FieldName('item'))),
			Field\Slot::class => new Field\Slot($name, self::sourceNobodyAsks()),
			Field\CreditCard::class => new Field\CreditCard($name, TimeZoneRegion::of('UTC')),
			default => self::buildPlain($class),
		};
	}

	/**
	 * A slot needs a source to be built, and the vocabulary only reads the names its constraints
	 * report under — so this one is never asked anything, and would not know if it were.
	 */
	private static function sourceNobodyAsks(): Field\Slot\Source
	{
		return new readonly class() implements Field\Slot\Source {
			public Field\Slot\SourceId $id;

			public Field\Slot\Type $slotType;

			public function __construct()
			{
				$this->id = new Field\Slot\SourceId('vocabulary');
				$this->slotType = Field\Slot\Type::DateTime;
			}

			public function availabilityOf(Field\Slot\Value $slot): Field\Slot\Availability
			{
				return Field\Slot\Availability::CannotCheck;
			}
		};
	}

	/**
	 * @param class-string<Field> $class
	 * @throws IncompleteVocabulary if the field needs more than a name and nobody has said what
	 */
	private static function buildPlain(string $class): Field
	{
		$constructor = (new ReflectionClass($class))->getConstructor();

		if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 1) {
			throw IncompleteVocabulary::fieldNeedsMoreThanAName($class, self::class);
		}

		return new $class(new FieldName('f'));
	}
}
