<?php
declare(strict_types=1);

namespace Meraki\Schema\Message\Mf2;

use Meraki\SchemaSpec\PackChecker;
use Meraki\SchemaSpec\Vocabulary as Format;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A pack this library accepts is a pack the format accepts, and the other way round.
 *
 * meraki/schema-spec ships the format's own checker, and a language pack's CI runs that one
 * without this library installed. So the two must reach the same verdict on every pack. A pack
 * that passes there and fails here would break on a user's form. A pack that fails there and
 * passes here could never ship, however well this library renders it.
 */
#[Group('messages')]
#[Group('api')]
#[CoversNothing]
final class FormatCheckerAgreementTest extends TestCase
{
	private const PACKS = __DIR__ . '/../../fixtures/lang';

	/** @var list<string> */
	private array $directories = [];

	protected function tearDown(): void
	{
		foreach ($this->directories as $directory) {
			foreach (glob("{$directory}/*") ?: [] as $file) {
				unlink($file);
			}

			rmdir($directory);
		}

		$this->directories = [];
	}

	/**
	 * @param array<string, string> $files file name => contents
	 */
	private function pack(array $files): string
	{
		$directory = sys_get_temp_dir() . '/meraki-agreement-' . bin2hex(random_bytes(6));
		mkdir($directory);
		$this->directories[] = $directory;

		foreach ($files as $name => $contents) {
			file_put_contents("{$directory}/{$name}", $contents);
		}

		return $directory;
	}

	/**
	 * @return array{bool, bool} whether this library accepts it, whether the format does
	 */
	private static function verdicts(string $directory): array
	{
		return [
			(new PackValidator())->check($directory) === [],
			(new PackChecker(Format::bundled()))->check($directory) === [],
		];
	}

	/** @return iterable<string, array{string, string}> */
	public static function entries(): iterable
	{
		$backslash = chr(92);
		$messages = [
			'plain text', '', 'a | b', 'a = b', "{$backslash}{ {$backslash}} {$backslash}{$backslash} {$backslash}|",
			'{|, |}', '{ |, | }', "{|a{$backslash}|b|}", "{|a{$backslash}{$backslash}|}", "{|{$backslash}{$backslash}|}",
			"{|a{$backslash}{$backslash}{$backslash}|}", "{|a{$backslash}}b|}", '{|a{b|}', '{||}',
			'{$field}', '{ $kind }', "{\t\$bound\t}", 'at least {$bound}', 'the {$part}',
			'{$minimum}', '{$bound.x}', '{$}', '{$ bound}', '{$bound :number}', '{$bound @attr}',
			'.match {$bound}', '.input {$bound}', 'a . b', 'a } b', 'a { b', "a {$backslash}n b",
			"trailing {$backslash}", '{|a|b|}', '{|a}b|}', '{|open', '{{quoted}}', '{#b}x{/b}', '{/b}',
			'{@attr}', '{:fn}', '{}', '{ }', '{x}', '{|a|} and {$bound}',
		];

		$keys = [
			'minLength', 'password.minLength', 'address.postal_code.postalCodeFormat', 'shape.missing',
			'money.shape.unreadable', 'kind.text', 'part.postal_code', 'list.separator', 'bound.true',
		];

		foreach ($keys as $key) {
			foreach ($messages as $message) {
				yield "{$key} = {$message}" => [$key, $message];
			}
		}

		yield 'a key spelled in the wrong case' => ['Password.minLength', 'x'];
		yield 'a kind named as a class is' => ['creditCard.numberChecksum', 'x'];
		yield 'a key in no family' => ['nonsense', 'x'];
	}

	#[Test]
	#[DataProvider('entries')]
	public function an_entry_is_accepted_here_exactly_when_the_format_accepts_it(string $key, string $message): void
	{
		[$here, $format] = self::verdicts($this->pack(['en.mfr' => "@locale = en\n{$key} = {$message}"]));

		$this->assertSame($format, $here, $format ? 'The format allows this and the library refuses it.' : 'The format refuses this and the library allows it.');
	}

	/** @return iterable<string, array{string}> */
	public static function resources(): iterable
	{
		yield 'comments, blank lines and padding' => ["# a comment\n\n@locale = en\n   minLength   =   x  "];
		yield 'Windows line endings' => ["@locale = en\r\nminLength = x\r\n"];
		yield 'old Mac line endings' => ["@locale = en\rminLength = x"];
		yield 'a line that is not an entry' => ["@locale = en\nno equals sign"];
		yield 'an entry with no key' => ["@locale = en\n= x"];
		yield 'a key with a space in it' => ["@locale = en\nmin Length = x"];
		yield 'a key written twice' => ["@locale = en\nminLength = a\nminLength = b"];
		yield 'metadata written twice' => ["@locale = en\n@locale = en"];
		yield 'no locale' => ['minLength = x'];
		yield 'an empty locale' => ["@locale =\nminLength = x"];
		yield 'other metadata' => ["@locale = en\n@author = somebody\nminLength = x"];
		yield 'metadata with a bad name' => ["@locale = en\n@ = x"];
		yield 'a byte order mark' => ["\u{FEFF}@locale = en\nminLength = x"];
	}

	#[Test]
	#[DataProvider('resources')]
	public function a_file_is_readable_here_exactly_when_the_format_reads_it(string $source): void
	{
		[$here, $format] = self::verdicts($this->pack(['en.mfr' => $source]));

		$this->assertSame($format, $here, $format ? 'The format reads this and the library refuses it.' : 'The format refuses this and the library reads it.');
	}

	/** @return iterable<string, array{string}> */
	public static function fixturePacks(): iterable
	{
		foreach (glob(self::PACKS . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
			yield basename($directory) => [$directory];
		}
	}

	#[Test]
	#[DataProvider('fixturePacks')]
	public function a_pack_has_as_many_problems_here_as_the_format_finds(string $directory): void
	{
		$this->assertCount(
			count((new PackChecker(Format::bundled()))->check($directory)),
			(new PackValidator())->check($directory),
		);
	}

	/**
	 * Complete means the same in both: what this library would have no sentence for is what the
	 * format's completePack requires and the pack leaves out. Each names a locale its own way
	 * (en-AU here, en_AU as the file is named there), so they are compared as one tag.
	 */
	#[Test]
	public function a_locale_is_missing_the_same_keys_here_as_the_format_says(): void
	{
		foreach ([
			self::PACKS . '/basic',
			$this->pack(['en.mfr' => '@locale = en', 'en_AU.mfr' => "@locale = en_AU\nminLength = x"]),
		] as $directory) {
			$this->assertSame(
				self::sortedLists((new PackChecker(Format::bundled()))->missing($directory)),
				self::sortedLists((new PackValidator())->missing($directory)),
				$directory,
			);
		}
	}

	/**
	 * @param array<string, list<string>> $missing
	 * @return array<string, list<string>>
	 */
	private static function sortedLists(array $missing): array
	{
		$sorted = [];

		foreach ($missing as $locale => $keys) {
			sort($keys);
			$sorted[strtolower(str_replace('-', '_', $locale))] = $keys;
		}

		ksort($sorted);

		return $sorted;
	}
}
