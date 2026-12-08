<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Password;

use Meraki\Schema\Field;

/**
 * What a password field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case MinLength = 'minLength';
	case MaxLength = 'maxLength';
	case MinStrength = 'minStrength';
	case MinUppercaseChars = 'minUppercaseChars';
	case MinLowercaseChars = 'minLowercaseChars';
	case MinDigits = 'minDigits';
	case MinSymbols = 'minSymbols';

	/** Each concerns the value as a whole: it has no parts. */
	public function part(): null
	{
		return null;
	}
}
