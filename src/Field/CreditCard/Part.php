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

	/**
	 * The number and the expiry, which are what a processor charges. The name and the security
	 * code are the field's to ask for or not, since plenty of flows ask for neither.
	 */
	public function isEssential(): bool
	{
		return $this === self::Number || $this === self::Expiry;
	}

	/**
	 * The expiry, as an {@see Expiry}; the rest is text, which has no order.
	 */
	public function orderedAs(): ?string
	{
		return $this === self::Expiry ? Expiry::class : null;
	}
}
