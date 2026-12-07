<?php
declare(strict_types=1);

namespace Meraki\Schema\Field;

use Meraki\Schema\AtomicField;
use Meraki\Schema\Definition;
use Meraki\Schema\Json\Encode;
use Meraki\Schema\Message\Mf2\Mf2Translator;
use Meraki\Schema\Message\Mf2\Resource;
use Meraki\Schema\Message\Vocabulary;
use Meraki\Schema\ResolvedField;
use Meraki\Schema\ValidationStatus;
use Meraki\Schema\ValueSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Something the user sent that the port never received whole: an upload too large for the server
 * to take, or one cut off partway.
 *
 * Neither is a value. A partial upload's name, type and size can look perfectly reasonable, so
 * handing them over as if the file had arrived passes a file that is not there; handing over
 * nothing reads as "required" moments after the user chose one. So the port says what happened,
 * and the field fails as it does for anything else it cannot use, under a word a UI can put a
 * sentence to.
 */
#[Group('field')]
#[CoversClass(Unreceived::class)]
#[CoversClass(ShapeProblem::class)]
#[CoversClass(ShapeValidationResult::class)]
#[CoversClass(AtomicField::class)]
#[CoversClass(Collection::class)]
#[CoversClass(Encode::class)]
#[CoversClass(Mf2Translator::class)]
#[CoversClass(Vocabulary::class)]
final class UnreceivedTest extends TestCase
{
	private static function application(): Definition
	{
		$schema = new Definition('UTC', 'apply');
		$schema->add(
			$schema->createFileField('cv')->allowDocuments()->maxSizeOf(1_000_000),
			$schema->createFileField('portfolio')->makeOptional()->allowDocuments(),
			$schema->createCollectionField('references', $schema->createFileField('letter')),
		);

		return $schema;
	}

	private static function cv(mixed $given): ResolvedField
	{
		$result = self::application()->validate((object) ['cv' => $given])->forField('cv');

		self::assertInstanceOf(ResolvedField::class, $result);

		return $result;
	}

	#[Test]
	public function a_file_too_large_to_receive_fails_as_oversized(): void
	{
		$cv = self::cv(Unreceived::oversized());

		$this->assertSame(ValidationStatus::Failed, $cv->shape->status);
		$this->assertSame(ShapeProblem::Oversized, $cv->shape->problem);
	}

	#[Test]
	public function an_upload_cut_off_partway_fails_as_interrupted(): void
	{
		$cv = self::cv(Unreceived::interrupted());

		$this->assertSame(ValidationStatus::Failed, $cv->shape->status);
		$this->assertSame(ShapeProblem::Interrupted, $cv->shape->problem);
	}

	#[Test]
	public function neither_is_mistaken_for_missing_or_unreadable(): void
	{
		$cv = self::cv(Unreceived::oversized());

		$this->assertFalse($cv->wasMissing());
		$this->assertFalse($cv->wasUnreadable());
	}

	#[Test]
	public function the_constraints_are_skipped_because_there_is_no_file_to_measure(): void
	{
		$cv = self::cv(Unreceived::oversized());

		$this->assertSame(ValidationStatus::Skipped, $cv->forConstraint('maxSize')?->status);
		$this->assertSame(ValidationStatus::Skipped, $cv->forConstraint('allowedTypes')?->status);
	}

	#[Test]
	public function an_optional_field_still_fails_because_the_user_did_send_something(): void
	{
		$portfolio = self::application()
			->validate((object) ['portfolio' => Unreceived::interrupted()])
			->forField('portfolio');

		$this->assertSame(ShapeProblem::Interrupted, $portfolio?->shape->problem);
	}

	#[Test]
	public function it_was_submitted_and_has_no_value(): void
	{
		$cv = self::cv(Unreceived::oversized());

		$this->assertSame(ValueSource::Submitted, $cv->source);
		$this->assertNull($cv->value);
	}

	#[Test]
	public function the_authored_default_does_not_stand_in_for_it(): void
	{
		$schema = new Definition('UTC', 'profile');
		$schema->add($schema->createTextField('bio')->defaultsTo('Nothing yet.'));

		$bio = $schema->validate((object) ['bio' => Unreceived::oversized()])->forField('bio');

		$this->assertSame(ShapeProblem::Oversized, $bio?->shape->problem);
		$this->assertNull($bio?->value);
	}

	#[Test]
	public function resolving_it_to_draw_a_form_judges_nothing(): void
	{
		$cv = self::application()->resolve((object) ['cv' => Unreceived::oversized()])->forField('cv');

		$this->assertSame(ValidationStatus::Pending, $cv?->shape->status);
		$this->assertNull($cv?->value);
	}

	#[Test]
	public function a_file_in_a_row_fails_on_its_own(): void
	{
		$references = self::application()
			->validate((object) ['references' => ['first' => (object) ['letter' => Unreceived::interrupted()]]])
			->forField('references');

		$this->assertInstanceOf(Collection\Result::class, $references);

		[$letter] = iterator_to_array($references->itemAt('first') ?? []);

		$this->assertInstanceOf(ResolvedField::class, $letter);
		$this->assertSame(ShapeProblem::Interrupted, $letter->shape->problem);
	}

	#[Test]
	public function a_whole_list_can_go_unreceived_too(): void
	{
		$references = self::application()
			->validate((object) ['references' => Unreceived::oversized()])
			->forField('references');

		$this->assertSame(ShapeProblem::Oversized, $references?->shape->problem);
	}

	#[Test]
	public function the_document_writes_the_problem_as_the_shape_and_nothing_as_given(): void
	{
		$document = json_decode((string) json_encode(self::application()->validate((object) [
			'cv' => Unreceived::oversized(),
			'portfolio' => Unreceived::interrupted(),
		])), true);

		$this->assertSame(['oversized', null], [$document['fields'][0]['shape'], $document['fields'][0]['given']]);
		$this->assertSame(['interrupted', null], [$document['fields'][1]['shape'], $document['fields'][1]['given']]);
	}

	#[Test]
	public function a_pack_words_each_under_its_own_key(): void
	{
		$translator = new Mf2Translator('en', Resource::parse(
			"@locale = en\n"
			. "shape.oversized = That {\$kind} is too large.\n"
			. "File.shape.interrupted = The upload did not finish.\n"
			. 'kind.File = file',
		));
		$field = self::application()->fields->getByName('cv');

		$this->assertSame('That file is too large.', $translator->forShape($field, self::cv(Unreceived::oversized())->shape));
		$this->assertSame('The upload did not finish.', $translator->forShape($field, self::cv(Unreceived::interrupted())->shape));
	}

	#[Test]
	public function a_pack_may_define_both_and_is_expected_to(): void
	{
		foreach (['shape.oversized', 'shape.interrupted', 'File.shape.oversized', 'File.shape.interrupted'] as $key) {
			$this->assertContains($key, Vocabulary::keys());
		}
	}
}
