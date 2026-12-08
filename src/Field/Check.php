<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use BackedEnum;

/**
 * Something a field checks, named by the code a verdict is reported under.
 *
 * Each field declares its own as a string-backed enum — `Text\Check::MinLength` — and the case's
 * value is the name a language pack writes a message under and a resolution document carries:
 * `minLength`. An interface extending {@see \BackedEnum} is one only an enum can implement, so a
 * check is a case of a closed list rather than a string somebody typed where it was used; code
 * naming one gets completion, and a misspelling does not compile.
 *
 * One enum per field rather than one shared list, deliberately. `Text\Check::MinLength` and
 * `Password\Check::MinLength` share a wire name, so one sentence in a pack can serve both, and are
 * different checks, so nothing outside a field depends on another field's vocabulary — which is
 * what lets a field live in a package of its own.
 *
 * ### The part is fixed per check
 *
 * {@see self::part()} names the part of a structured value the check concerns, or `null` when it
 * concerns the value as a whole. It belongs to the check rather than to each place one is built,
 * so it is known before anything has been validated and cannot disagree between two of them. A
 * check about two parts is two checks.
 */
interface Check extends BackedEnum
{
	/**
	 * The part this check concerns, or `null` when it is about the value as a whole.
	 */
	public function part(): ?Part;
}
