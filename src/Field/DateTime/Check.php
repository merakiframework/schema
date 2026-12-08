<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\DateTime;

use Meraki\Schema\Field;

/**
 * What a date and time field checks, by the code a verdict is reported under.
 *
 * @see Field\Check for why a check is an enum rather than a string
 */
enum Check: string implements Field\Check
{
	case From = 'from';
	case After = 'after';
	case Until = 'until';
	case Through = 'through';
	case Interval = 'interval';
	case Precision = 'precision';

	/** Each concerns the value as a whole: it has no parts. */
	public function part(): null
	{
		return null;
	}
}
