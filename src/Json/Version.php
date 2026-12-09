<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

/**
 * Which edition of the document format a document is written to, named by the JSON Schema that
 * defines it.
 *
 * A document says so in its `$schema` key, which is also the key editors look for to validate and
 * complete a JSON file — so the version and the definition are one thing rather than two that
 * could disagree. The definition lives in its own repository, merakiframework/schema-spec,
 * because every implementation of this library reads the same documents and none of them owns
 * the format.
 *
 * A reader refuses a version it does not know rather than reading it on a best guess. It knows
 * each edition by its name, and by any name the edition was published under before.
 */
enum Version: string
{
	case V1 = 'https://raw.githubusercontent.com/merakiframework/schema-spec/main/definition-v1.json';

	/** The edition this library writes. */
	public const self CURRENT = self::V1;

	/**
	 * Names an edition was published under before its own. The definition format was v1.json
	 * until there was more than one format to tell apart; schema-spec keeps that file as an alias
	 * of definition-v1.json, and every document written before the rename names it.
	 */
	private const FIRST_NAMES = [
		'https://raw.githubusercontent.com/merakiframework/schema-spec/main/v1.json' => self::V1,
	];

	/** The edition a document's `$schema` names, under its own name or an earlier one. */
	public static function named(string $schema): ?self
	{
		return self::tryFrom($schema) ?? self::FIRST_NAMES[$schema] ?? null;
	}
}
