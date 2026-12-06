<?php
declare(strict_types=1);

namespace Meraki\Schema;

use Meraki\Schema\Exception\Unwritable;
use Brick\DateTime\Instant;

/**
 * The result of validating a whole schema: an aggregate of one result per field.
 *
 * Status roll-up is intentionally left to the caller. Use the granular predicates
 * inherited from {@see AggregatedValidationResult} — e.g. `anyFailed()`,
 * `allPassed()`, `anyPending()` — to decide what "valid" means for your use case.
 *
 * ### Written down, it is what a UI draws from
 *
 * `json_encode($result)` writes the resolution document: each field as the rules left it, what was
 * given, every verdict with the limit it applied, and the messages already worded. A UI in any
 * language draws a form from that and nothing else — it never applies a rule, knows a baseline or
 * reads a language pack, so none of this library has to be rebuilt where the form is drawn.
 *
 * The blank form is the same document: {@see Definition::resolve()} with nothing submitted gives
 * every field and every constraint as pending. See docs/API.md for the format, and the
 * `resolution-v1.json` definition in merakiframework/schema-spec for every key.
 */
final class SchemaValidationResult extends AggregatedValidationResult implements \JsonSerializable
{
	/**
	 * The instant this request was judged at, read once from the schema's clock.
	 *
	 * Once, deliberately. Every field could read the clock itself, and under a `SystemClock` two
	 * of them would then get instants a few microseconds apart — harmless for a card expiry and
	 * not harmless for a rule that compares two time-relative fields to each other. One request
	 * gets one answer to "what time is it".
	 */
	public readonly Instant $evaluatedAt;

	/**
	 * The language every message in this result is written in, as the provider resolved it — `en`
	 * for a request asking for `en-AU` that only an English pack could answer.
	 *
	 * Null when nothing was worded: no language asked for, no provider to ask, or a provider with
	 * nothing in that language. Every message set is then empty, and every verdict is exactly what
	 * it would have been anyway.
	 */
	public readonly ?string $locale;

	/**
	 * The definition this was judged against, as it stood then.
	 *
	 * A copy, because a definition can still gain fields and rules, and an answer given before
	 * that must go on naming the definition it was given against. The copy costs nothing: a
	 * definition's fields and rules are immutable sets, so it shares them rather than duplicating
	 * them.
	 *
	 * Private because what a result has to say about its definition is which one it was, and that
	 * is the name and the fingerprint in the document. Handing out the copy would hand out a
	 * definition anyone could add a field to.
	 */
	private readonly Definition $definition;

	/**
	 * @param Definition $definition what the request was judged against, as the author wrote it —
	 *        not the per-request copy the rules changed
	 * @param string|null $locale the language the messages are in, or null when there are none
	 */
	public function __construct(Definition $definition, Instant $evaluatedAt, ?string $locale, ValidationResult ...$results)
	{
		$this->definition = clone $definition;
		$this->evaluatedAt = $evaluatedAt;
		$this->locale = $locale;

		parent::__construct(...$results);
	}

	/**
	 * One field's outcome, by name.
	 *
	 * Whatever shape that outcome takes: {@see ResolvedField} for a field holding one value, or
	 * something richer for one whose value has structure — {@see Field\Collection\Result} carries
	 * a verdict per item as well as the collection's own. Each says which field it belongs to, so
	 * this needs no knowledge of the shapes themselves.
	 */
	public function forField(string $name): ?FieldResult
	{
		foreach ($this->results as $result) {
			if ($result instanceof FieldResult && (string) $result->field->name === $name) {
				return $result;
			}
		}

		return null;
	}

	/**
	 * The resolution document.
	 *
	 * The definition is named rather than repeated. Each field is written as it stood for this
	 * request, which is all a UI needs; a consumer that also keeps the definition compares the
	 * fingerprint to know they belong together.
	 *
	 * A filtered result writes what it holds — `json_encode($result->getFailed())` is a document of
	 * the failing fields only.
	 *
	 * @return array{
	 *     '$schema': string,
	 *     definition: array{name: string, timeZone: string, fingerprint: string},
	 *     locale: string|null,
	 *     evaluatedAt: string,
	 *     status: string,
	 *     fields: list<FieldResult>,
	 * }
	 * @throws Unwritable if a result is not a field's, or a field has no form in a document
	 */
	public function jsonSerialize(): array
	{
		$fields = [];

		foreach ($this->results as $at => $result) {
			$fields[] = $result instanceof FieldResult
				? $result
				: throw Unwritable::value("#/fields/{$at}", get_debug_type($result));
		}

		return [
			'$schema' => Json\ResolutionVersion::CURRENT->value,
			'definition' => [
				'name' => (string) $this->definition->name,
				'timeZone' => $this->definition->timeZone->getId(),
				'fingerprint' => $this->definition->fingerprint(),
			],
			'locale' => $this->locale,
			'evaluatedAt' => Json\Encode::instant($this->evaluatedAt),
			'status' => Json\Encode::status($this->status),
			'fields' => $fields,
		];
	}
}
