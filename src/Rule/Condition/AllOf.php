<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule\Condition;

use Meraki\Schema\Field;
use Meraki\Schema\Json;
use Meraki\Schema\Rule\Condition;
use Meraki\Schema\Rule\ConditionGroup;

final readonly class AllOf implements ConditionGroup
{
	/** @var list<Condition> */
	private array $conditions;

	public function __construct(Condition ...$conditions)
	{
		$this->conditions = $conditions;
	}

	public function matches(array $data, Field\Set $fields): bool
	{
		// An empty group should not fire a rule (matches AnyOf's behaviour),
		// rather than being vacuously true and always matching.
		if ($this->conditions === []) {
			return false;
		}

		foreach ($this->conditions as $condition) {
			if (!$condition->matches($data, $fields)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @return list<Condition>
	 */
	public function conditions(): array
	{
		return $this->conditions;
	}

	public function getScopes(): array
	{
		$scopes = [];
		foreach ($this->conditions as $condition) {
			$scopes = array_merge($scopes, $condition->getScopes());
		}
		return $scopes;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array
	{
		return ['type' => Json\Types::ofCondition($this), 'conditions' => $this->conditions];
	}
}
