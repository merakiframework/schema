<?php
declare(strict_types=1);

namespace Meraki\Schema\Rule\Condition;

use Meraki\Schema\Comparison\Comparable;
use Meraki\Schema\Comparison\Order;
use Meraki\Schema\Definition;
use Meraki\Schema\Field;
use Meraki\Schema\PartScope;
use Meraki\Schema\ScopeResolver;
use Meraki\Schema\ValueScope;

/**
 * A comparison that asks *where* a value sits rather than only whether it is the same.
 *
 * The four matchers below it are one method each, because all of them are
 * {@see Comparable::compareTo()} and a question put to the {@see Order} it returns:
 *
 * | Matcher | Holds when |
 * | --- | --- |
 * | {@see IsAtLeast} | `$order->isAtLeast()` |
 * | {@see IsGreaterThan} | `$order->isGreater()` |
 * | {@see IsAtMost} | `$order->isAtMost()` |
 * | {@see IsLessThan} | `$order->isLess()` |
 *
 * That is the whole reason {@see Comparable} is a separate interface from
 * {@see \Meraki\Schema\Comparison\Equality}: the ordering is written once, against the interface,
 * rather than once per field type. Six value types implement it — number, date, date-time, time,
 * duration and money — and adding a seventh gives it these four matchers with no change here.
 *
 * ### Not ordered is not an error at match time
 *
 * A scope that resolved to nothing, or to a value with no order, means the condition **does not
 * hold**. It is not a failure: "is age at least 18" on a request that submitted no age is a
 * question with an answer, and the answer is no.
 *
 * The case worth naming is the one that *does* raise. Two amounts of money in different currencies
 * are not ordered, and {@see \Meraki\Schema\Field\Money\Value::compareTo()} says so rather than
 * inventing a ranking. That exception is allowed through, because the alternative — reading it as
 * "does not hold" — would make an `isAtLeast` on a multi-currency field silently false for every
 * request in the wrong currency. A rule that never fires and never complains is the exact defect
 * {@see Comparison} exists to have fixed.
 *
 * ### A field with no order is refused where the rule is written
 *
 * `when($username)->isAtLeast(3)` reads plausibly and can never hold, because text has no order
 * here. Since a field's value class is knowable without a request — see
 * {@see Field\ValueClass} — that is caught by {@see self::whyItCouldNeverHold()} at
 * {@see Definition::addRule()} rather than by nothing at all.
 *
 * For a {@see \Meraki\Schema\PartScope} the field's own class says nothing; the part does. A part
 * with an order says what it is compared as ({@see Field\Part::orderedAs()}) — money's amount is a
 * {@see Field\Money\Amount} — and the expectation is read into the same type, exactly as equality
 * reads it. Any other part has no order, and a part held as a **list**
 * ({@see Field\Part::isList()}) none either, so `isAtLeast()` against a currency or an address's
 * `street` is refused where it is written, and the message points at the verbs that part does
 * answer.
 */
abstract class Ordered extends Comparison
{
	/**
	 * @param array<string, mixed> $data
	 */
	final public function matches(array $data, Field\Set $fields): bool
	{
		$order = $this->orderAgainst($this->expected, $data, $fields);

		return $order !== null && $this->holdsWhen($order);
	}

	/** What this matcher makes of where the value sits. */
	abstract protected function holdsWhen(Order $order): bool;

	/**
	 * Where the scope's value sits relative to one expectation, or null when the two are not
	 * ordered things at all.
	 *
	 * @param array<string, mixed> $data
	 */
	final protected function orderAgainst(mixed $expectation, array $data, Field\Set $fields): ?Order
	{
		$resolver = new ScopeResolver($fields, $data);
		$value = $resolver->resolve($this->scope);

		if (!$value instanceof Comparable) {
			return null;
		}

		// Read the way equality reads it, through the part for a part: `isAtLeast(10)` against
		// money's amount is about an amount, and the part holds one.
		$against = $this->expectationAgainst($expectation, $fields, $resolver);

		return $against instanceof Comparable ? $value->compareTo($against) : null;
	}

	public function whyItCouldNeverHold(Field\Set $fields): ?string
	{
		// A part held as a list has no order either, and the reason is sharper: there is no one
		// value to rank. `Address\Value::$street` is up to three lines, so "is it at least 3"
		// has nothing to be asked of. The textual verbs fold over the entries instead, so the
		// message names them rather than leaving an author to guess what a list does answer.
		if ($this->scope instanceof PartScope) {
			$field = (new ScopeResolver($fields))->fieldFor($this->scope);

			$part = $field === null ? null : Field\ValueClass::partOf($field, $this->scope->part);

			if ($part?->isList() === true) {
				return sprintf(
					'The rule asks where "%s" sits relative to %s, but that part holds a list of '
					. 'entries, which has no order — so the comparison could never be true and the '
					. 'rule would never fire. Ask contains(), matches(), equals(), isIn() or '
					. 'isEmpty() of a list instead.',
					(string) $this->scope,
					self::describe($this->expected),
				);
			}

			if ($part !== null && $part->orderedAs() === null) {
				return sprintf(
					'The rule asks where "%s" sits relative to %s, but that part has no order — so '
					. 'the comparison could never be true and the rule would never fire. Ask '
					. 'equals(), isIn(), contains() or matches() of it instead.',
					(string) $this->scope,
					self::describe($this->expected),
				);
			}
		}

		if ($this->scope instanceof ValueScope) {
			$field = (new ScopeResolver($fields))->fieldFor($this->scope);
			$valueClass = $field === null ? null : Field\ValueClass::of($field);

			if ($valueClass !== null && !is_a($valueClass, Comparable::class, true)) {
				return sprintf(
					'The rule asks where "%s" sits relative to %s, but what that field holds has no '
					. 'order — so the comparison could never be true and the rule would never fire. '
					. 'Ordering is defined for numbers, dates, times, durations and money.',
					(string) $this->scope,
					self::describe($this->expected),
				);
			}
		}

		return parent::whyItCouldNeverHold($fields);
	}
}
