<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * Why a field had no usable value.
 *
 * Different problems that used to be one verdict. Each makes the shape fail and stops every
 * constraint from running, but they are not the same thing and a form cannot say the same
 * sentence about them: one wants "this is required", another "this is not a valid duration", another
 * "enter an amount", and the last two "that file is too large" and "the upload did not finish".
 *
 * Telling them apart used to mean reading `$given === null` at the call site — the
 * disentangling-by-hand that splitting `type` off from the constraints was supposed to end. It
 * was also not quite right, because a submitter can send a literal null, which is a value that
 * happens to be nothing rather than an absence.
 */
enum ShapeProblem
{
	/**
	 * Nothing was submitted, no default stood in, and the field required one.
	 *
	 * Note what this is not: a field that is *optional* and got nothing is skipped, not missing —
	 * there is no problem to name.
	 */
	case Missing;

	/**
	 * Something was submitted and could not be read as this field's kind of thing.
	 *
	 * Including a submitted `null`, which is why this is not derivable from the given value: the
	 * field was handed something, and that something was unusable.
	 */
	case Unreadable;

	/**
	 * A value made of parts arrived without a part it cannot be without: money with no amount, a
	 * card with no number, a phone number with no country.
	 *
	 * Half a value is not a value, so no constraint is asked about it. The parts that did not
	 * arrive are named, so a form can mark each box — see
	 * {@see ShapeValidationResult::$missingParts}. Like the problems around it, it fails an
	 * optional field too: something was sent.
	 *
	 * A part that arrived and could not be read is not missing; that is {@see self::Unreadable}.
	 */
	case Incomplete;

	/**
	 * Something was sent that was too large to be received, so nothing of it arrived.
	 *
	 * Only whatever read the request can know this, so it says so with {@see Unreceived}.
	 */
	case Oversized;

	/**
	 * Something started to arrive and stopped partway: an upload cut off.
	 *
	 * Only whatever read the request can know this, so it says so with {@see Unreceived}.
	 */
	case Interrupted;
}
