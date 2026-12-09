<?php
declare(strict_types=1);

namespace Meraki\Schema\Field\Address;

use Meraki\Schema\Comparison\Equality;
use Meraki\Schema\Field\HasParts;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\Field\ParsedValue;
use Meraki\Schema\Field\Part as FieldPart;
use CommerceGuys\Addressing\Country\CountryRepository;

/**
 * One postal or street address, held whole.
 *
 * Six parts, and every one but the country is optional here. An address without a country is not
 * one of these: {@see Input} holds it, and the field reports it incomplete. *How much* of the rest
 * is required is the field's business — see {@see Precision} — not this object's.
 *
 * The names come from three places, and each earns its keep:
 *
 *  - `street` is one part holding a list of lines, which is what WHATWG's `street-address`
 *    autofill token describes: "a street address … can be multiple lines of text … should not
 *    include the city name, ZIP or postal code, or country name". A list rather than delimited
 *    text because nothing here normalises, so a delimited string would carry a separator whose
 *    spelling nobody agrees on — HTML submits CRLF, JSON sends LF, and {@see self::equals()} is
 *    exact.
 *  - `subdivision` is ISO 3166-2's word, and the codes it holds are ISO 3166-2's codes.
 *  - the rest follow Google's libaddressinput, because that is where the per-country rules come
 *    from.
 *
 * The addressee is not here. `organization`, `given_name` and `family_name` identify who is at
 * a place rather than the place, and an address is the place.
 *
 * Properties are camelCase and array keys are snake_case, which is the convention a form sends
 * and a database column uses. {@see Input::from()} and {@see self::toArray()} are the seam.
 *
 * Nothing is trimmed, collapsed or repaired. Unlike E.164 or the WHATWG email grammar there is
 * no standard normal form for an address line to normalise towards, so any rule would be a
 * presentation decision — the port's to make. The one thing canonicalised is a value drawn from
 * a registered list: the country and the subdivision, which have codes precisely so that two
 * spellings of one place become one.
 *
 * There is deliberately no `__toString()`, because the order and punctuation an address takes is
 * per-country (libaddressinput's business) and rendering is the UI's. {@see self::toArray()} is
 * how you get at the parts.
 */
final readonly class Value implements ParsedValue, HasParts
{
	/**
	 * Part names as they appear in submitted data, mapped to the property holding them.
	 *
	 * Its keys are {@see Part}'s cases' values, in the same order. {@see self::parts()} and
	 * {@see self::toArray()} both read it rather than repeating it.
	 *
	 * @var array<string, string>
	 */
	public const PARTS = [
		'street' => 'street',
		'dependent_locality' => 'dependentLocality',
		'locality' => 'locality',
		'subdivision' => 'subdivision',
		'postal_code' => 'postalCode',
		// `country` rather than `country_code`, because a code or a name may be submitted and
		// the constructor canonicalises it to the code this property holds.
		'country' => 'countryCode',
	];

	/**
	 * The lines below the locality, in the order they were written.
	 *
	 * Empty means the part was not submitted. A submitted empty list is refused, so a value that
	 * exists and holds `[]` can only mean "absent" — which is what lets a requiredness check ask
	 * one question instead of two.
	 *
	 * @var list<string>
	 */
	public array $street;

	/** A neighbourhood or townland, where a country uses one. */
	public ?string $dependentLocality;

	/** The place the post routes to: a city, town, suburb or post town. */
	public ?string $locality;

	/** The full ISO 3166-2 code — `AU-QLD`, not `QLD` — once canonicalised. */
	public ?string $subdivision;

	public ?string $postalCode;

	/** The ISO 3166-1 alpha-2 code, whichever spelling was given. */
	public string $countryCode;

	/**
	 * The parts, already read. A submitted record is read by {@see Input::from()}, which makes one
	 * of these only once there is a country; {@see self::of()} is the same thing with named
	 * arguments.
	 *
	 * Three things it refuses, and all three are about whether this is an address at all rather
	 * than whether it is an acceptable one. A constraint judges an address that could be read;
	 * these are the cases where there is nothing left to judge.
	 *
	 * - **A part that holds nothing.** `''` and `'   '` are not "no locality" — they were
	 *   provided, so the part is not missing; it simply cannot be read. Answering "absent" would
	 *   let whitespace satisfy a requiredness check, and answering "present" would let it satisfy
	 *   one too. A part with no value is left out.
	 * - **A country that names no country.** A postcode means nothing without one — `4700` is
	 *   Rockhampton in Australia and something else elsewhere — and the postcode pattern, the
	 *   subdivision list and the required set are all selected *by* the country.
	 * - **A street that is not a list of lines.**
	 *
	 * A subdivision the country does not have is kept as written, for `knownSubdivision` to
	 * report.
	 *
	 * @param string $country a code or a name, in any spelling ISO 3166-1 records
	 * @param list<string> $street empty when there is none
	 * @throws MalformedValue on any of the three refusals above
	 */
	public function __construct(
		string $country,
		array $street = [],
		?string $locality = null,
		?string $subdivision = null,
		?string $postalCode = null,
		?string $dependentLocality = null,
	) {
		$code = self::codeFor($country)
			?? throw MalformedValue::of(self::class, sprintf('"%s" is not a country ISO 3166-1 knows', $country));

		$this->countryCode = $code;
		$this->street = Input::linesIn($street);
		$this->locality = $locality === null ? null : Input::textIn('locality', $locality);
		$this->postalCode = $postalCode === null ? null : Input::textIn('postal_code', $postalCode);
		$this->dependentLocality = $dependentLocality === null ? null : Input::textIn('dependent_locality', $dependentLocality);
		$this->subdivision = $subdivision === null
			? null
			: self::resolveSubdivision($code, Input::textIn('subdivision', $subdivision));
	}

	/**
	 * The subdivision as ISO 3166-2 writes it, or the value verbatim where it cannot be checked.
	 */
	private static function resolveSubdivision(string $countryCode, string $subdivision): string
	{
		// A country with none on file constrains nothing, whatever its format says it uses.
		// Eight countries are in that position, and guessing at them would be worse.
		if (Requirements::subdivisionsIn($countryCode) === []) {
			return $subdivision;
		}

		// One resolver, shared with Requirements: two answers to "which subdivision is this"
		// would eventually disagree, and the port reads its options from the same place.
		//
		// Unresolvable is kept, whether or not the country requires one, and `knownSubdivision`
		// reports it. A bad state is a bad state, whichever country it is in.
		return Requirements::subdivisionCodeIn($countryCode, $subdivision) ?? $subdivision;
	}

	/**
	 * The readable way to write one by hand — a rule's bound, a test — with the parts named.
	 *
	 * @param list<string>|null $street
	 * @throws MalformedValue on the same three refusals the constructor makes
	 */
	public static function of(
		string $country,
		?array $street = null,
		?string $locality = null,
		?string $subdivision = null,
		?string $postalCode = null,
		?string $dependentLocality = null,
	): self {
		return new self($country, $street ?? [], $locality, $subdivision, $postalCode, $dependentLocality);
	}

	/**
	 * Exact on every part, because both sides are already canonical: the country is a code by
	 * the time it gets here, and so is the subdivision, whichever spelling was submitted.
	 *
	 * Street lines compare in order, because order is the only thing distinguishing
	 * "Level 3, 7 Cunningham St" from an address that is not that.
	 *
	 * What it does *not* do is decide that two differently-written street lines are the same
	 * place. That is an address-normalisation problem, it is locale-specific and genuinely hard,
	 * and guessing at it would silently merge two distinct addresses.
	 */
	public function equals(Equality $other): bool
	{
		return $other instanceof self
			&& $this->street === $other->street
			&& $this->dependentLocality === $other->dependentLocality
			&& $this->locality === $other->locality
			&& $this->subdivision === $other->subdivision
			&& $this->postalCode === $other->postalCode
			&& $this->countryCode === $other->countryCode;
	}

	/**
	 * The ISO 3166-1 code for a country written as an alpha-2 code, an alpha-3 code or a name.
	 *
	 * Public because the *field* needs the same answer when it checks an author's allow-list and
	 * when it answers `requirementsFor()`, and two implementations of "is this a country" would
	 * eventually disagree. That shared answer is the guarantee that a country a port may ask
	 * about is exactly a country this value will accept.
	 *
	 * Numeric-3 is deliberately absent. It is rare in addresses, and its leading zeros do not
	 * survive a JSON producer that sends `036` as a number.
	 */
	public static function codeFor(string $country): ?string
	{
		$candidate = strtoupper(trim($country));

		if ($candidate === '') {
			return null;
		}

		return self::countryIndex()[$candidate] ?? null;
	}

	/**
	 * Every spelling of every country, upper-cased, mapped to its alpha-2 code.
	 *
	 * Built once. Measured across the 256 territories CLDR knows: 254 carry an alpha-3 (`IC` and
	 * `EA` are exceptional reservations that have none) and no two share one, so the map is
	 * unambiguous.
	 *
	 * @return array<string, string>
	 */
	private static function countryIndex(): array
	{
		static $index = null;

		if ($index !== null) {
			return $index;
		}

		$index = [];

		foreach ((new CountryRepository())->getAll() as $code => $country) {
			$index[strtoupper($code)] = $code;

			$threeLetter = $country->getThreeLetterCode();

			if ($threeLetter !== null && $threeLetter !== '') {
				$index[strtoupper($threeLetter)] = $code;
			}

			$index[mb_strtoupper($country->getName())] = $code;
		}

		return $index;
	}

	/**
	 * The snake_cased form, every part present even when absent, so a consumer can rely on the
	 * shape rather than testing for keys.
	 *
	 * An absent street is `null` here rather than `[]`, so that what this emits is a record
	 * {@see Input::from()} accepts: a *submitted* empty list is refused, and a value that could
	 * not be read back from its own serialisation would break every persist-and-reload path.
	 * {@see self::parts()} keeps the raw list, because a scope asking whether a street is empty
	 * wants the property, not its wire form.
	 *
	 * @return array<string, string|list<string>|null>
	 */
	public function toArray(): array
	{
		$parts = [];

		foreach (self::PARTS as $key => $property) {
			$part = $this->{$property};
			$parts[$key] = $part === [] ? null : $part;
		}

		return $parts;
	}


	/**
	 * A part by the name submitted data uses — `postal_code`, not `postalCode`.
	 *
	 * Which is what the constraints address parts by, so a failure can say *which* part it was
	 * about in the same vocabulary the author wrote.
	 *
	 * @return string|list<string>|null
	 */
	public function partNamed(string $key): string|array|null
	{
		$property = self::PARTS[$key] ?? null;

		return $property === null ? null : $this->{$property};
	}

	/** @return class-string<Part> */
	public static function partType(): string
	{
		return Part::class;
	}

	/**
	 * The parts as they are held, for a scope to resolve against.
	 *
	 * Unlike {@see self::toArray()} an absent street stays `[]`, because that is what the
	 * property holds and a rule asking `isEmpty()` of that part should see the real value —
	 * {@see \Meraki\Schema\Rule\Condition\Emptiness} reads `[]` as empty.
	 *
	 * @return array<string, mixed>
	 */
	public function parts(): array
	{
		$parts = [];

		foreach (self::PARTS as $key => $property) {
			$parts[$key] = $this->{$property};
		}

		return $parts;
	}

	/**
	 * The two parts this canonicalises, resolved the way a submitted address would be.
	 *
	 * `country` and `subdivision` are stored as codes whichever spelling arrived — `AU` for
	 * `Australia`, `AU-QLD` for any of `QLD`, `qld`, `AU-QLD` or `Queensland`. A rule compares
	 * against what was *stored*, so an expectation written in a spelling the field happily
	 * accepts as input was false for every request there would ever be: accepted at authoring,
	 * silently dead, and indistinguishable from a condition that simply never held.
	 *
	 * Resolved here rather than by the comparison because a subdivision needs its country, and
	 * this value is the only thing that has one.
	 *
	 * Anything unresolvable is returned unchanged, so it still fails to match — reporting *why*
	 * belongs to `knownSubdivision` and `allowedCountries`, which say it better.
	 */
	public function canonicalPartValue(FieldPart $part, mixed $expected): mixed
	{
		if (!is_string($expected)) {
			return $expected;
		}

		return match ($part) {
			Part::Country => self::codeFor($expected) ?? $expected,
			Part::Subdivision => Requirements::subdivisionCodeIn($this->countryCode, $expected) ?? $expected,
			default => $expected,
		};
	}
}
