<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Collection;

use Meraki\Schema\AggregatedValidationResult;
use Meraki\Schema\Json;
use Meraki\Schema\Message;
use Meraki\Schema\ResolvedField;

/**
 * One item of a collection, resolved against one request: a result per template field, and the
 * key the item arrived under.
 *
 * Being able to say *which* item is the point. Results used to be flattened into one list per
 * collection, so you could tell that an item had failed but never which — which made a repeatable
 * section impossible to report on in a real form. That was a documented defect, and this is its
 * fix.
 *
 * @extends AggregatedValidationResult<ResolvedField>
 */
final class Item extends AggregatedValidationResult implements \JsonSerializable
{
	/**
	 * @param string $key the name the row arrived under — `['first_night' => …]` gives
	 *        `'first_night'`. Worth having because "row 3 is wrong" is a poor thing to tell
	 *        someone about a named section, and because it is what a rule addresses.
	 *
	 *        A name rather than a position: there is only ever one answer to "which row is this",
	 *        and a position answered it differently depending on what was submitted above it.
	 */
	public function __construct(
		public readonly string $key,
		ResolvedField ...$fields,
	) {
		parent::__construct(...$fields);
	}

	/**
	 * `{"key": …, "status": …, "fields": […]}`, each field written as a schema's are.
	 *
	 * @return array{key: string, status: string, fields: list<ResolvedField>}
	 */
	public function jsonSerialize(): array
	{
		return [
			'key' => $this->key,
			'status' => Json\Encode::status($this->status),
			'fields' => $this->results,
		];
	}

	/**
	 * The same row with every field's messages rendered in one language.
	 *
	 * An item carries no messages of its own — it is not a field and has no verdicts that are its
	 * own — so this exists only to pass the translator on. Without it a form with a collection would
	 * translate the collection's errors and leave every error inside a row blank, which is the worse
	 * half of the two.
	 */
	public function withMessagesFrom(?Message\Translator $translator): self
	{
		$fields = [];

		foreach ($this->results as $result) {
			assert($result instanceof ResolvedField);

			$fields[] = $result->withMessagesFrom($translator);
		}

		return new self($this->key, ...$fields);
	}

	/**
	 * One of this item's fields, by the name the template gave it — `starts_at`, not
	 * `sessions.0.starts_at`. An item has no idea what collection it belongs to, and a template
	 * field is named once rather than once per item.
	 */
	public function forField(string $fieldName): ?ResolvedField
	{
		foreach ($this->results as $result) {
			if ($result instanceof ResolvedField && (string) $result->field->name === $fieldName) {
				return $result;
			}
		}

		return null;
	}
}
