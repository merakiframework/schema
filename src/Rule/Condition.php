<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule;

use Meraki\Schema\Field;
use Meraki\Schema\Scope;

interface Condition extends \JsonSerializable
{
	/**
	 * The condition as a document writes it, under the name {@see \Meraki\Schema\Json\Types}
	 * gives it.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array;

	/**
	 * @param array<string, mixed> $data what was submitted, under each field's name
	 */
	public function matches(array $data, Field\Set $fields): bool;

	/**
	 * @return list<Scope>
	 */
	public function getScopes(): array;
}
