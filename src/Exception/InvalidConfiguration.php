<?php
declare(strict_types=1);

namespace Meraki\Schema\Exception;

use Meraki\Schema\Exception;
use Meraki\Schema\Field\Part;
use InvalidArgumentException;

/**
 * A field configured in a way it could not hold.
 *
 * Raised by a wither, at the line that called it, before the schema is ever validated against
 * anything. That is deliberate and it is the same argument as {@see InvalidRule}'s: a field whose
 * limits contradict each other does not fail loudly on a request, it accepts nothing or rejects
 * nothing, and either looks exactly like a form nobody filled in correctly.
 *
 * Almost every one of these is a *coherence* failure rather than a type failure — a minimum past
 * its own maximum, a step finer than the precision it steps through, a bound in a currency the
 * field does not take. PHP's type system cannot state those, so they are stated here.
 *
 * The first four are shared: they take the noun the field uses for what it measures — "length",
 * "file size", "count" — so a Text and a Collection refuse the same mistake in the same words.
 */
final class InvalidConfiguration extends InvalidArgumentException implements Exception
{
	// ── the shape every measured field has ──────────────────────────────────

	public static function minimumIsNegative(string $what): self
	{
		return new self("A minimum {$what} cannot be negative.");
	}

	public static function maximumIsNegative(string $what): self
	{
		return new self("A maximum {$what} cannot be negative.");
	}

	public static function minimumExceedsMaximum(string $what): self
	{
		return new self("A minimum {$what} cannot exceed the maximum.");
	}

	public static function maximumIsBelowMinimum(string $what): self
	{
		return new self("A maximum {$what} cannot be less than the minimum.");
	}

	// ── a limit that could not do its job ───────────────────────────────────
	//
	// A limit that rejects nothing is not harmless: it reads as a rule and is not one, so the
	// field looks guarded to the next person to open the file. Each of these names the thing the
	// author probably wanted instead.

	public static function minimumCountWouldRejectNothing(): self
	{
		return new self(
			'A minimum count below one cannot reject anything; use makeOptional() to allow an empty collection.',
		);
	}

	public static function maximumCountWouldAcceptNothing(): self
	{
		return new self('A maximum count of zero would accept nothing; make the field optional instead.');
	}

	public static function maximumLengthWouldAcceptNothing(): self
	{
		return new self('A maximum length must be at least one character.');
	}

	public static function minimumLengthIsBelowWhatIsWellFormed(int $shortest): self
	{
		return new self(sprintf(
			'A minimum length below %d cannot reject anything: no shorter address is well-formed.',
			$shortest,
		));
	}

	public static function maximumLengthIsAboveWhatCanBeDelivered(int $longest): self
	{
		return new self(sprintf(
			'A maximum length above %d would accept addresses that cannot be delivered.',
			$longest,
		));
	}

	/**
	 * Configuration narrows what a field accepts; it cannot widen it. A password field's floor is
	 * the one thing an author may not lower.
	 */
	public static function minimumLengthIsBelowTheBaseline(int $given, int $baseline): self
	{
		return new self(sprintf(
			'A minimum length of %d is below the baseline of %d characters, which is the floor '
			. 'in NIST SP 800-63B. Configuration narrows what a field accepts; it cannot widen it.',
			$given,
			$baseline,
		));
	}

	public static function minimumLengthWouldRejectNothing(): self
	{
		return new self(
			'A minimum length of zero cannot reject anything; use makeOptional() to allow the field to be left out.',
		);
	}

	// ── password composition ────────────────────────────────────────────────

	public static function characterCountIsNegative(string $property): self
	{
		return new self("A character count cannot be negative ({$property}).");
	}

	public static function compositionDemandsMoreThanTheMaximumLength(int $demanded, int $maxLength): self
	{
		return new self(sprintf(
			'Composition rules demand at least %d characters, which a maximum length of %d cannot hold.',
			$demanded,
			$maxLength,
		));
	}

	/**
	 * A step of zero or less is not a smaller step; it is a field nothing can satisfy, or a
	 * check that silently does not run. Refused where it is written, like every other bound
	 * that could never hold.
	 */
	public static function stepIsNotPositive(string $step): self
	{
		return new self(sprintf(
			'A step must be greater than zero; "%s" is not. Omit it, or call clearStep(), to '
				. 'accept any value.',
			$step,
		));
	}

	// ── lists of accepted things ────────────────────────────────────────────

	/**
	 * @param string $what the noun the field uses: "scheme", "media type", "domain"
	 */
	public static function listMemberIsEmpty(string $what): self
	{
		return new self("A {$what} cannot be empty.");
	}

	public static function regionIsNotSupported(string $country): self
	{
		return new self("Country '{$country}' is not a supported region.");
	}

	public static function uuidVersionDoesNotExist(int $version): self
	{
		return new self(sprintf(
			'There is no UUID version %d. Versions run 1 to 8, with 0 for the nil UUID and -1 for the max.',
			$version,
		));
	}

	// ── money ───────────────────────────────────────────────────────────────
	//
	// Money's limits are per currency, so each of these names one: a field that takes AUD and JPY
	// holds two minimums, two maximums and two scales, and a message that did not say which would
	// send the author to the wrong line.

	public static function minimumAmountExceedsMaximum(string $amount, string $currency): self
	{
		return new self("A minimum of {$amount} {$currency} cannot exceed its maximum.");
	}

	public static function maximumAmountIsBelowMinimum(string $amount, string $currency): self
	{
		return new self("A maximum of {$amount} {$currency} cannot be less than its minimum.");
	}

	public static function currencyIsNotAllowed(string $currency): self
	{
		return new self(
			"'{$currency}' is not one of this field's currencies; allow it before giving it a bound.",
		);
	}

	public static function amountIsNotANumber(string $amount): self
	{
		return new self("'{$amount}' is not a number.");
	}

	public static function amountHasMoreDecimalsThanTheCurrencyTakes(
		string $amount,
		string $currency,
		int $scale,
	): self {
		return new self(sprintf(
			'%s cannot be held in %s, which this field takes to %d decimal place(s).',
			$amount,
			$currency,
			$scale,
		));
	}

	public static function currencyCodeIsNotAString(string $given): self
	{
		return new self("A currency code must be a string, {$given} given.");
	}

	public static function currencyCodeIsNotThreeLetters(string $currency): self
	{
		return new self("'{$currency}' is not an ISO 4217 currency code; three letters were expected.");
	}

	public static function currencyIsNotKnown(string $currency): self
	{
		return new self("'{$currency}' is not a known ISO 4217 currency.");
	}

	public static function currencyScaleIsNotAWholeNumber(string $currency, string $given): self
	{
		return new self("{$currency}'s scale must be a whole number of decimal places, {$given} given.");
	}

	public static function currencyScaleIsNegative(string $currency, int $places): self
	{
		return new self(sprintf('%s cannot have %d decimal places.', $currency, $places));
	}

	// ── numbers ─────────────────────────────────────────────────────────────

	public static function scaleIsNegative(): self
	{
		return new self('A scale cannot be negative: it is a count of decimal places.');
	}

	public static function precisionIsBelowOneDigit(): self
	{
		return new self('Precision must be at least one significant digit.');
	}

	// ── steps through time ──────────────────────────────────────────────────
	//
	// A step finer than the precision it steps through can never land on a value the field holds,
	// so every submission would fail the step check with nothing an author could type to satisfy it.

	public static function stepIsFinerThanMinutePrecision(): self
	{
		return new self('Cannot step in seconds or nanoseconds when precision is in minutes.');
	}

	public static function stepIsFinerThanSecondPrecision(): self
	{
		return new self('Cannot step in nanoseconds when precision is in seconds.');
	}

	// ── collection templates ────────────────────────────────────────────────

	public static function templateIsEmpty(): self
	{
		return new self('A collection needs at least one field in its template.');
	}

	public static function templateAlreadyHasAField(string $name): self
	{
		return new self("The template already has a field named '{$name}'.");
	}

	/**
	 * @param list<string> $template
	 */
	public static function templateHasNoSuchField(string $collection, string $name, array $template): self
	{
		$has = implode(', ', $template);

		return new self("The collection '{$collection}' has no field '{$name}' in its template. It has: {$has}.");
	}

	public static function templateFieldResolvesToMoreThanOneValue(string $field, string $got): self
	{
		return new self(sprintf(
			'"%s" cannot be a collection template field: it resolves to %s rather than one value.',
			$field,
			$got,
		));
	}

	public static function templateFieldValidatesToMoreThanOneValue(string $field, string $got): self
	{
		return new self(sprintf(
			'"%s" cannot be a collection template field: it validates to %s rather than one value.',
			$field,
			$got,
		));
	}

	// ── enums ───────────────────────────────────────────────────────────────

	public static function enumHasNoCases(): self
	{
		return new self('An enum with no cases accepts nothing, so there is nothing it could be for.');
	}

	public static function enumCaseIsNotAString(string $given): self
	{
		return new self(sprintf(
			'An enum case must be a string, and %s is not. A form submits "2" rather than 2, '
			. 'so a non-string case could never match one. Use Boolean for yes-or-no, Number '
			. 'with a step for a regular sequence, or strings for anything else.',
			$given,
		));
	}

	/**
	 * A select's placeholder option submits the empty string, so a case spelled that way would be
	 * chosen by everybody who chose nothing.
	 */
	public static function enumCaseIsAnEmptyString(): self
	{
		return new self(
			'An empty string cannot be a case: it is what a form submits when nothing was chosen.',
		);
	}

	// ── the rest ────────────────────────────────────────────────────────────

	public static function patternIsNotAValidRegex(string $pattern): self
	{
		return new self(sprintf(
			'mustMatch() was given %s, which is not a valid pattern. It takes a PCRE with its '
			. 'delimiters — "/^INV-/" rather than "^INV-".',
			var_export($pattern, true),
		));
	}

	/**
	 * @param list<string> $allowed
	 */
	public static function countryIsNotAllowedHere(string $country, array $allowed): self
	{
		return new self(sprintf(
			"Country '%s' is not one this field accepts. It allows: %s.",
			$country,
			implode(', ', $allowed),
		));
	}

	/**
	 * @param list<string> $spellings the two ways it was written, in the order they were given
	 */
	public static function countryAskedForTwice(string $code, array $spellings): self
	{
		return new self(sprintf(
			"Country '%s' was asked about twice, as '%s'. Ask once per country.",
			$code,
			implode("' and '", $spellings),
		));
	}

	public static function requirementsNeedACountry(): self
	{
		return new self(
			'This field accepts any country, so there is no set of rules to return. '
			. 'Name the countries you want the rules for.'
		);
	}

	// ── how present a part is ───────────────────────────────────────────────

	/**
	 * An essential part is the one everything else about the value is judged against, so it is
	 * always required.
	 */
	public static function partIsEssential(string $part, string $value): self
	{
		return new self(
			"'{$part}' is essential to {$value}, so it is always required and how present it is "
			. 'cannot be changed.',
		);
	}

	/**
	 * @param class-string<Part> $partType
	 */
	public static function partBelongsToAnotherValue(Part $part, string $partType): self
	{
		return self::partIsNotNamedBy($part::class . '::' . $part->name, $partType);
	}

	/**
	 * @param class-string<Part> $partType
	 */
	public static function partIsNotNamedBy(string $part, string $partType): self
	{
		return new self(sprintf(
			"'%s' is not one of the parts %s names. It names: %s.",
			$part,
			$partType,
			implode(', ', $partType::names()),
		));
	}

	public static function partTypeIsNotAPart(string $given): self
	{
		return new self(
			"{$given} does not name the parts of a value. Pass the enum a value names its parts "
			. 'with, such as Address\\Part::class.',
		);
	}

	public static function presenceIsNotAPresence(string $part, string $given): self
	{
		return new self(
			"'{$part}' was given {$given} where a Presence belongs: Presence::Required, "
			. 'Presence::Optional or Presence::Ignored.',
		);
	}

	// ── time zones ──────────────────────────────────────────────────────────

	/**
	 * A zone is a region from the time zone database, spelled as the database spells it. An offset
	 * is right for half the year where daylight saving applies, and a misspelling PHP forgives is
	 * one another language reading the same document might not.
	 */
	public static function timeZoneIsNotARegion(string $given, ?string $spelled): self
	{
		if ($spelled !== null) {
			return new self("'{$given}' is spelled '{$spelled}' in the time zone database; write it that way.");
		}

		return new self(
			"'{$given}' is not a time zone region. Name one from the time zone database, such as "
			. "'Australia/Sydney' or 'UTC'.",
		);
	}

	// ── slots ───────────────────────────────────────────────────────────────

	public static function sourceIdIsNotUsable(string $id): self
	{
		return new self(
			"'{$id}' cannot name a slot source: use letters, digits, '_' and '-', not starting with a "
			. 'digit. A port writes it into a document and a URL, so it has the shape of a field name.',
		);
	}

	/**
	 * Two sources answering to one id would leave a document naming either, depending on which a
	 * reader happened to keep.
	 */
	public static function sourceIdIsUsedTwice(string $id): self
	{
		return new self(
			"Two slot sources are called '{$id}'. A document names a source by its id, so each needs "
			. 'its own.',
		);
	}

	/**
	 * Every value one field holds is the same type of slot, and a source of another type would
	 * change that underneath the values already submitted against the field.
	 */
	public static function sourceOffersAnotherTypeOfSlot(
		string $field,
		string $holds,
		string $source,
		string $offers,
	): self {
		return new self(
			"'{$field}' holds {$holds} slots, and source '{$source}' offers {$offers} ones. A field "
			. 'holds one type of slot; use a source that offers the same type, or another field.',
		);
	}
}
