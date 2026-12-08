<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\PhoneNumber;

use Meraki\Schema\Field;

/**
 * A phone number's two parts: the number as dialled, and the country it is dialled in.
 */
enum Part: string implements Field\Part
{
	use Field\NamesParts;

	case Number = 'number';
	case Country = 'country';

	public function isList(): bool
	{
		return false;
	}

	/**
	 * Both: a number is read against the country it is dialled in, and a country alone is not a
	 * number.
	 */
	public function isEssential(): bool
	{
		return true;
	}

	/**
	 * None: a phone number and a country are not ranked.
	 */
	public function orderedAs(): ?string
	{
		return null;
	}
}
