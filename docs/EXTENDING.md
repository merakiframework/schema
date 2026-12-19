# Adding your own field type

A field type defined outside this package is not a second-class one. There is no registry to add
to, no factory to teach, and no interface list to update — you write a class, and everything the
built-in fields get, yours gets.

This page is the whole of what that takes. The example below is
[`examples/custom-field.php`](../examples/custom-field.php), which runs in CI — documentation that
does not run is worse than none, because it is confidently wrong.

## A worked example

An ISBN field. Sixty lines, in your own namespace, touching nothing in `meraki/schema`:

```php
namespace Acme;

use Acme\Isbn\Check;
use Acme\Isbn\Value;
use Meraki\Schema\AtomicField;
use Meraki\Schema\Field\Constraint;
use Meraki\Schema\Field\MalformedValue;
use Meraki\Schema\FieldName;
use Meraki\Schema\Rule\Matcher;
use Meraki\Schema\ValueScope;

final readonly class Isbn extends AtomicField
{
    public bool $thirteenOnly;

    public function __construct(public FieldName $name)
    {
        parent::__construct();

        $this->thirteenOnly = false;
        $this->constraints = $this->defineConstraints();   // last: it reads the above
    }

    /** Configuration is a wither: it hands back a copy, and the caller keeps it. */
    public function thirteenDigitsOnly(): static
    {
        return $this->with(['thirteenOnly' => true]);
    }

    /** Which questions a rule may ask. An ISBN has text and no order. */
    public function when(): Matcher\Text
    {
        return new Matcher\Text(ValueScope::of($this->name));
    }

    protected function parse(mixed $value): Value
    {
        if ($value instanceof Value) {
            return $value;
        }

        if (!is_string($value)) {
            throw MalformedValue::of(Value::class, 'an ISBN is submitted as a string');
        }

        return new Value($value);
    }

    protected function defineConstraints(): Constraint\Set
    {
        return new Constraint\Set(
            // Returning null from a check means "nothing was asked", so it reports Skipped
            // rather than passing vacuously.
            new Constraint(
                Check::Isbn13,
                fn(Value $v): ?bool => $this->thirteenOnly ? strlen($v->isbn) === 13 : null,
                $this->thirteenOnly,
            ),
        );
    }
}
```

its checks, one case per constraint — the value is the name a verdict reports under and a
language pack words it by, the case is what code names it with:

```php
namespace Acme\Isbn;

use Meraki\Schema\Field;

enum Check: string implements Field\Check
{
    case Isbn13 = 'isbn13';

    public function part(): null     // an ISBN is one thing; a check about a part names it
    {
        return null;
    }
}
```

and its value:

```php
namespace Acme\Isbn;

use Meraki\Schema\Comparison\Equality;
use Meraki\Schema\Field\ParsedValue;

final readonly class Value implements ParsedValue
{
    public function __construct(public string $isbn)
    {
    }

    public function equals(Equality $other): bool
    {
        return $other instanceof self && $this->isbn === $other->isbn;
    }

    public function __toString(): string
    {
        return $this->isbn;
    }
}
```

That is it. Use it like any other field:

```php
$schema->add((new Isbn(new FieldName('isbn')))->thirteenDigitsOnly());
```

## What you get without asking

| | |
| --- | --- |
| **Immutability** | `AtomicField` is `readonly`, and `readonly` is inherited both ways — your field is sealed whether or not you thought about it |
| **Copy-on-change** | `with()` is what a wither calls; it clones, rebuilds the constraints, and re-checks the default |
| **Shape vs constraint** | a value that cannot be read is *unreadable*, and the constraints are skipped rather than failed |
| **Missing vs unreadable** | two different sentences, kept apart on the result |
| **Defaults** | `defaultsTo()` is checked where it is written, against your constraints |
| **Prefill** | submitted beats prefilled beats default, and the result says which won |
| **Rules and scopes** | your field can be a rule's subject, and every public property is addressable |
| **The result shape** | `given`, `value`, `source`, `shape`, one verdict per constraint |
| **Messages** | `$result->messages` works for your field the moment a pack has wording for it — see below |
| **Rule outcomes** | every wither you write is one: `then($yours->thirteenDigitsOnly())` needs nothing registered |

The default check is the one worth dwelling on, because it catches a mistake you did not write
the guard for:

```php
(new Isbn(new FieldName('isbn')))->defaultsTo('0306406152')->thirteenDigitsOnly();
// InvalidDefault: The default for "isbn" does not satisfy its own "isbn13" constraint.
```

Configuration arrives in any order, so a default set *before* the constraint that rejects it has
to fail on the later call. Every wither funnels through `with()`, which is what makes that work
for a field its author never anticipated.

### Your field's messages

Nothing to register. A language pack looks up your constraint under your field's kind — its class's
short name, kebab-cased, the way the shipped fields are named (`credit-card`, `date-time`) — and
falls through to the generic rung:

```
isbn.isbn13      # wording for your field in particular
isbn13           # wording for that constraint wherever it appears
```

So a field of yours reusing `minLength` gets the published sentence for free, and a constraint only
you have needs a line somewhere before it says anything. That line can go in your own directory laid
over the published pack, which is what `Mf2Provider::withPack()` is for — a later pack overrides an
earlier one entry by entry, so you are not forking anybody's English to add one sentence.

There is deliberately no walk up the parent classes. A field extending `Text` does not thereby mean
what `Text` means, and inheriting its wording would be a confident guess rather than a translation.

If your value implements `HasParts`, your messages group by part with no further work —
`Message\Set` reads the parts off the class, so `$messages->forPart(Isbn\Part::Checksum)` works for
a field this library has never heard of. See [MESSAGES.md](MESSAGES.md).

## The five things you must get right

**1. Constructor order.** `parent::__construct()` first, then your own properties, then
`$this->constraints = $this->defineConstraints()` last — because the constraints are built *from*
those properties. `Api\SealedFieldTest` checks this for every field, including yours if you add it
to the sweep.

**2. Your value's constructor enforces its own invariant.** It takes what the *field* accepts —
a string for a string-shaped field, the parts themselves for one with named parts — checks it,
canonicalises where a standard says two spellings are one thing, and raises
`Field\MalformedValue` for anything that is not one of these at all. A record is read by the
value's input, below, which hands the constructor typed parts.

That is not ceremony. An invariant your `equals()` relies on has to be enforced where the value
is built, or a value constructed directly compares unequal to the same thing a field parsed.
That was a live bug here before this rule existed.

**Shape, never constraints.** Raise for what is not an ISBN; do not raise for an ISBN the field
happens to disallow. A constraint failure names the check and the limit, and an unreadable value
names neither — so moving a constraint behind the exception turns a precise answer into a blank
one.

**3. `parse()` narrows and hands over, and writes no try/catch.** It returns your value or
raises; there is no `null`. Whether a refusal is absorbed or raised is the *lifecycle's*
decision — caught on a request and reported as an unreadable shape, raised for a bad
`defaultsTo()` so the author reads the reason. A field that decided this for itself would report
a bad default as a silent null where its neighbours raised.

```php
protected function parse(mixed $value): Value
{
    if ($value instanceof Value) {
        return $value;
    }

    if (!is_string($value)) {
        throw MalformedValue::of(Value::class, 'an ISBN is submitted as a string');
    }

    return new Value($value);
}
```

The narrowing is the only part that has to be here: a request can submit anything, and handing
an array to a `string` parameter raises a `TypeError`, which is not what a lifecycle catches.

**4. Configure with withers, never setters.** `return $this->with([...])`, and the caller keeps
the copy. Writing to a field is a fatal. This is also what makes your field usable as a rule
outcome for free — see below.

A rule records which properties your withers changed, and how depends on the property's shape.
An array keyed by name, like `Money::$minAmounts`, is recorded as the entries that changed, so two
rules setting different keys both hold. Never store null as one of its values, since a null entry
means "taken out". A list is recorded whole, and so is anything else.

**5. `when()` says which questions a rule may ask.** The one member you have to declare that
cannot be derived for you:

```php
public function when(): Matcher\Text
{
	return new Matcher\Text(ValueScope::of($this->name));
}
```

Pick by what your *value* can answer — ordered if it implements `Comparable`, text if it is
`Stringable`:

| Return | When your value is | Adds |
| --- | --- | --- |
| `Matcher\Basic` | neither | — |
| `Matcher\Ordered` | `Comparable` | `isAtLeast` and the other four |
| `Matcher\Text` | `Stringable` | `contains`, `matches` |
| `Matcher\OrderedText` | both | all twelve |

Declaring less than your value can do is the mistake to avoid, and it is quiet: the field
works, it just silently offers fewer questions than it could. Declaring *more* is loud, since
the matcher will hand a value with no order to a comparison. A test in this repository checks
every shipped field against its value's capabilities, and adding yours to that sweep is the
cheapest way to keep the two in step.

## Values, and what they must answer

Every value implements [`Field\ParsedValue`](../src/Field/ParsedValue.php), which extends
[`Comparison\Equality`](../src/Comparison/Equality.php) — so it answers `equals()`.

That is not ceremony. Everything downstream eventually asks whether two values are the same: a
collection deciding whether two rows repeat, a rule deciding whether a field holds what it is
asking about. Without it the answer comes from PHP's `==`, which compares two objects property by
property — reading the *private layout* of whatever class you returned.

Two optional interfaces:

- [`Comparison\Comparable`](../src/Comparison/Comparable.php) — `compareTo(): Order`, if your
  value has an order. Numbers, dates and durations do; addresses and phone numbers do not.
  Implementing it is the whole of what `isAtLeast` and its four siblings need — they are
  written once against the interface, so your field gets them by saying `Matcher\Ordered`.
- `Stringable` — if your value has one canonical text form, which is what `contains` and
  `matches` read. Leave it off where there should not be one: `Password\Value` and
  `CreditCard\Value` have no `__toString()` precisely so that no rule can read a secret.
- [`Field\HasParts`](../src/Field/HasParts.php) — if your value is made of named parts, so a rule
  can address one: `#/fields/isbn/value/registrant`. Name the parts with a string-backed enum
  implementing [`Field\Part`](../src/Field/Part.php), using [`Field\NamesParts`](../src/Field/NamesParts.php),
  and return it from `partType()`. Each case's value is the key your record is submitted with.
  `isEssential()` says whether the value is that kind of value at all without the part; a
  resolution reports an essential part as required. `orderedAs()` is `null` unless the part has
  an order. If it does, name a class implementing [`Field\OrderedPart`](../src/Field/OrderedPart.php)
  and hand that type from `parts()`: a rule reads its expectation into it, so `isAtLeast()` of
  the part compares like with like, and refuses an expectation it could never hold.
- [`Field\Input`](../src/Field/Input.php) — beside a value with an essential part, for the
  record it is read from. See [half a value](#a-value-that-can-arrive-half-there).
- [`Field\HasPartPresence`](../src/Field/HasPartPresence.php) — on the *field*, if its author
  may make some parts required, optional or ignored. Hold what they said in a
  [`Field\PartPresence`](../src/Field/PartPresence.php) property named `partPresence` and answer
  `presenceOf()`, and the resolution writes each part's presence. A field with parts that does not
  implement it reports every part that is not essential as `null`, for "it depends".
- [`Field\KeyedMap`](../src/Field/KeyedMap.php) — on a configuration value that is an object
  holding entries by name. A rule changing one entry then changes only that entry, as it does for
  an array keyed by name.

### A value that can arrive half there

A value with an essential part is not that value without it: money with no amount is not money.
So the value's constructor takes the essential parts as non-nullable arguments, and a record
somebody submitted is read by an input beside it, which implements
[`Field\Input`](../src/Field/Input.php):

- `from(object $record)` reads each part. A part that was sent and cannot be read raises
  `MalformedValue`, as a value would, and the shape is `unreadable`. A part that was not sent, or
  was sent as `null`, is held as `null`.
- `$missingParts` lists the essential parts that are `null`, in the order the enum declares them.
- `$violations` holds one `Field\Violation` per missing part, naming that part's `*Required` case
  of your `Check` enum. A language pack words it like any check.
- `$value` is your value once nothing is missing, and `null` until then.
- `of(Value $value)` wraps a whole value, so a field handed one reads it the same way.

The input implements `HasParts` too, so a rule about one part reads it from half a value.

`parse()` then returns the input rather than the value:

```php
protected function parse(mixed $value): Isbn\Input
{
    if ($value instanceof Isbn\Value) {
        return Isbn\Input::of($value);
    }

    if (!is_object($value)) {
        throw MalformedValue::of(Isbn\Value::class, 'an ISBN is submitted as a record of its parts');
    }

    return Isbn\Input::from($value);
}
```

The lifecycle does the rest. An input missing a part makes the shape `incomplete`, naming the
parts, and no constraint runs. A complete one hands `$value` to the constraints. A default or a
prefill that is half a value is refused, and so is a rule expecting one.

Leave the input out when a missing part should be unreadable instead. `File` has none: its parts
are one upload's metadata, filled in by whatever received the upload, so a part missing there
means the port went wrong, not that somebody left a box empty.

## Wiring it in

**Building.** There is no extension point on `Field\BuildsFields`, so build yours directly:

```php
$schema->add((new Isbn(new FieldName('isbn')))->thirteenDigitsOnly());
```

If your field needs a clock or the schema's country list, `BuildsFields::$clock` and
`$defaultCountries` are `protected` — use the trait in your own builder and they are yours. A field
that asks what *day* it is also needs `BuildsFields::$timeZone`, which is public to read.

**Rules.** Nothing to do. Your field is a rule subject already.

**Writing it down.** A field type of your own has no form in the JSON document, and writing a schema
that holds one raises `Exception\Unwritable`. That is deliberate: the format describes the types
this library ships, so a reader in any language knows every type it can meet, and a document is
never written that no reader could rebuild. A schema you only validate in PHP is unaffected. The
same holds for a result: a resolution writes each field in the document format, so one holding
your field raises the same exception.

**Secrets.** If your field takes one, override `redact()` and return only what may be repeated
outside the request — `null` if nothing. The trait repeats everything, which is right for an ISBN
and wrong for a PIN.

**Rendering.** `meraki/schema-html` dispatches per type, so a type it has never heard of needs a
case registering with it. `registerFieldRenderer()` is the documented hook.

## If you are writing a port

A port is whatever turns a payload into the records this library validates — a form handler, a
JSON controller, a queue consumer, a CLI. One rule governs all of them.

### Map; do not forward

Take the keys you know out of the payload and build the record from them. A record carrying a key
its value does not declare raises `Exception\BrokenInputContract`, and `validate()` stops.

```php
// No. The remote party now co-authors your key vocabulary, and its typo is your exception.
$schema->validate(json_decode($request->getBody()));

// Yes. You decide what the keys are, which is the whole job.
$body = json_decode($request->getBody());
$schema->validate((object) [
    'price' => (object) ['currency' => $body->price->currency, 'amount' => $body->price->amount],
]);
```

This is not about untrusted input in particular. A stale internal mapping raises the same way, and
that is the point: the keys are the schema's vocabulary rather than anybody's data, so a key
nobody declared is always a mistake in code. A submitter can be wrong about a *value* — that is
reported as a verdict, in their language, and nothing raises.

### Decide what the exception means in your protocol

This library deliberately does not. It cannot see whether the record was built by your own
mapping layer, by a third-party client, or by a producer three services away, and those want
different answers:

| What built the record | A reasonable port response |
| --- | --- |
| your own mapping layer | let it surface — it is a bug, and a 500 is honest |
| a client of your public API | `400`, naming `$broken->unknownKeys` |
| a producer on a queue | dead-letter it and alert; two deployments disagree |

`$broken->unknownKeys` is a `list<string>` and `$broken->valueClass` names what refused them, so
none of that needs the message parsed.

### Do not pass your platform's upload struct through

`File` takes a name, a type and a size. PHP's `$_FILES` entry also carries
`tmp_name`, `error` and `full_path`; those describe how one language's web SAPI received an
upload, which is not a fact about the file and means nothing to a port in another language.
Hand over the three — or, when the transfer failed, `Field\Unreceived::oversized()` or
`::interrupted()`, which say what happened in words any port can use.

**Hand over the type the file's bytes show, never the one the client claimed.** The core does not
open files (see `File\Value`), so a port that forwards the multipart `Content-Type` makes
`allowTypes()` check a string the sender chose: a page renamed `photo.png` passes as a PNG. Read
the type from the bytes with your platform's sniffer — `finfo` in PHP — and hand over
`application/octet-stream` when they cannot be read, so no type list accepts the file by
accident. `meraki/schema-html`'s `Input` does this for you from 1.1.0.

## What you cannot do

**Add a constraint to a built-in field.** Every field is `final readonly` and
`defineConstraints()` is `protected`, so adding "not a reserved word" to `Text` means
reimplementing `Text`. Tracked in [ROADMAP.md](ROADMAP.md).

**Add a verb to the fluent matcher.** The matcher sets are `final`, so the sentence is closed.
You can write a `Rule\Condition` of your own and wrap it — `new Rule\Draft(new MyCondition(...))`
— so the engine is open even though the sentence is not.

**Reach into a part of a part.** A scope addresses a field, one of its public properties, one
part of a structured value, or a named row of a collection — but not a part of a part. Widening
that is additive, so nothing you store today changes meaning if it lands.

Reaching into a **collection row** used to be on this list and is not any more: rows are keyed by
name, so `#/fields/attendees/value/alice/email/value` means the same row on every request. It was
positional indices that could not be stored, not rows.
