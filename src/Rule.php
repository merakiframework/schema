<?php
declare(strict_types=1);

namespace Meraki\Schema;

use Meraki\Schema\Rule\AppliedOutcome;
use Meraki\Schema\Rule\ConditionGroup;
use Meraki\Schema\Rule\Outcome;

class Rule implements \JsonSerializable
{
	public function __construct(
		public readonly ConditionGroup $condition,

		/** @var list<Outcome> what happens when the condition holds */
		public readonly array $outcomes,

		/**  @var list<Outcome> What happens when it does not */
		public readonly array $else = [],
	) {
	}

	/**
	 * Decide which branch fires, and report the outcomes (then or else) for it.
	 *
	 * @param array<string, mixed> $data what was submitted, under each field's name
	 * @return list<AppliedOutcome>
	 */
	public function evaluate(Field\Set $fields, array $data): array
	{
		$matched = $this->condition->matches($data, $fields);

		return array_map(
			fn(Outcome $outcome): AppliedOutcome => new AppliedOutcome($this, $outcome, $matched),
			array_values($matched ? $this->outcomes : $this->else),
		);
	}

	/**
	 * `else` is left out when there is none, which is most rules.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array
	{
		$document = ['when' => $this->condition, 'then' => array_values($this->outcomes)];

		if ($this->else !== []) {
			$document['else'] = array_values($this->else);
		}

		return $document;
	}
}
