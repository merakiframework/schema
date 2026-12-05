<?php
declare(strict_types=1);

namespace Meraki\Schema\Exception;

use Meraki\Schema\Exception;
use LogicException;

/**
 * Something a schema holds that the document format has no way to say.
 *
 * Raised while writing, so the author finds out where the schema is built rather than a reader in
 * another language finding out later — a document that no reader can rebuild is worse than none.
 */
final class Unwritable extends LogicException implements Exception
{
	/**
	 * The format describes the field types this library ships and no others, so every reader knows
	 * every type it can meet.
	 */
	public static function fieldType(string $class): self
	{
		return new self(
			"{$class} has no form in the document: the format describes the field types this library "
			. 'ships, so that a reader in any language can rebuild every one it meets.',
		);
	}

	public static function condition(string $class): self
	{
		return new self(
			"{$class} has no form in the document: the format describes the conditions this library "
			. 'ships, and no others.',
		);
	}

	public static function value(string $at, string $type): self
	{
		return new self("{$at} holds {$type}, which has no form in the document.");
	}
}
