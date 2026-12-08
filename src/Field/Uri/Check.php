<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Uri;

use Meraki\Schema\Field;

/**
 * What a URI field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case MinLength = 'minLength';
	case MaxLength = 'maxLength';
	case AllowedSchemes = 'allowedSchemes';

	/** Each concerns the value as a whole: it has no parts. */
	public function part(): null
	{
		return null;
	}
}
