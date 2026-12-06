<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

/**
 * Which edition of the resolution format a document is written to, named by the JSON Schema that
 * defines it — as {@see Version} names the definition format's.
 *
 * Two enums because they are two formats, versioned apart. A definition is what an author wrote
 * and is stored for years; a resolution is what one request came to and is read by a UI within
 * seconds. Either can change without the other, and a reader of definitions must never mistake a
 * resolution's `$schema` for an edition it reads.
 *
 * Nothing in this library reads a resolution back. It is written for UIs, which never validate.
 */
enum ResolutionVersion: string
{
	case V1 = 'https://raw.githubusercontent.com/merakiframework/schema-spec/main/resolution-v1.json';

	/** The edition this library writes. */
	public const self CURRENT = self::V1;
}
