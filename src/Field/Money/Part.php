<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Money;

use Meraki\Schema\Field;

/**
 * An amount's two parts: which currency, and how much of it.
 */
enum Part: string implements Field\Part
{
	use Field\NamesParts;

	case Currency = 'currency';
	case Amount = 'amount';

	public function isList(): bool
	{
		return false;
	}
}
