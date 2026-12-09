# Documentation

Start with [the README](../README.md) if you have not already — it covers installing, a first
schema, and reading a result.

## If you are deciding whether to use this

| | |
| --- | --- |
| [COMPARISON.md](COMPARISON.md) | How it compares to `symfony/validator`, `symfony/form`, `nette/forms`, Laravel, `respect/validation`, `cuyz/valinor` and `opis/json-schema` — including where each of them is the better choice |
| [DESIGN.md](DESIGN.md) | The decisions that shape everything else, and what each one costs. Mostly refusals |
| [LIMITATIONS.md](LIMITATIONS.md) | What is still wrong or absent, with reproducers you can run |
| [ROADMAP.md](ROADMAP.md) | What is planned, and what is deliberately not |

## If you are using it

| | |
| --- | --- |
| [COOKBOOK.md](COOKBOOK.md) | The things a form actually needs, one snippet each — branching on a choice, echoing input back, which row failed |
| [REQUIRED-OPTIONAL-IGNORED.md](REQUIRED-OPTIONAL-IGNORED.md) | What each of the three means, which to use, and what the resolution and a form do with each |
| [API.md](API.md) | Every field's configuration and the constraint names it reports, with the reasoning behind each name |
| [FIELD-API.md](FIELD-API.md) | The contract a field implements — `parse()`, shape versus constraint, order of operations |
| [EXTENDING.md](EXTENDING.md) | Writing your own field type. About forty lines, and nothing to register |
| [MESSAGES.md](MESSAGES.md) | Telling somebody what went wrong, in their language, from a pack you install rather than strings you write |
| [../examples/](../examples/) | Small runnable examples, one aspect each. Every one runs in CI |

## If you are working on it

| | |
| --- | --- |
| [DEVELOPER.md](DEVELOPER.md) | **Start here.** The map of the codebase, the invariants it holds to, where a change belongs, and what the tests are for |
| [CODING-STYLE.md](CODING-STYLE.md) | The conventions, and why each exists |
| [../CHANGELOG.md](../CHANGELOG.md) | Generated from the commit history by `php tools/changelog.php` |

## The examples

Each is about one thing, and each runs — `composer test:examples` fails the build if any does not.

| | |
| --- | --- |
| [validate-field.php](../examples/validate-field.php) | One field on its own, no schema. Shape versus constraints |
| [validate.php](../examples/validate.php) | A whole schema, and reading the result |
| [collections.php](../examples/collections.php) | Repeatable rows: naming them, counting them, refusing duplicates |
| [value-equality.php](../examples/value-equality.php) | Why a field's value decides equality, and what `==` gets wrong |
| [branching-rules.php](../examples/branching-rules.php) | One field's value deciding another's requirements |
| [addresses.php](../examples/addresses.php) | Per-country requirements, the two precision dials, and what each part is called |
| [matchers.php](../examples/matchers.php) | The twelve questions a rule can ask, and where each one's boundary sits |
| [comparing-fields.php](../examples/comparing-fields.php) | Comparing two fields, whole or part by part |
| [row-rules.php](../examples/row-rules.php) | Rules that run once per row of a collection |
| [validate-with-rules.php](../examples/validate-with-rules.php) | Rules end to end, with the result's provenance |
| [interactive-input.php](../examples/interactive-input.php) | Asking one field at a time and re-asking until it is acceptable |
| [messages.php](../examples/messages.php) | Language packs: one schema, several languages, and verdicts that do not move |
| [custom-field.php](../examples/custom-field.php) | A field type defined entirely outside this package |
| [workshop-booking.php](../examples/workshop-booking.php) | A realistic form, putting the rest together |

## The sibling packages

The core knows nothing about HTTP or HTML. It writes both of its JSON documents itself — a schema,
and what one request came to — and what they may contain is defined next door:

| | |
| --- | --- |
| [`meraki/schema-spec`](https://github.com/merakiframework/schema-spec) | The definition, resolution and language pack formats, as JSON Schema, shared by every implementation, with the checker a pack runs in its own CI |
| [`meraki/schema-html`](https://github.com/merakiframework/schema-html) | Render a schema as a form, normalize request input |
| [`meraki/schema-language-english`](https://github.com/merakiframework/schema-language-english) | The English language pack |
