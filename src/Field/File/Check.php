<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\File;

use Meraki\Schema\Field;

/**
 * What a file field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case MinSize = 'minSize';
	case MaxSize = 'maxSize';
	case AllowedTypes = 'allowedTypes';
	case DisallowedTypes = 'disallowedTypes';

	/** Each concerns the value as a whole: it has no parts. */
	public function part(): null
	{
		return null;
	}
}
