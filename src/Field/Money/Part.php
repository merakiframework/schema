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

	/**
	 * Both: an amount means nothing without its currency, and a currency alone is not an amount.
	 */
	public function isEssential(): bool
	{
		return true;
	}

	/**
	 * The amount, as an {@see Amount}; a currency is a code, which has no order.
	 */
	public function orderedAs(): ?string
	{
		return $this === self::Amount ? Amount::class : null;
	}
}
