<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Meraki\Schema\Definition;
use Meraki\Schema\Field\Collection;

// A repeatable section: many rows, each made of the same fields.
//
// The template is handed over as ordinary fields. Every row is checked against all of them, and
// the collection itself is checked against its own constraints — how many rows, and whether any
// repeat.

$schema = new Definition('Australia/Sydney', 'invoice');

$schema->add(
	$schema->createCollectionField(
		'lines',
		$schema->createTextField('sku'),
		$schema->createNumberField('qty'),
	)->minCountOf(1),
);

// The collection is an **array**, because it holds many of something. Each row is an **object**,
// because a row is one record with named parts. Every row carries a name: a positional list is
// refused, because a position means a different row the moment anything is inserted above it.
$result = $schema->validate((object) [
	'lines' => [
		'first_run' => (object) ['sku' => 'A1', 'qty' => '2'],
		'second_run' => (object) ['sku' => 'B2', 'qty' => '3'],
	],
]);

$lines = $result->forField('lines');

echo 'PASSES' . PHP_EOL;
echo '  status: ' . $lines->status->name . PHP_EOL;

// A row keeps the name it arrived under, so a failure can be reported against something a person
// recognises rather than "row 2" — and so a rule can address it.
foreach ($lines->value as $key => $row) {
	printf('  %-12s sku=%s qty=%s' . PHP_EOL, $key, $row->sku->text, $row->qty->number);
}

echo PHP_EOL . 'FAILS — a duplicated row' . PHP_EOL;

// `unique` is on by default: a list of things is usually a *set* of things, and the same line
// twice is a mistake far more often than it is intent. Note that `2.0` and `2` are the same
// quantity here — the comparison asks the value, and a number written two ways is one number.
$repeated = $schema->validate((object) [
	'lines' => [
		'written_out' => (object) ['sku' => 'A1', 'qty' => '2.0'],
		'the_other_way' => (object) ['sku' => 'A1', 'qty' => '2'],
	],
]);

echo '  unique: ' . $repeated->forField('lines')->forConstraint(Collection\Check::Unique)->status->name . PHP_EOL;

echo PHP_EOL . 'FAILS — one bad row, and the collection fails with it' . PHP_EOL;

$bad = $schema->validate((object) [
	'lines' => [
		'good' => (object) ['sku' => 'A1', 'qty' => '2'],
		'bad' => (object) ['sku' => 'B2', 'qty' => 'three'],
	],
]);

$lines = $bad->forField('lines');

echo '  collection failed: ' . var_export($lines->anyFailed(), true) . PHP_EOL;

// ...but its *own* verdicts are untouched. "How many rows" and "row 1 is wrong" are different
// questions and neither is flattened into the other.
echo '  minCount:          ' . $lines->forConstraint(Collection\Check::MinCount)->status->name . PHP_EOL;

foreach ($lines->failedItems as $item) {
	$qty = $item->forField('qty');

	printf('  row %-6s qty %-8s %s' . PHP_EOL, $item->key, var_export($qty->given, true), $qty->shape->status->name);
}
