# Required, optional, ignored

On any one request, a field is exactly one of three things:

| | Shown to the user | If something is given | If nothing is given |
| --- | --- | --- | --- |
| **Required** | yes | it must pass its shape and every constraint | the field fails as `missing` |
| **Optional** | yes | it must pass its shape and every constraint | the field is skipped, and passes |
| **Ignored** | no | it is discarded, and judged on nothing | the field is skipped, and passes |

Required and optional are about **what must be given**. Ignored is about **whether anything is
wanted at all**. That is why ignoring does not care whether the field is required or optional.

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

A field with parts, such as an address, a phone number or an amount of money, has parts that are
needed, wanted or not wanted too. Today those are decided for you:

- **Which parts an address uses**, and which it requires, come from the country's published
  format. An Australian address uses `street`, `locality` (the suburb), `subdivision` and
  `postal_code`, but not `dependent_locality`.
- **`minPrecisionOf()`** lowers how far down that list a field insists on, and that is all an author
  can change.
- **A part the country does not use fails if sent** (`dependentLocalityUsed`), rather than being
  ignored.

So an Australian form cannot yet ask for a `dependent_locality`, for example to record a local
government area such as Lake Macquarie. Nor can a rule require one part, make it optional or ignore
it. Giving parts the same three words, with the country's format as the default, is planned. See
[ROADMAP.md](ROADMAP.md#feature-releases).
