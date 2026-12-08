<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\CreditCard;

use Meraki\Schema\Field;

/**
 * A card's four parts, as a card form asks for them.
 */
enum Part: string implements Field\Part
{
	use Field\NamesParts;

	case Number = 'number';
	case Expiry = 'expiry';
	case Name = 'name';
	case SecurityCode = 'security_code';

	public function isList(): bool
	{
		return false;
	}
}
