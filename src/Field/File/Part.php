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
}
