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
 * A reader refuses a version it does not list here rather than reading it on a best guess.
 */
enum Version: string
{
	case V1 = 'https://raw.githubusercontent.com/merakiframework/schema-spec/main/v1.json';

	/** The edition this library writes. */
	public const self CURRENT = self::V1;
}
