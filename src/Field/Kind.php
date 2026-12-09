<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\Field;
use Stringable;

/**
 * What a kind of field is called wherever it is named rather than built.
 *
 * The type a definition document writes it under — `credit-card`, `date-time` — which is also the
 * first segment of a language pack's key and the kind a malformed value says it is not. One
 * spelling everywhere a person or another implementation meets it, so a pack never has to learn a
 * PHP class name, and the message vocabulary in meraki/schema-spec can list kinds the way the
 * documents already do.
 *
 * Derived from the class rather than looked up, so a field somebody else wrote has a kind too:
 * `App\Field\Isbn` is `isbn`. Every type this library ships is written under exactly the name
 * this derives; `Json\Types` keeps its own table because the format is closed, and a test holds
 * the two together.
 */
final readonly class Kind implements Stringable
{
	private function __construct(public string $name)
	{
	}

	public static function of(Field $field): self
	{
		return self::ofClass($field::class);
	}

	/**
	 * The class's short name, kebab-cased: `PhoneNumber` is `phone-number`, `URLList` is
	 * `url-list`.
	 */
	public static function ofClass(string $class): self
	{
		$at = strrpos($class, '\\');
		$short = $at === false ? $class : substr($class, $at + 1);

		return new self(strtolower((string) preg_replace(
			['/([A-Z]+)([A-Z][a-z])/', '/([a-z0-9])([A-Z])/'],
			'$1-$2',
			$short,
		)));
	}

	public function __toString(): string
	{
		return $this->name;
	}
}
