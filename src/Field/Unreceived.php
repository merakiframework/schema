<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

/**
 * Something the user sent that never arrived whole, handed over in place of a value.
 *
 * Whatever reads the request knows things this library cannot: that the server refused an upload
 * for its size, or that the connection dropped halfway through one. It has nothing to hand over
 * but it knows why, and neither "nothing" nor the scraps that did arrive says so. Nothing reads as
 * "this is required" moments after the user chose a file. The scraps are worse: a partial
 * upload's name, type and size look perfectly reasonable, so a file that is not there passes.
 *
 *     $upload = $_FILES['cv'];
 *
 *     $cv = match ($upload['error']) {
 *         UPLOAD_ERR_OK => (object) ['name' => $upload['name'], 'type' => $upload['type'], 'size' => $upload['size']],
 *         UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => Unreceived::oversized(),
 *         UPLOAD_ERR_PARTIAL => Unreceived::interrupted(),
 *         UPLOAD_ERR_NO_FILE => null,
 *         default => throw YourApp\UploadFailed::code($upload['error']), // the server's fault
 *     };
 *
 * Any field takes one, and fails its shape under {@see self::$problem} whether it is required or
 * not: the user did send something. The constraints are skipped, as they are for anything else
 * that cannot be read, and no default stands in. Nothing is written as `given`, because nothing
 * arrived.
 *
 * Only what the user can do something about. A server that cannot store uploads at all is not the
 * user's to fix, and telling them to try again would send them round in a circle — that is an
 * error for the application, not a verdict.
 */
final readonly class Unreceived
{
	private function __construct(
		/** Which way it failed to arrive: {@see ShapeProblem::Oversized} or {@see ShapeProblem::Interrupted}. */
		public ShapeProblem $problem,
	) {
	}

	/** Larger than what received the request would accept, so it was turned away whole. */
	public static function oversized(): self
	{
		return new self(ShapeProblem::Oversized);
	}

	/** It started to arrive and stopped: the connection dropped, or the user gave up. */
	public static function interrupted(): self
	{
		return new self(ShapeProblem::Interrupted);
	}
}
