<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * How present one part of a value is: the three words a field has, said of a part.
 *
 * - **Required**: the part must be given, and is judged.
 * - **Optional**: the part may be given, and is judged if it is.
 * - **Ignored**: the part is not wanted. Anything sent in it is thrown away before the value is
 *   read, so it is judged on nothing, even when it could not have been read.
 *
 * The case's value is how a document writes it, and what a resolution reports for each part.
 *
 * @see docs/REQUIRED-OPTIONAL-IGNORED.md
 */
enum Presence: string
{
	case Required = 'required';
	case Optional = 'optional';
	case Ignored = 'ignored';
}
