<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\File;

use Meraki\Schema\Field;

/**
 * An upload's three parts, as a browser describes the file it sent.
 */
enum Part: string implements Field\Part
{
	use Field\NamesParts;

	case Name = 'name';
	case Type = 'type';
	case Size = 'size';

	public function isList(): bool
	{
		return false;
	}

	/**
	 * All three: they are what a port reports about a file that arrived, not what somebody chose
	 * to type.
	 */
	public function isEssential(): bool
	{
		return true;
	}

	/**
	 * The size, as a {@see Size}; a name and a type are text, which has no order.
	 */
	public function orderedAs(): ?string
	{
		return $this === self::Size ? Size::class : null;
	}
}
