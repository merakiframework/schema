<?php
declare(strict_types=1);

namespace Meraki\Schema\Json;

use Meraki\Schema\Exception\Unwritable;
use JsonException;
use stdClass;

/**
 * A document in RFC 8785 canonical form: the JSON Canonicalization Scheme.
 *
 * One spelling for one document, so that its hash means the same thing in every language. Three
 * things make two encoders disagree about the same data, and the RFC settles each:
 *
 * - **Key order.** Every object's keys are sorted by their UTF-16 code units — what JavaScript's
 *   default sort compares — which is not byte order and not code point order once characters
 *   outside the Basic Multilingual Plane appear.
 * - **Whitespace.** None.
 * - **Numbers.** As ECMAScript prints them: the shortest digits that read back as the same double,
 *   `1e+21` rather than PHP's `1.0e+21`, and no trailing `.0`. An integer past 2^53 is written as
 *   the double a JavaScript reader would hold, because that is all it can hold.
 *
 * Strings escape only what JSON requires — quotes, backslashes, control characters — and write
 * everything else, slashes and line separators included, as itself.
 *
 * Used for a definition's fingerprint. Any language with a JCS implementation reaches the same
 * bytes from the same document, which is the whole reason a fingerprint is worth having.
 *
 * @internal
 */
final class Canonical
{
	private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

	/** 2^53: past this, not every integer is a double. */
	private const int LARGEST_EXACT = 9_007_199_254_740_992;

	/**
	 * Anything `json_encode()` takes, written canonically.
	 *
	 * The value is written and read back first, so a `JsonSerializable` contributes exactly the
	 * document it writes and an empty object stays an object.
	 *
	 * @throws JsonException if the value has no JSON form
	 * @throws Unwritable if the value has no form in a document
	 */
	public static function of(mixed $value): string
	{
		return self::write(json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR));
	}

	/**
	 * @throws Unwritable
	 */
	private static function write(mixed $value): string
	{
		return match (true) {
			$value === null, is_bool($value), is_string($value) => json_encode($value, JSON_THROW_ON_ERROR | self::FLAGS),
			is_int($value) => abs($value) <= self::LARGEST_EXACT ? (string) $value : self::number((float) $value),
			is_float($value) => self::number($value),
			is_array($value) => '[' . implode(',', array_map(self::write(...), $value)) . ']',
			$value instanceof stdClass => self::object($value),
			default => throw Unwritable::value('a canonical document', get_debug_type($value)),
		};
	}

	/**
	 * @throws Unwritable
	 */
	private static function object(stdClass $object): string
	{
		$members = [];

		foreach (get_object_vars($object) as $key => $member) {
			$members[(string) $key] = $member;
		}

		$keys = array_keys($members);
		$order = array_map(self::utf16(...), $keys);
		array_multisort($order, SORT_STRING, $keys);

		$written = [];

		foreach ($keys as $key) {
			$written[] = self::write((string) $key) . ':' . self::write($members[$key]);
		}

		return '{' . implode(',', $written) . '}';
	}

	/**
	 * The key as big-endian UTF-16 code units, so comparing bytes compares units.
	 */
	private static function utf16(int|string $key): string
	{
		$units = '';

		foreach (preg_split('//u', (string) $key, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
			$point = self::codePoint($character);

			$units .= $point < 0x10000
				? pack('n', $point)
				: pack('n2', 0xD800 | (($point - 0x10000) >> 10), 0xDC00 | (($point - 0x10000) & 0x3FF));
		}

		return $units;
	}

	/**
	 * One UTF-8 character's code point, read off its bytes: the lead byte's low bits, then six
	 * from each continuation byte.
	 */
	private static function codePoint(string $character): int
	{
		$length = strlen($character);
		$point = ord($character[0]) & match ($length) {
			1 => 0x7F,
			2 => 0x1F,
			3 => 0x0F,
			default => 0x07,
		};

		for ($at = 1; $at < $length; $at++) {
			$point = ($point << 6) | (ord($character[$at]) & 0x3F);
		}

		return $point;
	}

	/**
	 * ECMAScript's Number::toString, for a finite double.
	 *
	 * The digits are the fewest that read back as the same double, found by asking for one more
	 * significant digit at a time — independent of `serialize_precision`, which an application is
	 * free to change. Where the decimal point goes is then the ECMAScript rule: plain digits while
	 * the exponent is below 21, a leading `0.` down to a millionth, and exponent form beyond.
	 */
	private static function number(float $number): string
	{
		if ($number === 0.0) {
			return '0';
		}

		if ($number < 0) {
			return '-' . self::number(-$number);
		}

		// Seventeen significant digits always read back exactly, so this stops by sixteen at most.
		$precision = 0;

		do {
			$scientific = sprintf("%.{$precision}e", $number);
		} while ((float) $scientific !== $number && ++$precision < 17);

		// The specification's names are k (how many digits) and n (where the decimal point falls
		// after the first n of them); the value is 0.digits × 10^n.
		[$mantissa, $exponent] = explode('e', $scientific);
		$digits = rtrim(str_replace('.', '', $mantissa), '0');
		$count = strlen($digits);
		$point = (int) $exponent + 1;
		$power = $point - 1;

		return match (true) {
			$count <= $point && $point <= 21 => $digits . str_repeat('0', $point - $count),
			0 < $point && $point <= 21 => substr($digits, 0, $point) . '.' . substr($digits, $point),
			-6 < $point && $point <= 0 => '0.' . str_repeat('0', -$point) . $digits,
			default => ($count === 1 ? $digits : substr($digits, 0, 1) . '.' . substr($digits, 1))
				. 'e' . ($power < 0 ? '-' : '+') . abs($power),
		};
	}
}
