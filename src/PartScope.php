<?php
declare(strict_types=1);

namespace Meraki\Schema;

use Meraki\Schema\Exception\InvalidScope;

/**
 * Names one part of what a field was given — `#/fields/billing_address/value/country`.
 *
 * {@see ValueScope} is the whole value; this is a piece of it. Both are questions about the
 * request rather than about the definition, which is why this sits under `value` rather than
 * beside it.
 *
 * ### Why four segments rather than three
 *
 * `#/fields/billing_address/country` reads better and is ambiguous. The third segment already
 * means *a property of the definition* — `#/fields/age/minValue` — and two fields have a
 * definition property whose name collides with a part of their value:
 *
 * | Scope | Could mean |
 * | --- | --- |
 * | `#/fields/card/name` | the field's own name, or the cardholder's |
 * | `#/fields/resume/name` | the field's own name, or the uploaded file's |
 *
 * Neither collision is exotic — `$name` is on every field — and a precedence rule would make the
 * meaning of a *stored* scope depend on which properties a field happens to have, so adding one
 * later could silently change what an existing rule asks. Putting parts under `value` costs a
 * segment and removes the question.
 *
 * It also says something true: a part is part of the *value*, and the value is what `value` names.
 */
final readonly class PartScope extends Scope
{
	/** The part's name as a path holds it — `postal_code` — which is the case's value. */
	public string $part;

	private function __construct(FieldName|Scope\Locator $in, string $part)
	{
		if ($part === '') {
			throw InvalidScope::partIsMissing();
		}

		$this->part = $part;

		parent::__construct($in);
	}

	/**
	 * One part of a field's value, named by its case so it cannot be misspelt.
	 *
	 *     PartScope::of('billing', Address\Part::Country)   // #/fields/billing/value/country
	 */
	public static function of(FieldName|string $field, Field\Part $part): self
	{
		return new self($field instanceof FieldName ? $field : new FieldName($field), (string) $part->value);
	}

	/**
	 * A part named as text, the way a path holds it.
	 *
	 * Only {@see Scope::parse()} needs this: a path read from a document names its part as text and
	 * cannot know which field's enum it belongs to. The name is checked against the field's parts
	 * where the rule is added, so a misspelt one is still refused before any request. In code,
	 * use {@see self::of()}.
	 *
	 * @internal
	 */
	public static function named(FieldName|Scope\Locator $in, string $part): self
	{
		return new self($in, $part);
	}

	public function __toString(): string
	{
		return $this->prefix() . '/' . ValueScope::SEGMENT . '/' . $this->part;
	}
}
