<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Address;

use Meraki\Schema\Field;

/**
 * An address's six parts, in the order an address is written.
 */
enum Part: string implements Field\Part
{
	use Field\NamesParts;

	case Street = 'street';
	case DependentLocality = 'dependent_locality';
	case Locality = 'locality';
	case Subdivision = 'subdivision';
	case PostalCode = 'postal_code';
	case Country = 'country';

	/**
	 * The street is up to three lines, and nothing here joins them into delimited text: the
	 * separator would have to be CRLF or LF, and HTML and JSON disagree.
	 */
	public function isList(): bool
	{
		return $this === self::Street;
	}

	/**
	 * The country, and only the country: the format every other part is read against is the
	 * country's.
	 */
	public function isEssential(): bool
	{
		return $this === self::Country;
	}

	/**
	 * None: every part of an address is text, or a list of it, and neither has an order here.
	 */
	public function orderedAs(): ?string
	{
		return null;
	}
}
