<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Uuid;

use Meraki\Schema\Field;

/**
 * What a UUID field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case AllowedVersions = 'allowedVersions';

	/** Each concerns the value as a whole: it has no parts. */
	public function part(): null
	{
		return null;
	}
}
