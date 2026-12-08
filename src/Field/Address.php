<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\AtomicField;
use Meraki\Schema\Exception\InvalidConfiguration;
use Meraki\Schema\Field\Address\Precision;
use Meraki\Schema\Field\Address\Requirements;
use Meraki\Schema\Field\Address\Value;
use Meraki\Schema\Field\Part as FieldPart;
use Meraki\Schema\FieldName;
use Meraki\Schema\Rule\Matcher;
use Meraki\Schema\ValueScope;

/**
 * A postal or street address, held as one {@see Value} — the way {@see File} holds a
 * `File\Value`.
 *
 * Two dials, and they are independent:
 *
 * - {@see self::minPrecisionOf()} says how far down the address hierarchy the field demands.
 *   The floor filters the *country's* own required parts, so the field never invents a
 *   requirement — it only declines to inherit one. Because a shallower floor still accepts a
 *   deeper value, "an address or an area" is one field rather than a union.
 * - {@see self::mustBeVisitable()} says the address must name a place a person can attend,
 *   which rules out a post-office box. A content question about one part, not a depth one.
 *
 * They replaced a four-case `Type` enum borrowed from HL7 FHIR, where `postal | physical | both`
 * is descriptive metadata about an address someone already holds rather than a demand on a
 * submitter — which is why `Postal` had nothing to do at request time, and why no third case sat
 * comfortably beside the other two. Mailable, physical, both and either were four words for one
 * bit.
 *
 * What a country requires is read from its own published format, not guessed: 206 countries, of
 * which only 75 require a postcode and only 44 a subdivision, and 11 — Japan and Hong Kong among
 * them — do not require a locality. A check for a part the submitted country does not ask for
 * *skips*; it does not quietly pass.
 *
 * Everything country-driven is unanswerable until a country is submitted, and a field allows any
 * of them by default, so {@see self::requirementsFor()} is how a port asks in advance.
 *
 * ### How present each part is
 *
 * Each part is required, optional or ignored, and the country's format says which unless the
 * author does: a part it requires is required, a part it has a place for is optional, and a part
 * it has no place for is ignored. {@see self::makePartRequired()}, {@see self::makePartOptional()}
 * and {@see self::ignorePart()} say otherwise for every country, and a rule on the address's own
 * country says otherwise for one. The country itself is always required.
 *
 * An ignored part is thrown away before the address is read, so it is judged on nothing, even when
 * what was sent in it could not have been read. A part a country has no place for used to fail
 * instead, but a form that hides a box when the country changes still posts whatever was left in
 * it.
 *
 * @extends AtomicField<array<string, mixed>|Value|null>
 * @implements HasPartPresence<Address\Part>
 */
final readonly class Address extends AtomicField implements HasPartPresence
{
	/**
	 * Post-office boxes and bag services: mailable, but not places you can go. Anchored to the
	 * start of a line, with `/m` so every line of a street is tested rather than only the first
	 * — putting the box on the second line used to slip past. The rural forms require a number
	 * so a street genuinely named "Rrunway" or similar cannot trip them.
	 */
	private const PO_BOX_PATTERN = '/^\s*(?:p\.?\s*o\.?\s*box|post\s+office\s+box|g\.?p\.?o\.?\s*box|locked\s+bag|private\s+bag|(?:rsd|rmb|hc|rr)\s*\d)/im';

	/**
	 * Allowed countries as ISO 3166-1 alpha-2 codes, upper-cased. Empty means free-form: any
	 * country is accepted, and the submitted one's rules are applied.
	 *
	 * @var list<string>
	 */
	public array $allowedCountries;

	/**
	 * How much of the address hierarchy this field demands. **Street by default**: it preserves
	 * the behaviour a field had before the ladder existed, and it fails closed — a shallower
	 * default would quietly stop asking for things.
	 */
	public Precision $precision;

	/**
	 * Whether the street must name somewhere a person can attend. **False by default**: a PO box
	 * is a perfectly good billing address, so refusing one is the narrower claim and the author
	 * makes it.
	 */
	public bool $streetVisitable;

	/**
	 * What the author, and any rule, said about how present each part is. **Nothing by default**:
	 * a part not in it takes what the submitted country's format gives it.
	 *
	 * @var PartPresence<Address\Part>
	 */
	public PartPresence $partPresence;

	/**
	 * @param list<string> $allowedCountries
	 * @throws InvalidConfiguration if a country is not one ISO 3166-1 knows
	 */
	public function __construct(
		public FieldName $name,
		array $allowedCountries = [],
	) {
		parent::__construct();

		$this->precision = self::initially(Precision::Street);
		$this->streetVisitable = self::initially(false);
		$this->partPresence = self::initially(PartPresence::none(Address\Part::class));
		$this->allowedCountries = self::initially(self::supported([], $allowedCountries));

		// Last: every property it reads must already be set.
		$this->constraints = $this->defineConstraints();
	}

	/**
	 * Restricts the address to the given countries, named or coded — `'AU'`, `'au'`, `'AUS'` and
	 * `'Australia'` are the same country. Accumulates, like every other `allow*()`.
	 *
	 * Once one country is allowed, that country's rules become declarable up front. With
	 * several, they only settle once the submitted country says which of them it is —
	 * {@see self::requirementsFor()} is how to ask about each in the meantime.
	 *
	 * @throws InvalidConfiguration if a country is not one ISO 3166-1 knows
	 */
	public function allowCountries(string $country, string ...$countries): static
	{
		return $this->with(['allowedCountries' => self::supported($this->allowedCountries, [$country, ...$countries])]);
	}

	/**
	 * Accepts any country again. The submitted country's rules still apply; what stops is any
	 * rule being knowable before a request.
	 */
	public function clearAllowedCountries(): static
	{
		return $this->with(['allowedCountries' => []]);
	}

	/**
	 * Demands the address be specified at least this far down.
	 *
	 * A service area asks for {@see Precision::Locality}; a tax jurisdiction for
	 * {@see Precision::Subdivision}; "where are you based" for {@see Precision::Country}. Each
	 * still requires whatever that country asks for at or above the floor, so the rule stays the
	 * country's and the floor only decides how much of it to inherit.
	 */
	public function minPrecisionOf(Precision $precision): static
	{
		return $this->with(['precision' => $precision]);
	}

	/**
	 * Demands somewhere a person can physically attend, which rules out a post-office box.
	 *
	 * Independent of depth, so a field may ask for locality precision and still refuse a PO box
	 * if a street is given — a combination the old enum could not express.
	 */
	public function mustBeVisitable(): static
	{
		return $this->with(['streetVisitable' => true]);
	}

	/**
	 * Requires the part in every country, whether or not that country's format asks for it.
	 *
	 * @throws InvalidConfiguration if the part is the country, which is always required
	 */
	public function makePartRequired(Address\Part $part): static
	{
		return $this->withPresence($part, Presence::Required);
	}

	/**
	 * Accepts the part in every country, and judges it when it is given, whether or not that
	 * country's format has a place for it.
	 *
	 * The way to ask Australians for a local government area such as Lake Macquarie, which
	 * Australia's postal format has nowhere to put: `makePartOptional(Address\Part::DependentLocality)`,
	 * in a rule on the country when it is only Australians you are asking.
	 *
	 * @throws InvalidConfiguration if the part is the country, which is always required
	 */
	public function makePartOptional(Address\Part $part): static
	{
		return $this->withPresence($part, Presence::Optional);
	}

	/**
	 * Throws the part away in every country before the address is read, so it is judged on
	 * nothing.
	 *
	 * @throws InvalidConfiguration if the part is the country, which is always required
	 */
	public function ignorePart(Address\Part $part): static
	{
		return $this->withPresence($part, Presence::Ignored);
	}

	/**
	 * How present the part is: always required for the country; otherwise what the author or a
	 * rule said, and failing that what the country's format gives it, seen through the precision
	 * floor.
	 *
	 * Which country is the question. Pass a submitted address and it is that address's own; pass
	 * a country in any spelling this field accepts and it is that one; pass nothing and it is the
	 * one this field allows, when it allows exactly one. Null when it depends on a country nobody
	 * has given: a submitted address with none, or with one this field does not accept.
	 *
	 * ```php
	 * $address->presenceOf(Address\Part::PostalCode, 'AU');       // Presence::Required
	 * $address->presenceOf(Address\Part::DependentLocality, 'AU'); // Presence::Ignored
	 * ```
	 *
	 * @param Address\Part $part
	 * @param Value|string|null $value a submitted address, or a country in any spelling
	 * @throws InvalidConfiguration if the part is not an address's, or if a country is given that
	 *         ISO 3166-1 does not know or this field does not accept
	 */
	public function presenceOf(FieldPart $part, ParsedValue|string|null $value = null): ?Presence
	{
		if (!$part instanceof Address\Part) {
			throw InvalidConfiguration::partBelongsToAnotherValue($part, Address\Part::class);
		}

		return $this->presenceIn($part, match (true) {
			is_string($value) => $this->allowedCodeFor($value),
			$value instanceof Value => $this->acceptedCountryOf($value->countryCode),
			default => count($this->allowedCountries) === 1 ? $this->allowedCountries[0] : null,
		});
	}

	/**
	 * What each of the given countries asks of an address, keyed by the spelling you asked with.
	 *
	 * The one way to read a country-driven bound. There is deliberately no `postalCodeRequired`
	 * property beside it: a fact with two accessors is a fact that can disagree with itself, and
	 * every one of these is unanswerable while more than one country is allowed.
	 *
	 * Spellings resolve through {@see Value::codeFor()}, the same resolver a submitted address
	 * goes through — so the countries you may *ask* about are exactly the countries this field
	 * will *accept*, and it refuses precisely the spellings that would make a value unreadable.
	 * The key is your own string and {@see Requirements::$country} is the canonical code, so one
	 * call also hands back the canonicalisation table a port would otherwise build itself.
	 *
	 * With no arguments it answers for every country the field allows.
	 *
	 * This is the country's format and nothing else. How present each part is on this field,
	 * which the author may have changed, is {@see self::presenceOf()}.
	 *
	 * @return array<string, Requirements>
	 * @throws InvalidConfiguration if a country is not one ISO 3166-1 knows, if it is outside
	 *         this field's allow-list, if the same country is asked about twice under any
	 *         spelling, or if no countries are given and the field allows any
	 */
	public function requirementsFor(string ...$countries): array
	{
		if ($countries === []) {
			if ($this->allowedCountries === []) {
				throw InvalidConfiguration::requirementsNeedACountry();
			}

			$countries = $this->allowedCountries;
		}

		$requirements = [];
		$asked = [];

		// Resolved in full before any is returned: a partial map invites a silent gap where a
		// lookup quietly missed, which is worse than losing the answers that did resolve.
		foreach ($countries as $spelling) {
			$code = Value::codeFor($spelling);

			if ($code === null) {
				throw InvalidConfiguration::regionIsNotSupported($spelling);
			}

			if ($this->allowedCountries !== [] && !in_array($code, $this->allowedCountries, true)) {
				throw InvalidConfiguration::countryIsNotAllowedHere($spelling, $this->allowedCountries);
			}

			// Both outcomes of asking twice hide the mistake. One spelling repeated collapses to
			// a single entry, so the result is quietly shorter than the question. Two spellings
			// of one country give two keys holding the same answer, so a caller looping over
			// them does the work twice with nothing to show that it has.
			if (isset($asked[$code])) {
				throw InvalidConfiguration::countryAskedForTwice($code, [$asked[$code], $spelling]);
			}

			$asked[$code] = $spelling;
			$requirements[$spelling] = Requirements::forCountry($code, $this->precision);
		}

		return $requirements;
	}

	/**
	 * What a rule may ask about this field: an address is neither ranked nor read as one string;
	 * its parts are, through PartScope.
	 *
	 * @see \Meraki\Schema\Rule\Matcher for the four sets and why a field declares one
	 */
	public function when(): Matcher\Basic
	{
		return new Matcher\Basic(ValueScope::of($this->name));
	}

	/**
	 * Turns what was submitted into a {@see Value}, without the parts that are ignored.
	 *
	 * Emptiness, the country pairing, the code-or-name canonicalising and the subdivision are all
	 * the value's. Each is a fact about an address rather than about this field: no configuration
	 * makes an address with no country describe a place.
	 *
	 * An ignored part is taken out of the record before the value reads it, so a part nobody
	 * wanted cannot make an address unreadable. Which parts are ignored can depend on the
	 * country, so that is read first; a country that cannot be read settles nothing, and the
	 * value says why it cannot.
	 *
	 * @param array<string, mixed>|Value $value
	 */
	protected function parse(mixed $value): Value
	{
		if ($value instanceof Value) {
			$ignored = $this->ignoredIn($value->countryCode);
			$parts = $value->toArray();

			if (array_filter(array_intersect_key($parts, $ignored), static fn(mixed $part): bool => $part !== null) === []) {
				return $value;
			}

			return new Value((object) array_filter(
				array_diff_key($parts, $ignored),
				static fn(mixed $part): bool => $part !== null,
			));
		}

		// An object is a record; an array is a list. An address has named parts, so it arrives
		// as the former — see Definition::recordIn().
		if (!is_object($value)) {
			throw MalformedValue::of(Value::class, 'an address is submitted as a record of its parts');
		}

		$record = get_object_vars($value);
		$country = $record['country'] ?? null;

		return new Value((object) array_diff_key(
			$record,
			$this->ignoredIn(is_string($country) ? Value::codeFor($country) : null),
		));
	}

	/**
	 * Eleven constraints, each naming the part it is about rather than embedding this field's name.
	 *
	 * Every country-driven one reads {@see Requirements}, the same answer
	 * {@see self::requirementsFor()} gives a port, so what a port renders and what this judges
	 * cannot drift apart. Whether a part is required is read through {@see self::presenceOf()},
	 * the same answer a resolution writes for it.
	 *
	 * The declared `bound` on each is only knowable when exactly one country is allowed —
	 * mirroring the postcode pattern, which has always worked this way — or when the author said
	 * how present the part is, and `boundFor` supplies the one that actually applied.
	 */
	protected function defineConstraints(): Constraint\Set
	{
		$declared = $this->declaredRequirements();

		return new Constraint\Set(
			// First, because everything below it is read from the country's own published
			// format: without one, each of them skips rather than guessing.
			new Constraint('countryRequired', $this->namesACountry(...), true, Address\Part::Country),
			new Constraint('allowedCountries', $this->isAnAllowedCountry(...), $this->allowedCountries, Address\Part::Country),

			$this->requirement('streetRequired', Address\Part::Street),
			new Constraint(
				'streetLineLimit',
				$this->withinTheLineLimit(...),
				$declared === null ? Requirements::genericStreetLineLimit() : $declared->streetLineLimit,
				Address\Part::Street,
				fn(Value $address): ?int => $this->rulesFor($address)?->streetLineLimit,
			),
			// No bound: "this must be somewhere you can go" has nothing to interpolate.
			new Constraint('streetVisitable', $this->isVisitable(...), null, Address\Part::Street),
			$this->requirement('dependentLocalityRequired', Address\Part::DependentLocality),
			$this->requirement('localityRequired', Address\Part::Locality),
			$this->requirement('subdivisionRequired', Address\Part::Subdivision),
			// No bound: a country's subdivision list runs to sixty-odd entries for the United
			// States, which no message wants interpolated into it. A port that wants the list
			// reads it off `requirementsFor()`, which is where it lives.
			new Constraint('knownSubdivision', $this->isAKnownSubdivision(...), null, Address\Part::Subdivision),
			$this->requirement('postalCodeRequired', Address\Part::PostalCode),
			new Constraint(
				'postalCodeFormat',
				$this->matchesPostalCodeFormat(...),
				$declared?->postalCodeFormat,
				Address\Part::PostalCode,
				fn(Value $address): ?string => $this->rulesFor($address)?->postalCodeFormatFor($address->subdivision),
			),
		);
	}

	// ── how present each part is ───────────────────────────────────────────────────────────

	/**
	 * @throws InvalidConfiguration if the part is the country, which is always required
	 */
	private function withPresence(Address\Part $part, Presence $presence): static
	{
		if ($part->isEssential()) {
			throw InvalidConfiguration::partIsEssential((string) $part->value, 'an address');
		}

		return $this->with(['partPresence' => $this->partPresence->with($part, $presence)]);
	}

	/**
	 * How present the part is in the given country, or null when there is no country to ask.
	 *
	 * The author outranks the country, and the country's format is seen through the floor: a part
	 * the floor declines to require is still one the country has a place for, so it is optional.
	 */
	private function presenceIn(Address\Part $part, ?string $country): ?Presence
	{
		if ($part->isEssential()) {
			return Presence::Required;
		}

		$said = $this->partPresence->of($part);

		if ($said !== null || $country === null) {
			return $said;
		}

		$requirements = Requirements::forCountry($country, $this->precision);

		return match (true) {
			in_array($part->value, $requirements->requiredParts, true) => Presence::Required,
			in_array($part->value, $requirements->usedParts, true) => Presence::Optional,
			default => Presence::Ignored,
		};
	}

	/**
	 * The parts ignored in the given country, keyed by name. Without a country, only the ones the
	 * author ignored: nothing is thrown away on a guess.
	 *
	 * @return array<string, true>
	 */
	private function ignoredIn(?string $country): array
	{
		$ignored = [];

		foreach (Address\Part::cases() as $part) {
			if ($this->presenceIn($part, $this->acceptedCountryOf($country)) === Presence::Ignored) {
				$ignored[(string) $part->value] = true;
			}
		}

		return $ignored;
	}

	/** The country, when this field accepts it; null for none or one it does not. */
	private function acceptedCountryOf(?string $country): ?string
	{
		if ($country === null) {
			return null;
		}

		return ($this->allowedCountries === [] || in_array($country, $this->allowedCountries, true)) ? $country : null;
	}

	/**
	 * A country an author asked about, as its code.
	 *
	 * @throws InvalidConfiguration if ISO 3166-1 does not know it or this field does not accept it
	 */
	private function allowedCodeFor(string $spelling): string
	{
		$code = Value::codeFor($spelling) ?? throw InvalidConfiguration::regionIsNotSupported($spelling);

		if ($this->acceptedCountryOf($code) === null) {
			throw InvalidConfiguration::countryIsNotAllowedHere($spelling, $this->allowedCountries);
		}

		return $code;
	}

	/**
	 * Whether the part is there, asked only where it is required.
	 *
	 * Three answers, and the skip is the important one: a part that is optional or ignored
	 * leaves its requirement unanswered rather than passing it, so a message pack never has to
	 * explain a check that was never relevant. The bound is whether the part is required, true or
	 * false, or null while that waits on a country.
	 */
	private function requirement(string $name, Address\Part $part): Constraint
	{
		$declared = $this->presenceOf($part);

		return new Constraint(
			$name,
			function (Value $address) use ($part): ?bool {
				if ($this->presenceOf($part, $address) !== Presence::Required) {
					return null;
				}

				$value = $address->partNamed((string) $part->value);

				// A part that was sent and holds nothing never reaches here — the value refuses
				// it — so absent is the only way to fail, and `[]` is how an absent street
				// spells it.
				return $value !== null && $value !== [];
			},
			$declared === null ? null : $declared === Presence::Required,
			$part,
			function (Value $address) use ($part): ?bool {
				$presence = $this->presenceOf($part, $address);

				return $presence === null ? null : $presence === Presence::Required;
			},
		);
	}

	// ── reading the country's rules ────────────────────────────────────────────────────────

	/**
	 * What the submitted country asks, or null when this field does not accept that country.
	 *
	 * Null rather than an answer, because `allowedCountries` already reports it and deriving a
	 * second failure from the same mistake turns one error into several.
	 *
	 * A country that was given is always one ISO 3166-1 knows, because the value refuses
	 * anything else. One that was *not* given is null, and answers null here — so every check
	 * read from a country's format skips, and `countryRequired` is the single thing reported.
	 */
	private function rulesFor(Value $address): ?Requirements
	{
		$country = $address->countryCode;

		if ($country === null) {
			return null;
		}

		if ($this->allowedCountries !== [] && !in_array($country, $this->allowedCountries, true)) {
			return null;
		}

		return Requirements::forCountry($country, $this->precision);
	}

	/** The rules that are knowable before a request: only when one country is allowed. */
	private function declaredRequirements(): ?Requirements
	{
		return count($this->allowedCountries) === 1
			? Requirements::forCountry($this->allowedCountries[0], $this->precision)
			: null;
	}

	// ── the checks ─────────────────────────────────────────────────────────────────────────

	/** Whether a country was given at all. Everything else about an address depends on it. */
	private function namesACountry(Value $address): bool
	{
		return $address->countryCode !== null;
	}

	private function isAnAllowedCountry(Value $address): ?bool
	{
		// Nothing was asked, or there is nothing to ask it of — `countryRequired` has that.
		if ($this->allowedCountries === [] || $address->countryCode === null) {
			return null;
		}

		return in_array($address->countryCode, $this->allowedCountries, true);
	}

	private function withinTheLineLimit(Value $address): ?bool
	{
		if ($address->street === []) {
			return null;
		}

		$requirements = $this->rulesFor($address);

		return $requirements === null ? null : count($address->street) <= $requirements->streetLineLimit;
	}

	/**
	 * Whether the street names a place a person can attend.
	 *
	 * Every line is tested, not just the first: a PO box written on the second line is still a
	 * PO box, and reading only line one is how that used to pass.
	 */
	private function isVisitable(Value $address): ?bool
	{
		if (!$this->streetVisitable || $address->street === []) {
			return null;
		}

		foreach ($address->street as $line) {
			if (preg_match(self::PO_BOX_PATTERN, $line) === 1) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the subdivision is one the country actually has.
	 *
	 * Only ever fails where a country uses a subdivision without requiring one. Where it is
	 * required, the value refuses an unresolvable subdivision outright — ISO 3166-2 is a closed
	 * list, and a subdivision may carry its own postcode pattern, so there the rest of the
	 * address stops being decidable.
	 *
	 * Shape rather than existence, like the postcode: `AU-QLD` is a well-formed Queensland, and
	 * whether the street within it exists is a licensed service's question.
	 */
	private function isAKnownSubdivision(Value $address): ?bool
	{
		$requirements = $this->rulesFor($address);

		if ($requirements === null || $address->subdivision === null) {
			return null;
		}

		// A country with none on file constrains nothing — eight use a subdivision without
		// publishing a list, and guessing at them would be worse than saying nothing.
		return $requirements->subdivisions === []
			? null
			: isset($requirements->subdivisions[$address->subdivision]);
	}

	private function matchesPostalCodeFormat(Value $address): ?bool
	{
		$requirements = $this->rulesFor($address);
		$pattern = $requirements?->postalCodeFormatFor($address->subdivision);

		if ($pattern === null || $address->postalCode === null) {
			return null;
		}

		return preg_match('~^(?:' . $pattern . ')$~', $address->postalCode) === 1;
	}

	/**
	 * @param list<string> $existing
	 * @param list<string> $additional
	 * @return list<string>
	 * @throws InvalidConfiguration
	 */
	private static function supported(array $existing, array $additional): array
	{
		foreach ($additional as $country) {
			// Trimmed here and not in codeFor(), because this is the *author's* string written
			// in their own source. A submitted country is untrusted input and is left as it came.
			$code = Value::codeFor(trim($country));

			if ($code === null) {
				throw InvalidConfiguration::regionIsNotSupported($country);
			}

			if (!in_array($code, $existing, true)) {
				$existing[] = $code;
			}
		}

		return $existing;
	}
}
