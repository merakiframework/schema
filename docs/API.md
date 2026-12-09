# The 2.0 API

What the API *is*, and why each part of it is shaped that way.

This began as a review — a checklist with a `Status` column reading `open` on every row, written
while the design was still being argued. That is over. What is kept is the *reasoning*, because
that is the expensive part to reconstruct and the part a future change has to answer. Where a
decision only made sense during the transition from `1.x`, it is gone.

**The tables here are generated from the classes, and the tests are the authority.**
[`tests/Api/ConstraintNameTest.php`](../tests/Api/ConstraintNameTest.php) asserts the constraint
names for every field and [`tests/Api/NamingTest.php`](../tests/Api/NamingTest.php) the
configuration surface. Both run in the default suite. If this page and those tests disagree, the
tests are right.

## Contents

- [Three surfaces](#three-surfaces)
- [Defining a schema](#defining-a-schema)
- [The field surface](#the-field-surface)
- [How things are named](#how-things-are-named)
- [Baselines](#baselines)
- [Field decisions worth knowing](#field-decisions-worth-knowing)
- [Writing a schema down](#writing-a-schema-down)
- [Reading a result](#reading-a-result)
- [A result written down](#a-result-written-down)
- [Constraints](#constraints)
- [Scopes](#scopes)
- [What raises, and what does not](#what-raises-and-what-does-not)
- [What was removed, and why](#what-was-removed-and-why)

---

## Three surfaces

Every feature is confirmed across three, which is the discipline that stopped them drifting apart.
A change to one is a change to all three, and naming them separately is what makes that obvious.

| Surface | The question | Example |
| --- | --- | --- |
| **Definition** | How does an author declare it? | `->minLengthOf(3)` |
| **Rule** | How does a scope reference it? | `#/fields/bio/minLength` |
| **Resolved** | How does it come back? | `$field->constraints->named(Text\Check::MinLength)`, reported as `minLength` |

The three names line up on purpose: `minLengthOf()` sets `$minLength` and reports under
`minLength`. Knowing one tells you the other two.

## Defining a schema

```php
use Meraki\Schema\Definition;

$schema = new Definition('Australia/Sydney', 'signup');

$schema->add(
    $schema->createTextField('username')->minLengthOf(3)->maxLengthOf(20),
    $schema->createEmailAddressField('email'),
);
```

**Every schema names its time zone**, as the time zone database names the region:
`'Australia/Sydney'`, `'America/New_York'`, `'UTC'`. It is where days are counted, so it decides
whether a card that expires this month has expired yet — at one instant it is still July in New York
and already August in Sydney. Required, so that nobody gets UTC by not choosing; an offset such as
`+10:00` is refused, because it is right for only part of the year where daylight saving applies;
and so is a spelling the database does not use, such as `australia/sydney`, because a document
carries the name to readers in other languages.

**Build, configure, then add.** A field is immutable, so every configuration method hands back a
copy and the finished one is what gets added:

```php
$field = $schema->createTextField('username');
$field->minLengthOf(3);            // configures nothing — the copy is discarded
$field = $field->minLengthOf(3);   // configures something
```

`create*Field()` builds and returns; `add()` registers. They used to be one call, and then
`$schema->addTextField('x')->minLengthOf(3)` started adding a field and configuring a *copy* of it,
leaving the schema holding the unconfigured original. Separating them makes the order impossible to
get wrong.

A schema declares a region once, and the region-aware fields inherit it:

```php
$schema = (new Definition('Australia/Sydney', 'booking'))->for('AU');

$schema->createAddressField('billing');            // restricted to AU
$schema->createPhoneNumberField('mobile');         // ditto
$schema->createAddressField('shipping', ['NZ']);   // an explicit list still wins
$schema->createAddressField('other', []);          // and [] means free-form
```

Deliberately **not** `Money`: a currency does not follow from a region. A country may use several,
and the euro spans twenty.

## The field surface

| Field | Configuration | Constraint names | Value |
| --- | --- | --- | --- |
| `Address` | `allowCountries()`, `clearAllowedCountries()`, `ignorePart()`, `makePartOptional()`, `makePartRequired()`, `minPrecisionOf()`, `mustBeVisitable()` | `allowedCountries`, `streetRequired`, `streetLineLimit`, `streetVisitable`, `dependentLocalityRequired`, `localityRequired`, `subdivisionRequired`, `knownSubdivision`, `postalCodeRequired`, `postalCodeFormat` | `Address\Value` |
| `Boolean` | `mustBeAccepted()` | `accepted` | `Boolean\Value` |
| `Collection` | `allowDuplicates()`, `maxCountOf()`, `minCountOf()` | `minCount`, `maxCount`, `unique` | `Collection\Value` |
| `CreditCard` | `ignorePart()`, `makePartOptional()`, `makePartRequired()`, `mustExpireInFuture()` | `nameRequired`, `numberFormat`, `numberChecksum`, `expiryInFuture`, `expiryWithinReach`, `securityCodeRequired`, `securityCodeFormat` | `CreditCard\Value` |
| `Date` | `after()`, `atIntervalsOf()`, `from()`, `through()`, `until()` | `from`, `after`, `until`, `through`, `interval` | `Date\Value` |
| `DateTime` | `after()`, `atIntervalsOf()`, `from()`, `through()`, `until()` | `from`, `after`, `until`, `through`, `interval`, `precision` | `DateTime\Value` |
| `Duration` | `inIncrementsOf()`, `maxValueOf()`, `minValueOf()` | `minValue`, `maxValue`, `step` | `Duration\Value` |
| `EmailAddress` | `allowDomains()`, `clearAllowedDomains()`, `clearDisallowedDomains()`, `disallowDomains()`, `maxLengthOf()`, `minLengthOf()` | `minLength`, `maxLength`, `allowedDomains`, `disallowedDomains` | `EmailAddress\Value` |
| `Enum` | — | — | `Enum\Value` |
| `File` | `allowDocuments()`, `allowImages()`, `allowTypes()`, `allowVideos()`, `clearAllowedTypes()`, `clearDisallowedTypes()`, `disallowScripts()`, `disallowTypes()`, `maxSizeOf()`, `minSizeOf()` | `minSize`, `maxSize`, `allowedTypes`, `disallowedTypes` | `File\Value` |
| `Money` | `allowCurrencies()`, `clearAllowedCurrencies()`, `maxAmountOf()`, `minAmountOf()` | `allowedCurrencies`, `minAmount`, `maxAmount`, `scale` | `Money\Value` |
| `Name` | `maxLengthOf()`, `minLengthOf()` | `minLength`, `maxLength` | `Name\Value` |
| `Number` | `clearStep()`, `inIncrementsOf()`, `maxPrecisionOf()`, `maxValueOf()`, `minValueOf()`, `scaleTo()` | `minValue`, `maxValue`, `step`, `scale`, `maxPrecision` | `Number\Value` |
| `Password` | `maxLengthOf()`, `minLengthOf()`, `minNumberOfDigits()`, `minNumberOfLowercaseChars()`, `minNumberOfSymbols()`, `minNumberOfUppercaseChars()`, `minStrengthOf()` | `minLength`, `maxLength`, `minStrength`, `minUppercaseChars`, `minLowercaseChars`, `minDigits`, `minSymbols` | `Password\Value` |
| `PhoneNumber` | `allowCountries()`, `clearAllowedCountries()`, `ofType()` | `allowedCountries`, `numberType` | `PhoneNumber\Value` |
| `Slot` | `offeredBy()` | `available` | `Slot\Value` |
| `Text` | `maxLengthOf()`, `minLengthOf()`, `mustMatch()` | `minLength`, `maxLength`, `pattern` | `Text\Value` |
| `Time` | `after()`, `atIntervalsOf()`, `from()`, `through()`, `until()` | `from`, `after`, `until`, `through`, `interval`, `precision` | `Time\Value` |
| `Uri` | `allowSchemes()`, `clearAllowedSchemes()`, `maxLengthOf()`, `minLengthOf()` | `minLength`, `maxLength`, `allowedSchemes` | `Uri\Value` |
| `Uuid` | `allowVersions()`, `clearAllowedVersions()` | `allowedVersions` | `Uuid\Value` |

**Shared by every field**, so not repeated above: `defaultsTo()`, `makeOptional()`,
`makeRequired()`, `equals()`, `resolve()`, `validate()`, `resolvedValueFor()`,
`resolvedInputFor()`.

**A part a value cannot be without has no constraint.** Money's currency and amount, a card's
number and expiry, a phone number's number and country, and an address's country are checked by
the shape. Without one there is only half a value, so the shape is `incomplete` and names the
missing parts, and no constraint runs. Their `amountRequired`, `currencyRequired`,
`numberRequired`, `expiryRequired` and `countryRequired` are still cases of the field's `Check`
enum and words in a language pack. They are reported among `$result->violations`, which lists
the shape's violations and then each failed constraint, each as a `Field\Violation`.

One row worth reading twice. **`Enum` reports no constraints** — the list of cases *is* the type, so a
value outside it is a shape failure, the same way an unparseable string is for `Date`.

## How things are named

One rule, and it settles every argument about a method name: **say what is being measured.**

| | Before | Now |
| --- | --- | --- |
| Length of a string | `minOf(3)` → `$min` → `min` | `minLengthOf(3)` → `$minLength` → `minLength` |
| Magnitude of a number | `minOf(18)` → `$min` → `min` | `minValueOf(18)` → `$minValue` → `minValue` |
| Size of a file | `minFileSizeOf()` | `minSizeOf()` → `$minSize` → `minSize` |
| Rows in a collection | `minItems` | `minCountOf()` → `$minCount` → `minCount` |

`1.x` used bare `min`/`max` for all of them, so `min` meant characters on `Text`, magnitude on
`Number`, and seconds on `Duration`. A message provider matching on `min` either wrote one sentence
for all three — "value is too short", rendered for a number — or re-derived the meaning from the
field type. Both happened. The names now carry the dimension, so a provider matching `minLength`
knows it is characters without asking what field it came from.

`from`/`until` rather than `min`/`max` on the temporal fields, for the same reason: a date range is
not a magnitude, and `until` is exclusive in a way `max` does not suggest.

### The four temporal bounds

A point in time takes four, and the inclusive ones say so in their names — the same rule the
matchers follow, where `isAtLeast` includes its bound and `isGreaterThan` does not.

| Wither | Bound | Reads as |
| --- | --- | --- |
| `from('09:00')` | lower, **inclusive** | on or after 09:00 |
| `after('09:00')` | lower, **exclusive** | later than 09:00 |
| `until('17:00')` | upper, **exclusive** | before 17:00 |
| `through('17:00')` | upper, **inclusive** | at or before 17:00 |

Each reports a constraint under its own name, so a verdict says which the author wrote and a
language pack can word "before 17:00" differently from "at or before 17:00". An inclusive `to()`
existed once and was removed for reporting under `until`'s name; the objection was the shared
name, not the choice, and `through` is the choice under a name of its own.

**`from`/`until` is the pairing to reach for.** Half-open ranges tile without gaps or
double-counting — `[Jan, Feb)` and `[Feb, Mar)` are exactly two months with no overlap and no
missing instant between them — the empty range `[a, a)` is expressible, and the length is
`until - from` with no off-by-one. Booking slots, billing periods and shift rosters are all
adjacent ranges, so this is most of what forms actually collect.

**`through` is for the bucket reading**, where "valid through 31 December" plainly includes the
31st and writing `until('2027-01-01')` to mean it reads like a mistake.

The bound is stored exactly as written: `through('2026-12-31')` is **not** folded into
`until('2027-01-01')`. The definition serialises, and a reader in another language has to be able
to render back the bound the author declared rather than one this library computed.

The two lower bounds are one bound said two ways, as are the two upper, so setting either clears
the other. An unset bound is **skipped**, not passed — nothing was asked.

`Duration` has none of these. It is a *length* of time rather than a point in one, so it takes
`minValue`/`maxValue` like `Number`, and both of those are inclusive.

## Baselines

A baseline is what a field is **already** correct about, before anyone configures it.

```php
$password = $schema->createPasswordField('secret');
// minimum length is already 8 — NIST SP 800-63B's floor for a memorized secret

$password->minLengthOf(4);
// InvalidConfiguration: A minimum length of 4 is below the baseline of 8 characters...
```

**Configuration narrows; it never widens.** A field with no configuration is already correct, so
there is nothing an author can usefully get wrong. That is why `minLengthOf()` refuses to go below
the floor rather than accepting it.

Baselines come from **standards where one exists, and best practice where none does**. ISO 3166 for
countries, ISO 4217 for currency scale, ISO/IEC 7812 for card numbers, RFC 5321 for email — and
where no standard says it, current guidance does: eight characters is NIST's floor, not this
library's opinion, and `zxcvbn` measures strength rather than this library inventing an entropy
formula.

### Baselines do not serialise — and this will bite

A baseline follows from the field *type*, so a serialized schema does not carry it. Raise the
core's ceiling and every stored document gets the new one; write it into the document and every old
document goes on claiming the old one.

**That is right within one language and is an unsolved problem across several.** This library says
a password's floor is 8 because NIST does. A JavaScript port reading the same document could say 7
— through disagreement, or a bug — and the same definition would then accept different input
depending on who validated it, silently, with nothing in the document to compare against.

It is the most important unsolved problem here and it grows with adoption. Tracked in
[ROADMAP.md](ROADMAP.md).

**A UI never meets it.** A [resolution document](#a-result-written-down) lists every constraint
with the limit this library applied, baselines included, so a form drawn in another language shows
the same floor without knowing one. The problem is left to a second *validator* — another language
judging the same definition itself — which a UI no longer needs to be.

`meraki/schema-json` wrote `min`/`max` for everything in `1.x`, so this is a real change in what a
document contains, not only a naming one.

## Field decisions worth knowing

The ones that look wrong until you know why — and that also show how to use the field.

### `Boolean::mustBeAccepted()` is field API, not a rule

It looks like conditional logic: *this checkbox must be true*. It was nearly moved to the rule
surface on that reading. It belongs to the field.

```php
$schema->createBooleanField('terms')->mustBeAccepted();
```

A rule makes one field's requirements depend on **another field's value**. This depends on nothing
— "must be true" is a fact about what this field accepts, in the same way a minimum length is. Put
it in a rule and every schema with a terms checkbox carries a rule whose condition is always true,
which is a constraint wearing a rule's clothes.

It does two things at once, and both are needed: required *and* `true`. Required alone accepts an
explicit `false`; the constraint alone accepts the field being left out.

**The general test:** if it depends only on this field's own value, it is a constraint. If it
depends on another field, it is a rule.

### `Enum` is a closed set, and `allow()` is gone

`1.x` had `Enum::allow($case)` to add a case after construction. Removed, for two reasons.

It was a mutator — `$this->oneOf[] = $value; return $this;` — which is the shared-state defect this
rewrite exists to remove. And nothing needed it: cases arrive at construction, including the
genuinely dynamic ones.

```php
// cases known only at runtime — still the constructor
$schema->createEnumField('participant', [...$participantIds, 'add_new']);
$schema->createEnumField('timezone', DateTimeZone::listIdentifiers(DateTimeZone::AUSTRALIA));
```

An enum is a closed set; that is what makes it an enum rather than a text field with a hint. If a
real case for widening one turns up it comes back as a wither returning a copy — which would
re-check the authored default for free — but inventing the capability first is how you end up with
an API nobody can explain.

**And the cases are strings.** They used to be any scalar, provided all of them were the same
one — which looked more general and was a trap: an HTML form submits `"2"`, never `2`, and
membership is decided strictly, so an enum of integers was unreadable for *every form
submission there has ever been*. It worked only for a JSON client that had sent a real integer.

Nothing was lost by closing it. Booleans are a `Boolean` field — a two-case enum with a name,
and with `mustBeAccepted()`. A regular numeric sequence is a `Number` with `inIncrementsOf()`,
which says "every multiple of five from ten to fifty" in a way a list of cases cannot. An
irregular one is a list of labels that happen to look numeric, and `'3.14'` round-trips through
a form, JSON and a database column where `3.14` does not.

The empty string is refused too: it is what a select's placeholder option submits when nothing
was chosen, so a case spelled that way would be chosen by everybody who chose nothing.

### `Money` scale: usually don't, sometimes do

A currency's scale comes from ISO 4217, so you rarely say it:

```php
$schema->createMoneyField('price', ['AUD']);              // scale 2, from the standard
$schema->createMoneyField('price', ['JPY']);              // scale 0 — yen has no minor unit
$schema->createMoneyField('price', ['AUD' => 3]);         // override it
```

`1.x` made you pass the scale because it had no currency data. Now it has, so the default is right
and the override is for the case the standard does not cover: **a rate is not a price.** Fuel is
quoted to three decimal places, interest and exchange rates to more, and ISO 4217's scale is about
what you can *pay*, not what you can *quote*.

```php
$schema->createMoneyField('fuel_price', ['AUD' => 3]);    // 1.859 per litre
```

**This is the common mistake worth naming.** A rate looks numeric, so people reach for `Number`.
If it is money, use `Money` and adjust the scale — you keep the currency pairing, the per-currency
bounds, and comparison that knows `12.50` and `12.5` are one amount. A `Number` gives you none of
that and lets an amount travel without its currency.

### `Password` counts characters, not bytes

```php
$schema->createPasswordField('secret')->minLengthOf(12);   // 12 characters
```

`密` is one character and three bytes. A limit written in bytes quietly asks a third as much from
anyone not typing ASCII, so the domain language is characters and `mb_strlen()` is what counts
them.

`1.x` had `maxBytes`, defaulting to 72, because **bcrypt silently truncates there** — a hash of 72
`a`s verifies a string of 80. That is true and it is not this field's business. What a hashing
algorithm can swallow is a question about infrastructure, asked by the layer that hashes; putting
it here asked the author to tell the field something the field could not otherwise know, and
expressed an implementation detail as a rule about secrets. Pre-hash, or use Argon2id.

Composition *maximums* went too. There is no security argument for capping the number of digits in
a secret. The minimums survive because some policies still require them, and they are off by
default because current guidance discourages them: they shrink the search space while pushing
people toward predictable substitutions.

### `File` believes what it is told

```php
$file->validate((object) ['name' => 'cv.pdf', 'type' => 'application/pdf', 'size' => 1024]);
```

Those three keys, and no others. PHP's `$_FILES` entry also carries `tmp_name`, `error` and
`full_path`; handing one over whole raises `Exception\BrokenInputContract`, because none of them
is a fact about the file — they describe how one language's web SAPI received a transfer, and a
port in another language has none of them. Take the three out of the upload yourself.

**An upload that did not arrive is not a file.** When the transfer failed, hand over
`Field\Unreceived` instead of the three: `Unreceived::oversized()` for one the server turned away
for its size, `Unreceived::interrupted()` for one cut off partway. The field fails its shape as
`oversized` or `interrupted` — whether or not it is optional, because the user did send something
— and a pack words each as its own sentence. Handing over the scraps instead lets a partial upload
pass: its name, type and size look fine. A server that cannot store uploads at all is not the
user's to fix, so raise rather than report it.

```php
$cv = match ($upload['error']) {
    UPLOAD_ERR_OK => (object) ['name' => $upload['name'], 'type' => $upload['type'], 'size' => $upload['size']],
    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => Unreceived::oversized(),
    UPLOAD_ERR_PARTIAL => Unreceived::interrupted(),
    UPLOAD_ERR_NO_FILE => null,
    default => throw new UploadFailed($upload['error']), // yours: the server's fault
};
```

`$type` is the MIME type the **client claimed**, not a verified one. `File\Value` says so in as
many words, and `allowedTypes` checks an assertion rather than a fact.

The library trusts it because it is all an upload form offers, and because opening a path in the
core would tie it to one runtime's idea of where an upload lives. **The better shape is for the
port to hand over a handle** — a stream or an SPL file object — so the field can check the real
size and sniff the real type. On the roadmap. Until then, verify uploads yourself before trusting
them.

### Everything stays singular

One field holds one value. There is no "multiple" mode on any field.

```php
// not this
$schema->createEmailAddressField('recipients')->multiple();

// this
$schema->createCollectionField('recipients', $schema->createEmailAddressField('email'));
```

`1.x` had an `AtomicMultiValue` and `EmailAddress` split its input on commas, both because
`<input type="email" multiple>` submits a comma-separated list. That is a *medium's* convention —
it is how one HTML control encodes several values — and encoding it into the domain meant an email
field behaved differently from every other field for reasons nothing in the domain explained.

**Converting is the port's job, and the port has choices the core should not make for it.** One
input with a comma-separated list, several inputs, or a repeatable section are all reasonable
renderings of the same collection, and a renderer picks. What the core guarantees is that you
always know what you are getting: one field, one value, one result shape — and a collection when
there are many.

### `PhoneNumber` and `Money` pair their value with its context

```php
$schema->validate((object) [
    'phone' => (object) ['number' => '0411 222 333', 'country' => 'AU'],
    'price' => (object) ['currency' => 'AUD', 'amount' => '12.50'],
]);
```

`0411 222 333` means nothing without a country and `12.50` means nothing without a currency, so
neither is accepted alone. Each is half a value: the shape is `incomplete` and names the part
that is missing, and nothing else is judged until it arrives. `+61…` does not help either: the `+1` prefix covers **twenty-five**
regions, and libphonenumber answers `null` when asked which one a bare `+1` number is from.

### `Address` is one field, and the country is always submitted

An address used to be eight sub-fields registered in the schema's namespace. Now it is one field
holding one `Address\Value`, which is what killed the dotted constraint names.

The country is never filled in, even when exactly one is allowed. It used to be, and that rule
changed shape depending on how many countries were listed — an address was complete or incomplete
according to a detail of the field's configuration rather than according to what somebody sent.

```php
$billing = $schema->createAddressField('billing', ['AU']);

// Still needs 'country' => 'AU'. It may be a name or a code, in any case:
// 'AU', 'au' and 'Australia' are one country, stored as the code.
```

### A part is required, optional or ignored, like a field

`makePartRequired()`, `makePartOptional()` and `ignorePart()` take the part's case, so they read
like the field's own `makeRequired()` and `makeOptional()` and the part is checked by the type
system. `ignorePart()` rather than `makePartIgnored()` for the same reason the rule says
`thenIgnore()`: ignoring is not a kind of requiredness.

`$field->partPresence` holds what was said and nothing else, as a `Field\PartPresence`: `of($part)`
answers with a `Presence` or null, and iterating it yields each part as a case. PHP cannot key an
array by an enum case, which is why it is an object. `$field->presenceOf($part)` is the answer with
the default filled in, which for an address is the country's format, and it can be null until
there is a country.

Only `Address` and `CreditCard` have the withers. Every part of `Money`, `PhoneNumber` and `File`
is essential (`$part->isEssential()`), so there is nothing to say: each is always required. The
same is true of an address's country and a card's number and expiry, and the withers refuse them.

### `CreditCard` holds a clock and a time zone, not a date

"Has this expired" needs *today*, which takes two things: *now*, and *where*. A field is built once
and shared across every request after that, so it holds a **source** of the instant, and the zone
the schema counts days in:

```php
$schema = new Definition('Australia/Sydney', 'checkout', clock: new FixedClock($instant));   // testable
$schema->createCreditCardField('card')->mustExpireInFuture();
```

Reading the date once into a property would start rejecting valid cards the day after the schema
was built. The instant actually used is on the result as `$evaluatedAt`, read **once per request**
rather than once per field, so two time-relative fields cannot disagree by microseconds. A card is
good through the last day of its expiry month in the schema's zone.

### `Slot` asks a source, and never holds the slots

```php
$schema->createSlotField('appointment', $consultations);   // your Slot\Source
```

The obvious shape for "one of the times on offer" is an `Enum` of every start, and it stops working
at the size a booking platform is. Eighteen months of fifteen-minute slots for one practitioner is
around twelve thousand values, they change with every booking, and an enum's value is text, so no
rule could ask whether a slot falls in the holidays. Nothing needs the whole list: validating needs
one answer about one value, and a picker needs the week on screen.

So the field holds a `Slot\Source` — the application's, over whatever holds its slots — and asks it
about the one slot submitted. What the definition carries is the source's `SourceId`, which is what
a port writes down and finds the source by when it draws a picker. Its size does not depend on how
far ahead bookings open, and the offered slots need not fall on any interval.

**`available` is a constraint, not the shape.** "Not a date and time" and "not available" are
different sentences, so a value of the right type always reads, and the constraint reports whether
the source offers it. Its bound is the source's id.

**An outage is a skip.** A source answers `Availability::Available`, `Unavailable` or
`CannotCheck`, and the last skips the constraint — nothing was learned about the slot. A field with
only skipped and passed constraints has passed, so an outage lets the form through. That is the
trade: the check is advice, and the booking is what refuses a slot that has gone. A source that would
rather fail the request throws, and the field does not catch it.

**One type of slot per field.** A slot is a day, a date and time, or a time of day (`Slot\Type`).
The source declares which and the field takes it from there; a value of another type is unreadable,
and `offeredBy()` refuses a source of another type.

**Wall-clock time.** `09:40` is 09:40 where the slot happens, which is what `datetime-local`
submits. Nothing is converted, so rule bounds mean what they say; converting to UTC up front would
fix today's offset onto a booking eighteen months out.

`offeredBy()` exists for rules — `->then($appointment->offeredBy($extended))` switches source on the
service chosen. A source *per practitioner* waits on constraints that can read another field: one
rule per practitioner puts the practitioner list back into the definition.

## Writing a schema down

```php
$json = json_encode($schema);

$schema = (new Json\Reader(sources: [$consultations], clock: $clock))->read($json);
```

The document is defined by JSON Schema in
[merakiframework/schema-spec](https://github.com/merakiframework/schema-spec), and every document
names the edition it is written to in `$schema` — the same key an editor reads to validate and
complete the file. A reader in any language rebuilds the same schema from it.

**Configuration, never baselines.** A field writes what was configured and nothing it already was:
a password field nobody configured writes no minimum length. That is how
[baselines stay the library's](#baselines-do-not-serialise--and-this-will-bite) — raise one, and
every stored document gets it.

**Rebuilt the way code builds it.** The reader calls each field's constructor and withers, and adds
each rule through `addRule()`, so a document cannot describe a field code could not have built: a
minimum below a baseline raises the `InvalidConfiguration` it raises for code. What a wither cannot
check — a key the format does not have, a value of the wrong JSON type — is an
`Exception\MalformedDocument`, which names where in the document.

**Refused, never skipped.** An edition, field type, key, condition or outcome the reader does not
know is an error. Skipping a field would validate a form with that field missing from it.

**What the reader is handed.** A slot's source is the application's code, so the document carries
its id and the reader is given the source; a clock is where *now* comes from on one machine. The
time zone is not handed over — it is the schema's, and always written, so a card read from a
document counts days where the schema is, whatever machine reads it. Nothing else is needed — no network, no files, nothing beyond the data this library already ships with.

**Only the types this library ships.** A field type of your own has no form in a document, and
writing one raises `Exception\Unwritable` — a document no reader could rebuild is worse than none.

Field types are written kebab-cased (`credit-card`, `date-time`) and conditions snake-cased
(`not_equals`, `is_empty`): the spellings `meraki/schema-json` and the matcher table in
[ROADMAP.md](ROADMAP.md) published first.

## Reading a result

```php
$field = $schema->validate($data)->forField('email');
```

| | |
| --- | --- |
| `$field->given` | exactly what was submitted, unchanged |
| `$field->value` | what the field made of it — a `ParsedValue`, or `null` |
| `$field->source` | `Submitted` \| `Prefilled` \| `Default` \| `None` |
| `$field->shape` | could this be read at all? |
| `$field->constraints` | the constraint verdicts, on their own |
| `$field->status` | `Passed` \| `Failed` \| `Skipped` \| `Pending` |
| `$field->messages` | what to tell somebody, in the language the request asked for — empty unless the request passed a provider |

### `given` and `value` mean one thing each

```php
$value = parse($whicheverSourceWon);   // or null
```

`$value` is **always valid, or nothing**. It never holds input the field could not read — that is
`$given`, which is the thing to echo into a form being redrawn.

It used to hold `parse($given) ?? $given`, so a failed parse left the raw input in `$value`. That
made the type a union of "the domain type" and "whatever arrived", so nothing downstream could rely
on it: a rule comparing `equals(18)` could have been handed the string `'abc'`.

### Simple by default, richer when you need it

`$shape` and `$constraints` each hold one kind of answer and each offer the full aggregate API. The
common readings have shorthand on the field, so you only reach for the objects when you want more:

```php
// the common case
$field->wasMissing();
$field->wasUnreadable();
$field->getFailedConstraints()->getFirst();

// when you need more
$field->constraints->allPassed();
$field->constraints->named(Text\Check::MinLength);
foreach ($field->constraints as $verdict) { ... }
```

### Messages are applied to the verdicts, never fed into them

```php
$result = $schema->validate($data, locale: 'en-AU', messages: $provider);
```

Both arrive with the **request**, not with the schema. Wording is never a fact about a definition:
the same data passes or fails identically in every language, so a schema that carried a provider
was a schema that could not be serialised whole, could not be shared between a service container
and a CLI command that wanted different packs, and could not change its wording for one caller.

It also means a missing language cannot change an outcome: no provider, an unsupported tag, or no
tag at all leaves every verdict as it was and every message set empty. A field validated on its
own therefore has no messages, because nothing handed it a provider.

`resolve()` takes neither, because it reaches no verdict and only a failure has anything to say.

`$messages` is a [`FlatSet`](../src/Message/FlatSet.php) for a field holding one value and a
[`PartedSet`](../src/Message/PartedSet.php) for one whose value has named parts — decided by the
*field*, not by what happened to fail, so a consumer that checks the type once does not break on a
request that failed differently. See [MESSAGES.md](MESSAGES.md).

### Default versus prefill

Two different things that both fill a field in, and keeping them apart is what makes "a serialized
schema can never contain user data" true by construction.

| | **Default** | **Prefill** |
| --- | --- | --- |
| What it is | a constant the author typed | one user's data, looked up for this request |
| Where it lives | on the definition | passed to `validate()` |
| Who gets it | everyone | this request only |
| Serialises? | yes | **never** — it never touches the definition |
| Checked when? | where it is declared | per request |

```php
$schema->createTextField('nickname')->defaultsTo('anonymous');       // everyone

$schema->validate($submitted, prefilledWith: (object) [
    'username' => $user->username,                                   // this person
]);
```

The example that makes the distinction concrete: a **nickname** can be changed, so it takes a
default and the user may overwrite it. A **username** cannot, so it is prefilled from the database
for this request and never written into the schema. Precedence is submitted, then prefilled, then
the default — and `$field->source` says which won, so a form can mark a prefilled field differently
from one the user typed into.

A record with no part in it — `{}`, or every part `null` — was not submitted, so it gives way the way
`null` does. The field says what counts as nothing, with `$field->treatsAsAbsent($given)`, and the
result still echoes what was sent as `$given`. A default with no part in it is refused where it is
written, since it would stand in for nothing with nothing.

Rules follow the same precedence. A rule asking about a field sees the value that field will be
judged on, so a prefilled choice switches a rule on before anything is submitted: a returning
customer whose saved contact method is email is not shown the phone field at all.

`1.x` had `prefill()`, which wrote the values onto the fields. A schema shared across requests
handed one user's details to the next.

### Trust

An **authored default is trusted by construction**: it is checked against the field's own shape and
constraints where it is written, so a request never re-checks it. That is why `defaultsTo()` throws
at authoring time rather than failing at validation time.

**Submitted input is never trusted.** It is parsed and checked every time.

**A prefill is trusted only if you say so**, because the library cannot know where you got it:

```php
// default — the value still has to satisfy the field
$schema->validate($data, prefilledWith: $known);

// the rules are waived for a value that survives as a prefill
$schema->validate($data, prefilledWith: $known, policy: PrefillPolicy::Trusted);
```

`Checked` is the default and is usually right: a constraint tightens, and stored values that no
longer satisfy it should surface so the user can fix them. `Trusted` is for a value the application
vouches for and the user was never asked about — but note the shape still has to pass. Trust says a
value meets the *rules*, not that the field can read it.

## A result written down

```php
// GET — the blank form
return json_encode($schema->resolve());

// POST — the answers, judged
return json_encode($schema->validate($data, locale: $locale, messages: $provider));
```

That is the **resolution document**: what the schema made of one request, written for a UI in any
language. It is defined by `resolution-v1.json` in
[merakiframework/schema-spec](https://github.com/merakiframework/schema-spec), next to the
definition format.

```json
{
    "$schema": "https://raw.githubusercontent.com/merakiframework/schema-spec/main/resolution-v1.json",
    "definition": {"name": "booking", "timeZone": "Australia/Sydney", "fingerprint": "sha256:…"},
    "locale": "en",
    "evaluatedAt": "2026-12-06T01:00:00Z",
    "status": "failed",
    "fields": [
        {
            "field": {"type": "slot", "name": "appointment", "source": "extended_consult", "slotType": "date-time"},
            "given": "2026-10-13T10:20",
            "source": "submitted",
            "status": "failed",
            "shape": "passed",
            "constraints": [{"name": "available", "status": "failed", "bound": "extended_consult"}],
            "messages": [],
            "alteredByRule": true,
            "ignored": false
        },
        {
            "field": {"type": "password", "name": "secret"},
            "given": null,
            "source": "submitted",
            "status": "failed",
            "shape": "passed",
            "constraints": [
                {"name": "minLength", "status": "failed", "bound": 8},
                {"name": "maxLength", "status": "skipped"}
            ],
            "messages": ["Choose a passphrase of at least 8 characters."],
            "alteredByRule": false,
            "ignored": false,
            "strength": null
        }
    ]
}
```

**A UI draws from this and nothing else.** It never applies a rule, knows a baseline or reads a
language pack, so a form can be drawn in JavaScript, Swift or anything else without rebuilding this
library there. The server that holds the schema does the judging; the UI sends answers and draws
what comes back. Live checking is the same thing on `change`.

**Each field as the rules left it.** `field` is the effective definition for this request, in the
definition format — above, asking for the extended consult moved the slot to another source, and a
UI reading `source` fetches the right weeks without knowing a rule exists. `alteredByRule` says the
change was a rule's rather than the author's.

**`ignored` says a rule took the field out of this request.** Whatever was sent never reached it,
and it is judged on nothing — its shape and every constraint skipped, required or not — so it never
fails and a form leaves it out. `thenIgnore()` alone is enough; pairing it with `makeOptional()`, as
was needed when an ignored field was judged as empty, still works and is no longer necessary. An
empty optional field is `skipped` too; only `ignored` tells the two apart. See
[REQUIRED-OPTIONAL-IGNORED.md](REQUIRED-OPTIONAL-IGNORED.md).

**Every constraint, with its limit — pending ones too.** `resolve()` lists each constraint a field
applies as pending, carrying its bound, so the blank form is the same document with every status
`pending`. That is where a UI gets `minlength="8"` for a password nobody configured: baselines
reach a UI here, and never through the definition document.

**`shape` is one word:** `passed`, `pending`, `skipped`, `missing`, `unreadable`, `incomplete`,
`oversized` or `interrupted`. The failures are written as themselves because "this is required"
and "that is not a date" are different sentences. `incomplete` is a value made of parts that
arrived without one it cannot be without, and that entry adds `missingParts`, such as
`["amount"]`, for a form to mark. The last two come only from a port saying something never
arrived whole (`Field\Unreceived`), and their `given` is `null`.

**Messages already worded**, in `locale` — the language the provider actually had, or `null` when
nothing was worded. A field with named parts writes `{"whole": […], "parts": {"postal_code": […]}}`;
any other field writes a list. The field decides the shape, as it decides
[`FlatSet` or `PartedSet`](#messages-are-applied-to-the-verdicts-never-fed-into-them). Each
constraint carries its name, part and bound for a UI that prefers its own wording.

**`given` is what arrived, with secrets taken out.** Submitted or prefilled — `source` says which.
A field standing on its default has nothing given; the default is on `field`. What a field holds
secret it never writes, because a document gets logged and cached: a password's `given` is always
`null`, and a card keeps its expiry and name but not its number or security code. Each field
decides through `Field::redact()`; a collection asks each template field about its own cell, and
anything that cannot be told apart from a secret is withheld whole.

**A password says how strong, not what.** A password's entry adds `strength`: the most demanding
[`minStrength`](#the-field-surface) tier its secret reached — `weak` up to `cryptographic` — for a
strength meter, measured whether or not the field asks for a floor and whatever the verdict. `null`
means no tier to report: nothing was measured (the shape is then not `passed`), or the secret fell
below `weak`, as the too-short secret above did. The tier is the one `$result->strength` gives on
the PHP side, and it is on the same thresholds as the floor, so a meter labelled from it never
contradicts the `minStrength` verdict beside it. The bits behind it (`$result->entropy`) are not
written: they are on zxcvbn's scale, which another implementation could not reproduce. A
collection's entry adds `items` the same way, and no other entry carries either.

**The definition is named by fingerprint.** `$schema->fingerprint()` is `sha256:` and the SHA-256
of the definition document in [RFC 8785](https://www.rfc-editor.org/rfc/rfc8785) canonical form —
keys sorted, no whitespace, numbers as JavaScript writes them — so any language with a JCS library
works out the same hash from the same document. A UI that stored the definition can tell whether an
answer was given against the one it holds. A result names the definition as it was when it was
judged; a field added afterwards is a different definition.

**Nothing reads it back.** A resolution is an answer, not a schema; `Json\Reader` reads definitions
only, and refuses a resolution's `$schema`.

## Constraints

A failed constraint carries everything a message needs, so a message provider is a lookup rather
than a parser:

```php
$failed->name;    // 'minLength'     — what was checked
$failed->part;    // Address\Part::PostalCode — which piece of a structured value, or null
$failed->bound;   // 3               — the limit, ready to interpolate
```

No name carries the field it came from. `postalCodeFormat`, not
`billing_address.postal_code.format` — so renaming a field changes nothing downstream.

See [DESIGN.md](DESIGN.md#a-failed-constraint-says-everything-a-message-needs) for why each of the
three exists.

### A bound is a literal

`string | int | float | bool | list<string> | null`, and never a domain object.

```php
$field->constraints->named(Text\Check::MinLength)->bound;   // 3, not a wrapper
$field->constraints->named(Date\Check::From)->bound;        // '2026-01-01', not a LocalDate
```

A bound is the thing a message interpolates, and interpolating a `LocalDate` means a consumer
either calls a method on it or gets whatever `__toString()` decided. More importantly, **the same
schema is meant to be implemented in more than one language**, and a bound expressed as a
`BigDecimal` is a PHP answer to a question a JavaScript or Rust port has to answer too. A literal
is the same thing everywhere, and everyone already knows how their own integers behave.

`list<string>` is in there for the allow-lists — `allowedCountries`, `allowedSchemes` — because a
message naming them has to name all of them.

## Scopes

Four kinds, and the segment count says which:

| Scope | Names |
| --- | --- |
| `#/fields/nickname` | the field — what an outcome acts on |
| `#/fields/nickname/value` | what it was given, parsed |
| `#/fields/age/minValue` | a public property of the definition |
| `#/fields/billing/value/country` | one part of the value |

Those four are the **tail**. They can be rooted at a schema field, as above, or inside a collection —
see [reaching into a collection](#reaching-into-a-collection).

A **part** belongs to a value, so it goes under `value`. The short form
`#/fields/billing/country` reads better and is ambiguous: the third segment already means a
definition property, and `#/fields/card/name` could be the field's name or the cardholder's.

Only a value that says it has parts can be read into — [`Field\HasParts`](../src/Field/HasParts.php).
Each names its parts with one enum, [`Field\Part`](../src/Field/Part.php): `Address\Part`,
`Money\Part`, `PhoneNumber\Part`, `CreditCard\Part` and `File\Part`. Code names a part with a case,
which is also what a constraint reports as `$constraint->part`. A case's value, `postal_code`, is
the key submitted input uses and the segment a path holds, so there is one vocabulary rather than
three.

```php
PartScope::of('billing', Address\Part::PostalCode);   // #/fields/billing/value/postal_code
Scope::parse('#/fields/billing/value/postal_code');    // the same scope, read from a path
```

A path names its part as text, so a misspelt one is refused where the rule is added rather than
when it is written.

**A part is compared in its own terms.** Three parts have an order, and say what they are
compared as with `Field\Part::orderedAs()`: money's amount is a `Money\Amount`, a card's expiry a
`CreditCard\Expiry` and a file's size a `File\Size`. A rule's expectation is read into the same
type, so like is compared with like:

```php
$schema->when(PartScope::of('price', Money\Part::Amount))->isAtLeast(10);        // 12.50 holds
$schema->when(PartScope::of('card', CreditCard\Part::Expiry))->equals('2026-09');  // the month's last day
$schema->when(PartScope::of('upload', File\Part::Size))->isAtMost(1048576);
```

`$value->parts()` hands a rule those types. The value's own properties — `$money->amount`,
`$card->expiry`, `$file->size` — stay a `BigDecimal`, a `LocalDate` and an `int`.

Every other part is text. It is compared as written, after the value reads it the way it reads
input (`QLD` is `AU-QLD`), and it has no order. So two rules that could never fire are refused
where they are added: an ordered matcher of a part with no order, `isAtLeast('AUD')` of a
currency, and an expectation an ordered part could never hold, `isAtLeast('ten')` of an amount.

### Writing a rule

```php
$schema->addRule(
    $parcelWeight->when()->isAtLeast(Weight::of('5.00', 'kg'))
        ->then($insurance->makeRequired()->mustBeAccepted())
        ->else($insurance->makeOptional()),
);
```

Both halves put the **field on the left**, and that is the whole of why either is type-safe. PHP
cannot vary a return type by argument, so `when($field)` and `then($field)` could never hand back
anything that knew what kind of field it had been given. `$field->when()` and
`$field->makeRequired()` both can, because the type flows from the receiver.

### The matchers

| Matcher | Holds when | Offered by |
| --- | --- | --- |
| `equals` | it is that value | every field |
| `notEquals` | it is anything else | every field |
| `isIn` | it is any one of those | every field |
| `isEmpty` | nothing was submitted for it | every field |
| `isNotEmpty` | something was | every field |
| `isAtLeast` | it is that or after — **inclusive** | ordered |
| `isGreaterThan` | it is strictly after | ordered |
| `isAtMost` | it is that or before — **inclusive** | ordered |
| `isLessThan` | it is strictly before | ordered |
| `isBetween` | it is within both — **inclusive at both ends** | ordered |
| `contains` | its text holds that text | text |
| `matches` | its text matches that pattern | text |

**A field offers only what its value can answer**, and `Field::when()` is what says so. There are
four matchers, one per capability set, and a field's declaration picks one:

| Matcher | Fields |
| --- | --- |
| [`Matcher\Basic`](../src/Rule/Matcher/Basic.php) | Address, Boolean, Collection, CreditCard, File, Password |
| [`Matcher\Ordered`](../src/Rule/Matcher/Ordered.php) | Money |
| [`Matcher\Text`](../src/Rule/Matcher/Text.php) | EmailAddress, Enum, Name, PhoneNumber, Text, Uri, Uuid |
| [`Matcher\OrderedText`](../src/Rule/Matcher/OrderedText.php) | Number, Date, DateTime, Time, Duration, Slot |

So `$notes->when()->isAtLeast(3)` is a **call to a method that is not there** — absent from
completion, refused by PHPStan, fatal at runtime. That is the difference between this and one
matcher with a `mixed` bound, which can only refuse the same mistake once the rule is being added.

Which set a field gets follows from its value: *ordered* means the value implements
[`Comparison\Comparable`](../src/Comparison/Comparable.php), *text* means it is `Stringable`. A
test asserts every field's declaration against its value's actual capabilities, so the twenty
one-line declarations cannot drift.

`Password` and `CreditCard` have no string form **on purpose**, so neither can be pattern-matched
by a rule — a rule reading the text of a secret should be hard to write by accident. They are
the only two, and the reason is that specific one rather than "the value is internal".

`$schema->when('age')` still works, for a field named by string or a scope pointing at a part. It
cannot resolve a type, so it answers with all twelve and leans on the check that runs when the
rule is added.

The five ordered matchers are `Comparable::compareTo()` and one question put to the `Order` it
returns, so a new orderable value type gets all five without touching them. `isBetween` is
inclusive because it *holds* an `isAtLeast` and an `isAtMost` and asks both — inherited rather
than chosen, so it cannot drift from theirs.

**`contains` is text only.** A collection's rows are records, and `contains('SKU-1')` has no
honest reading over a record — the needle would have to name a field as well as a value.

**`isEmpty` is not `equals(null)`.** A null expectation means the field's *authored default*,
deliberately, so on a field with one they ask different questions.

### The outcomes

There is one: the field, configured. `then()` and `else()` take a field you have put through its
own withers, and the rule records the **difference** between it and the one on the schema.

```php
->then($terms->makeRequired()->mustBeAccepted())
->then($discount->maxValueOf(50))
```

So every configuration method a field has is already a rule outcome, including on a field type
this library has never heard of — there is no `thenRequire()` and no list of outcome classes to
extend. Storing the difference rather than the field is what makes two rules touching one field
merge instead of clobbering, and what makes an outcome serialisable.

**A map merges by entry.** A property keyed by name, such as `Money::$minAmounts`, is stored as
a `Rule\Outcome\MergePatch` of the entries the rule changed, and laid over the field as it
stands. So one rule raising the AUD minimum and another raising the USD minimum both hold:

```php
$deposit = $schema->createMoneyField('deposit', ['AUD' => 2, 'USD' => 2])->minAmountOf('AUD', '10.00');

->then($deposit->minAmountOf('AUD', '20.00'))   // changes: {"minAmounts": {"AUD": "20.00"}}
->then($deposit->clearAllowedCurrencies()->allowCurrencies(['NZD']))
// changes: {"allowedCurrencies": {"AUD": null, "USD": null, "NZD": 2}, "minAmounts": {"AUD": null}}
```

In a document that is a JSON Merge Patch (RFC 7386): an entry taken out is written as `null`. A
list, such as `allowedCountries`, has no names to merge by, so it is still replaced whole and the
later rule's list wins.

`thenIgnore()` is the one named verb left, because ignoring is about a *request* — the input never
reaches the field — rather than about the definition, so no wither expresses it.

**An expectation can be another scope**, which is what lets a rule compare two fields:

```php
$schema->when(ValueScope::of('shipping'))->equals(ValueScope::of('billing'));

$schema->when(ValueScope::of('shipping', Address\Part::Country))
    ->equals(ValueScope::of('billing', Address\Part::Country));
```

**A collection's rows are addressable by name** — see [reaching into a collection](#reaching-into-a-collection)
below. They were not, while a row could be positional: which row `0` is depended on what was
submitted, so a stored rule naming one meant a different row on a different request. Rows are named
now, and a name means the same row every time.

### Scopes reach properties, never methods

A property scope addresses a **public property**, and every public property is addressable with no
exceptions list. That is a real versioning commitment: renaming `Text::$minLength` breaks any
stored rule addressing `#/fields/x/minLength`. It is also why the three surfaces are named
consistently — the property *is* the API.

<a id="reaching-into-a-collection"></a>

### Reaching into a collection

The four scopes above are a **tail** — the field, one of its properties, its value, or one part of
that value. A collection lets the same four be rooted somewhere else, so a row's field is addressed
exactly the way a top-level field is:

| Rooted at | Reaches |
| --- | --- |
| `#/fields/<f>/…` | a field the schema holds |
| `#/fields/<c>/value/<row>/<tf>/…` | one named row of collection `<c>` |
| `#/fields/<c>/value/*/<tf>/…` | every row, as a column |
| `#/fields/<c>/template/<tf>/…` | the template, row-agnostic |

So, in full:

```
#/fields/attendees/value/alice/email                 the field in that row
#/fields/attendees/value/alice/email/minLength       its effective definition
#/fields/attendees/value/alice/email/value           what that row was given
#/fields/attendees/value/alice/addr/value/country    one part of that
```

**A row field is a field**, which is why the trailing `value` is there: it has a definition *and* a
value, so it needs the same distinction `#/fields/x/value` and `#/fields/x/minLength` have always
had. Per-row rules make that a real difference rather than a theoretical one — `guardian.optional`
genuinely differs between one row and the next.

**A row is named, never positional.** A key is held to the same pattern as a field name — letters,
digits, `_` and `-`, never starting with a digit — so a positional list is refused outright. That is
what removes the need to escape anything (a name cannot contain `/`) and what leaves `*` free to
mean every row.

**A row's existence is not checked when the rule is written.** Everything the schema knows is —
that the field is a collection, that the template holds that field, that the part exists — but which
rows were submitted is a fact about a request. A rule naming a row that never arrives simply does
not fire.

`#/fields/<c>/template/<f>/value` raises: the definition is row-agnostic and a value is not, so it
names no row to read. Use `*` to ask about all of them.

### Asking about rows collectively

A column resolves to one value per row, so a question put to it needs to say how many must match:

```php
$lines->whereAny('sku')->equals('HAZMAT')->then($declaration->makeRequired());
$lines->whereEvery('kind')->equals('digital')->then($shippingAddress->makeOptional());
```

`whereAny()` and `whereEvery()` hand back the **template field's own** matcher, so a row field offers
only the questions its value can answer — `whereAny('qty')` on a number has `isGreaterThan` and
`whereAny('sku')` on text does not.

The quantifier belongs to the question, not the address: both spell the same scope, and it serialises
on the condition. On an empty collection they read the standard way — "any of nothing" is false,
"every one of nothing" is true.

### Rules that apply to one row

A schema rule speaks about the list; a **row rule** speaks about one row:

```php
$attendees = $schema->createCollectionField('attendees', $age, $guardian)
    ->forEachRow($age->when()->isLessThan(18)->then($guardian->makeRequired()));
```

A row rule's field set *is* the template, so it is written like any other rule — `$age->when()` means
"this row's age" — and needs no scope vocabulary of its own. Each row is judged against its own copy
of the template, so a rule that fired for one row has said nothing about the next, and the authored
template is never written to. A row rule may only reach fields the template holds; changing anything
outside the collection is a schema rule's job.

## What raises, and what does not

A **validation failure is not an exception.** It is a fact about a request — someone typed
something — and it arrives on the result, where it can be shown to them. Nothing in this library
throws because a form was filled in wrongly.

What throws is a mistake in *your code*: a field configured so that it can never accept anything,
a rule naming a field that is not on the schema, a default the field that declares it would
reject. Nearly all of those are found where they are written, at boot, rather than on the request
where they would have done damage — because most of them have no symptom on a request. A rule
that cannot fire raises nothing and looks exactly like a rule whose condition never held.

**One of them can only be found on a request**, and it is the exception to the shape of this
section rather than to its rule. `Exception\BrokenInputContract` fires when a record carries a key
its value does not declare — `ammount`, or a part renamed out from under a port. That is a mistake
in code, not a form filled in wrongly: keys are the schema's vocabulary rather than anybody's
data, and something always maps a payload onto them. There is simply no record to inspect at boot,
so the earliest it can be caught is the first request that carries one. It is still not a
validation failure, and still not something to show a submitter.

Every one of them implements `Meraki\Schema\Exception`, so one `catch` covers the library:

```php
try {
    $schema = $build();
} catch (\Meraki\Schema\Exception $e) {
    // a mistake in how the schema was written
}
```

Each also extends the SPL class it would otherwise have been, so `catch (InvalidArgumentException)`
still works and is what a framework's error handler will already be doing.

| Class | Extends | Raised when |
| --- | --- | --- |
| `Exception\InvalidFieldName` | `InvalidArgumentException` | a name cannot be used — empty, or not a valid identifier |
| `Exception\DuplicateFieldName` | `InvalidArgumentException` | two fields on one schema share a name |
| `Exception\UnknownField` | `InvalidArgumentException` | something names a field the schema does not hold |
| `Exception\InvalidScope` | `InvalidArgumentException` | a path does not address anything: a bad prefix, a part on a field that has none |
| `Exception\InvalidConfiguration` | `InvalidArgumentException` | a wither is handed something the field could not hold — a minimum past its maximum, a bound in a currency the field does not take |
| `Exception\InvalidDefault` | `InvalidArgumentException` | an authored default fails the very field that declares it |
| `Exception\InvalidConstraint` | `InvalidArgumentException` | a constraint is nameless or repeats a name, so its result could not be looked up |
| `Exception\InvalidRule` | `InvalidArgumentException` | a rule could not do what it says — see [Writing a rule](#writing-a-rule) |
| `Exception\IncomparableValues` | `InvalidArgumentException` | two values are put in an order that does not exist: a duration against a date, money across currencies |
| `Field\MalformedValue` | `InvalidArgumentException` | a value object is handed input it cannot represent. Caught on the request path and reported as an unreadable value; only an authored default lets it out |
| `Exception\BrokenInputContract` | `InvalidArgumentException` | a record carries a key its value does not declare. **Not** caught on the request path — see above, and [EXTENDING.md](EXTENDING.md#if-you-are-writing-a-port) for what a port does with it |
| `Exception\IncompleteRule` | `LogicException` | a draft is asked for a rule before it says what happens |
| `Exception\NothingToValidate` | `LogicException` | a schema with no fields is validated |
| `Exception\IncompleteVocabulary` | `LogicException` | a field type cannot be built from a name alone, so the message vocabulary cannot list its keys |
| `Exception\InputTypeNotRegistered` | `RuntimeException` | a port hands over a type nothing knows how to read |
| `Exception\InputTypeConversionFailed` | `RuntimeException` | it knows how and the conversion did not work |
| `Message\Mf2\NoSuchPack` | `InvalidArgumentException` | a language pack is not where the provider was told to look |
| `Message\Mf2\BadResource` | `InvalidArgumentException` | an `.mfr` file cannot be read as one — names the file and the line |
| `Message\Mf2\BadMessage` | `InvalidArgumentException` | a message in a file that parsed will not render — see [MESSAGES.md](MESSAGES.md) |

The `Invalid*`/`Incomplete*` split is the ordinary one. An `Invalid*` is a bad *value*: something
was handed over that cannot be used. An `Incomplete*` is a bad *sequence*: every value involved is
fine, and the calls were made in an order that cannot work.

**Messages are for whoever wrote the code, and are not translated.** They name what was given, what
was expected, and usually the call to make instead. Translation belongs to the request path, where
the reader is someone filling in a form — see [MESSAGES.md](MESSAGES.md).

## What was removed, and why

| Gone | Why |
| --- | --- |
| `Composite` | A field made of other fields with exactly one of each — which is a collection of length one, so it earned its own type only by being less general. `Address`, `Money` and `CreditCard` each hold one value object instead. |
| `Variant` | A union type, whose only use anywhere was making `Password` and `Passphrase` appear as one field. Those merged. It can come back if a real union turns up. |
| `Passphrase` | Absorbed into `Password`. Most people do not know the difference, current guidance treats both as one thing, and the only real distinction was how strength is measured — which is now `minStrengthOf()`. |
| `Placeholder` | A spacer with no meaning of its own. Pure presentation. |
| `AtomicMultiValue` | See [Everything stays singular](#everything-stays-singular). |
| The `type` constraint | "Is this the right kind of thing" is the *shape*, asked before the constraints and reported separately. Listing it among them is what let it be mistaken for one. |
| `transformed` | The parsed value is already the typed value. Every field parses to a value object this library defines, so there is no second property to populate. |
| `pairWith()` | A field method that added another field to the schema and registered rules — every part of it a schema operation wearing a field's clothes. It needed a back-reference from field to schema, which was a defect in its own right. |
| Presets | `Password::strong()` and friends were never built. A preset is a named bundle of calls an author can write themselves; naming the bundles before there is usage to name them from is how you get `moderate()` with nobody able to say what it means. |

