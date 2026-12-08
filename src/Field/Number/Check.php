<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Number;

use Meraki\Schema\Field;

/**
 * What a number field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case MinValue = 'minValue';
	case MaxValue = 'maxValue';
	case Step = 'step';
	case Scale = 'scale';
	case MaxPrecision = 'maxPrecision';

	/** Each concerns the value as a whole: it has no parts. */
	public function part(): null
	{
		return null;
	}
}
