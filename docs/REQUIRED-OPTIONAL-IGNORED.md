# Required, optional, ignored

On any one request, a field is exactly one of three things:

| | Shown to the user | If something is given | If nothing is given |
| --- | --- | --- | --- |
| **Required** | yes | it must pass its shape and every constraint | the field fails as `missing` |
| **Optional** | yes | it must pass its shape and every constraint | the field is skipped, and passes |
| **Ignored** | no | it is discarded, and judged on nothing | the field is skipped, and passes |

Required and optional are about **what must be given**. Ignored is about **whether anything is
wanted at all**. That is why ignoring does not care whether the field is required or optional.

**Nothing** is `null`, or — for a value made of parts — a record with none of them in it: `{}`, or
every part `null`. A JSON client that sends an untouched address either way has given nothing, and
a prefill or the default stands in for it as it would for `null`. A part sent as `''` was given.

## Required

Something must be given, and it must pass the field's shape and every constraint. Every field
starts out required.

## Optional

Something may be given. If it is, it is held to exactly the same standard as a required field: its
shape and every constraint. An optional field is not a looser field. It is one where nothing is an
acceptable answer.

```php
$schema->createTextField('nickname')->makeOptional()->minLengthOf(2);
```

Leave `nickname` empty and it passes. Send `"x"` and it fails `minLength`.

## Ignored

Not shown, not collected, and if anything is collected and sent anyway, nothing is done with it.
The value never reaches the field, and the field is judged on nothing: its shape and every
constraint are skipped. This holds **whether the field is required or optional**. A required field
a rule ignored does not fail as missing, and a stale value cannot fail the form.

Ignoring is about one request, not about the field's definition, so a rule does it:

```php
$schema->addRule($method->when()->equals('phone')->thenIgnore($email));
$schema->addRule($method->when()->equals('phone')->elseIgnore($phone));
```

### Don't make it optional first

```php
// Unnecessary: makeOptional() adds nothing here
->then($email->makeOptional())->thenIgnore($email)

// Enough
->thenIgnore($email)
```

Pairing the two was needed when an ignored field was still judged as empty, so an ignored required
field failed as missing. It still works, but it says something untrue: that the field may be
answered.

## Which one to use

Ask what you would do with an answer.

- **You need it**: required.
- **You would keep it if given**: optional.
- **You would throw it away**: ignored.

**Choosing a contact method.** You store one way to reach someone, the one they chose. The other is
not optional, because you would not keep it if they filled it in. It is ignored:

```php
$schema->add(
    $method = $schema->createEnumField('contact_method', ['email', 'phone']),
    $email = $schema->createEmailAddressField('email_address'),
    $phone = $schema->createPhoneNumberField('phone_number'),
);

$schema->addRules(
    $method->when()->notEquals('email')->thenIgnore($email),
    $method->when()->notEquals('phone')->thenIgnore($phone),
);
```

Both fields stay required. Choosing email requires the email address and leaves out the phone
number entirely: it is not drawn, and anything left in it is discarded.

## In the resolution document

Each entry says which of the three the field was on this request:

| | `field.optional` | `ignored` | `status` when nothing was given |
| --- | --- | --- | --- |
| Required | `false` | `false` | `failed` (`shape: "missing"`) |
| Optional | `true` | `false` | `skipped` |
| Ignored | either | `true` | `skipped`, with `given: null` and `source: "none"` |

An empty optional field and an ignored field both read `status: "skipped"`. Only `ignored` tells
them apart: one may be answered, the other is not wanted. A reader that only checks pass or fail
needs nothing more, and one that draws a form leaves out every entry marked `ignored`.

`field.optional` is the definition **as the rules left it**, so a field a rule made optional reads
as optional here. `ignored` is never part of the definition. It is a fact about this request.

## What a form does with each

[`meraki/schema-html`](https://github.com/merakiframework/schema-html) draws from the resolution:

- **Required**: drawn with `required`.
- **Optional**: drawn.
- **Ignored**: not drawn.
  - A group, or a wizard step, whose every field was ignored is not drawn either.
  - An answer the browser still sends is dropped from what the host saves (`Submission::withoutIgnored()`).
  - A wizard drops it from the answers so far as soon as it is ignored.

## Parts of a value

A value with parts, such as an address or a card, says the same three words of each part:

| | If the part is given | If it is not |
| --- | --- | --- |
| **Required** | it is judged | the field fails on `<part>Required`, such as `postalCodeRequired` |
| **Optional** | it is judged | nothing is said about it |
| **Ignored** | it is thrown away before the value is read, and judged on nothing | nothing is said about it |

An ignored part is thrown away even if what was sent in it could not have been read, so a part
nobody wanted can never make the value unreadable.

### Where each part's presence comes from

In order, the first that has something to say:

1. **Whether the part is essential.** An address's country, a card's number and expiry, and
   every part of an amount of money, a phone number and a file. The value is not that kind of
   value without them, so they are always required, and nothing can say otherwise. One that is
   not given leaves half a value: the shape is `incomplete` and names the part, rather than a
   `<part>Required` constraint failing, and nothing else is judged until it arrives. A file has
   no half: its parts come from whatever received the upload, so a missing one is unreadable.
2. **A rule**, for one request.
3. **The author**, with `makePartRequired()`, `makePartOptional()` or `ignorePart()`.
4. **The kind of value.** For an address, the country's own format: a part it requires is
   required, a part it has a place for is optional, and a part it has no place for is ignored.
   `minPrecisionOf()` makes a required part below the floor optional instead. For a card, the
   name and the security code are optional.

```php
$home = $schema->createAddressField('home', ['AU', 'NZ']);

$home->presenceOf(Address\Part::PostalCode, 'AU');        // Required
$home->presenceOf(Address\Part::DependentLocality, 'AU'); // Ignored: Australia has no place for it
$home->presenceOf(Address\Part::DependentLocality, 'NZ'); // Optional
$home->presenceOf(Address\Part::DependentLocality);       // null: it depends on the country
```

### For one country

What the author says holds for every country. To say something about one, write a rule on the
address's own country. An Australian form recording a local government area such as Lake
Macquarie, which Australia's postal format has nowhere to put:

```php
$schema->addRule(
    $schema->when(ValueScope::of('home', Address\Part::Country))->equals('AU')
        ->then($home->makePartOptional(Address\Part::DependentLocality)),
);
```

Two rules that say something about different parts both apply.

### In the resolution document

Each entry for a field with parts says how present each part was on that request:

```json
"parts": {"street": "required", "dependent_locality": "optional", "locality": "required",
          "subdivision": "ignored", "postal_code": "required", "country": "required"}
```

`null` means it depends on something nobody has given yet: an address's country, when the field
allows more than one and none was picked. A form draws a box for each part that is required or
optional, leaves out each that is ignored, and decides a `null` part for itself, for example by
drawing it if any allowed country uses it.
