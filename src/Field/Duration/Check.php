<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Duration;

use Meraki\Schema\Field;

/**
 * What a duration field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case MinValue = 'minValue';
	case MaxValue = 'maxValue';
	case Step = 'step';

	/** Each concerns the value as a whole: it has no parts. */
	public function part(): null
	{
		return null;
	}
}
