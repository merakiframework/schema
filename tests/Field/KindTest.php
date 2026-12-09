<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\FieldName;
use Meraki\Schema\Json\Types;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A kind of field has one name wherever it is named rather than built: the type a document writes,
 * the first segment of a language pack's key, the kind a malformed value says it is not.
 */
#[Group('field')]
#[CoversClass(Kind::class)]
#[CoversClass(MalformedValue::class)]
final class KindTest extends TestCase
{
	/** @return iterable<string, array{string, class-string}> */
	public static function everyTypeADocumentWrites(): iterable
	{
		foreach (Types::FIELDS as $type => $class) {
			yield $type => [$type, $class];
		}
	}

	/**
	 * The document format's table and this rule are two ways of saying the same thing, so a pack
	 * written against the format finds its keys without knowing anything about PHP.
	 *
	 * @param class-string $class
	 */
	#[Test]
	#[DataProvider('everyTypeADocumentWrites')]
	public function a_kind_is_named_as_a_document_names_its_type(string $type, string $class): void
	{
		$this->assertSame($type, Kind::ofClass($class)->name);
	}

	#[Test]
	public function a_kind_is_named_the_same_whether_asked_of_the_field_or_its_class(): void
	{
		$this->assertSame('phone-number', (string) Kind::of(new PhoneNumber(new FieldName('mobile'), ['AU'])));
	}

	/**
	 * Somebody else's field has no entry in any table, and still has a kind: the same rule, applied
	 * to its own class.
	 *
	 * @param class-string $class
	 */
	#[Test]
	#[DataProvider('fieldsThisLibraryHasNeverHeardOf')]
	public function a_field_somebody_else_wrote_is_named_by_the_same_rule(string $class, string $kind): void
	{
		$this->assertSame($kind, Kind::ofClass($class)->name);
	}

	/** @return iterable<string, array{string, string}> */
	public static function fieldsThisLibraryHasNeverHeardOf(): iterable
	{
		yield 'one word' => ['App\\Field\\Isbn', 'isbn'];
		yield 'several words' => ['App\\Field\\TaxFileNumber', 'tax-file-number'];
		yield 'an acronym before a word' => ['App\\Field\\URLList', 'url-list'];
		yield 'a number in it' => ['App\\Field\\Base64Image', 'base64-image'];
		yield 'no namespace' => ['Abn', 'abn'];
	}

	#[Test]
	public function a_malformed_value_names_its_kind_as_a_document_does(): void
	{
		$e = MalformedValue::of(PhoneNumber\Value::class, 'it is not a phone number');

		$this->assertSame('phone-number: it is not a phone number.', $e->getMessage());
		$this->assertSame(PhoneNumber\Value::class, $e->valueClass);
	}
}
