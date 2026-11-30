<?php

declare(strict_types=1);

namespace LlmChooser\Tests\Http;

use LlmChooser\Engine\Engine;
use LlmChooser\Engine\EngineRepository;
use LlmChooser\Http\FieldHints;
use LlmChooser\Http\PresetForm;
use LlmChooser\Http\PresetValidator;
use LlmChooser\Model\GgufReader;
use LlmChooser\Model\ModelEntry;
use LlmChooser\Preset\Preset;
use LlmChooser\Preset\PresetArgs;
use LlmChooser\Preset\PresetRepository;
use LlmChooser\Tests\Model\GgufFixture;
use PHPUnit\Framework\TestCase;

class PresetFormTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/llmchooser-form-' . uniqid('', true);
		mkdir($this->dir, 0775, true);
	}

	protected function tearDown(): void
	{
		$this->rmrf($this->dir);
	}

	private function rmrf(string $path): void
	{
		if (!is_dir($path)) {
			if (file_exists($path)) {
				unlink($path);
			}
			return;
		}
		foreach (scandir($path) ?: [] as $e) {
			if ($e !== '.' && $e !== '..') {
				$this->rmrf($path . '/' . $e);
			}
		}
		rmdir($path);
	}

	/** @return list<ModelEntry> */
	private function models(): array
	{
		$m = $this->dir . '/m.gguf';
		GgufFixture::model($m, 'llama', 3000);
		$side = $this->dir . '/mmproj-mm.gguf';
		file_put_contents($side, 'x');
		return [new ModelEntry($m, 'm', 3000, [$m], ['mmproj' => [$side], 'draft' => [], 'ngrams' => []], null, null)];
	}

	public function testRenderNewContainsEveryField(): void
	{
		$html = PresetForm::render(new Preset(['id' => '', 'engine_id' => 'e']), $this->models(), true);
		$this->assertStringContainsString('name="args[temp]"', $html);
		$this->assertMatchesRegularExpression('/<select[^>]*name="args\[flash_attn\]"/', $html);
		$this->assertStringContainsString('<input type="hidden" name="args[jinja]" value="0">', $html);
		$this->assertMatchesRegularExpression('/<input type="checkbox" name="args\[jinja\]" value="1" checked[^>]*>/', $html);
		foreach ((new PresetArgs())->getPublicNames() as $name) {
			// multi-choice fields post a list: name="args[x][]"
			$this->assertMatchesRegularExpression('/name="args\[' . preg_quote($name, '/') . '\](\[\])?"/', $html, "missing field {$name}");
		}
	}

	public function testFromPostCoercion(): void
	{
		$data = PresetForm::fromPost([
			'id' => ' p3 ', 'name' => 'P3', 'engine_id' => 'e',
			'model_path' => '/x.gguf', 'mmproj_path' => '',
			'args' => ['jinja' => '0', 'ctx_size' => '8192'],
		]);
		$p = new Preset($data);
		$this->assertSame('p3', $p->id);
		$this->assertFalse($p->args->jinja);
		$this->assertSame(8192, $p->args->ctx_size);
		$this->assertNull($p->mmproj_path);
	}

	public function testMissingModelPathShowsNotFound(): void
	{
		$html = PresetForm::render(new Preset(['id' => 'p', 'model_path' => '/gone/x.gguf']), $this->models(), false);
		$this->assertStringContainsString('(not found) /gone/x.gguf', $html);
	}

	public function testEscaping(): void
	{
		$html = PresetForm::render(new Preset(['id' => 'p', 'name' => '<script>']), $this->models(), false);
		$this->assertStringNotContainsString('<script>', $html);
		$this->assertStringContainsString('&lt;script&gt;', $html);
	}

	public function testValidator(): void
	{
		$engines = new EngineRepository($this->dir . '/engines');
		$engines->save(new Engine(['id' => 'e', 'port_range' => ['min' => 5880, 'max' => 5889]]));
		$presets = new PresetRepository($this->dir . '/presets');
		$presets->save(new Preset(['id' => 'p1', 'engine_id' => 'e']));

		// bad id
		$e = PresetValidator::validate(new Preset(['id' => '../x', 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x']), $engines, false, $presets);
		$this->assertSame('Only letters, digits, - . and _ (no leading/trailing dot, no "..")', $e['id']);

		// dotted id is fine (model ids like "qwen3.8-flash" need it) ...
		$e = PresetValidator::validate(new Preset(['id' => 'qwen3.8-flash', 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x']), $engines, false, $presets);
		$this->assertArrayNotHasKey('id', $e);

		// ... but ".." anywhere in the id is still rejected, and so are
		// leading/trailing dots (both used as filenames verbatim).
		foreach (['a..b', '.hidden', 'trailing.'] as $bad) {
			$e = PresetValidator::validate(new Preset(['id' => $bad, 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x']), $engines, false, $presets);
			$this->assertArrayHasKey('id', $e, "expected '{$bad}' to be rejected");
		}

		// duplicate id when new
		$e = PresetValidator::validate(new Preset(['id' => 'p1', 'name' => 'N', 'engine_id' => 'e', 'model_path' => $this->dir . '/x.gguf']), $engines, true, $presets);
		$this->assertSame('Already exists', $e['id']);

		// forbidden extra flags
		$e = PresetValidator::validate(new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x.gguf', 'args' => ['extra_flags' => '--port 1']]), $engines, true, $presets);
		$this->assertSame('Must not set --host or --port', $e['args.extra_flags']);

		// repeat window: -1 (whole context) is the lowest legal value
		$e = PresetValidator::validate(new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x.gguf', 'args' => ['repeat_last_n' => -2]]), $engines, true, $presets);
		$this->assertArrayHasKey('args.repeat_last_n', $e);
		$e = PresetValidator::validate(new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x.gguf', 'args' => ['repeat_last_n' => -1]]), $engines, true, $presets);
		$this->assertArrayNotHasKey('args.repeat_last_n', $e);

		// new select fields reject values outside their domain
		$e = PresetValidator::validate(new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x.gguf', 'args' => ['fit' => 'maybe', 'lazy_mode' => 'sometimes', 'load_mode' => 'sideways']]), $engines, true, $presets);
		$this->assertSame('Not an allowed value', $e['args.load_mode']);
		$this->assertSame('Not an allowed value', $e['args.fit']);
		$this->assertSame('Not an allowed value', $e['args.lazy_mode']);

		// select domain
		$e = PresetValidator::validate(new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => '/x.gguf', 'args' => ['flash_attn' => 'sideways']]), $engines, true, $presets);
		$this->assertSame('Not an allowed value', $e['args.flash_attn']);
		$this->assertSame('File not found', $e['model_path']);

		// all valid, with real fixture files
		$model = $this->dir . '/good.gguf';
		GgufFixture::model($model, 'llama', 3000);
		$mm = $this->dir . '/mm.gguf';
		file_put_contents($mm, 'x');
		$ok = new Preset([
			'id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => $model,
			'mmproj_path' => $mm, 'ttl_seconds' => 60,
			'args' => ['flash_attn' => 'on', 'n_gpu_layers' => 'auto', 'tensor_split' => '3,1.5'],
		]);
		$this->assertSame([], PresetValidator::validate($ok, $engines, true, $presets));
		$this->assertNotEmpty(FieldHints::GROUPS);
	}

	// ---- Phase 13: template-derived reasoning_effort enum ----

	/** A synthetic GGUF carrying the real qwen3-next chat template. */
	private function qwenModel(string $name): string
	{
		$path    = $this->dir . '/' . $name;
		$fixture = (string)file_get_contents(__DIR__ . '/../Fixtures/chat_templates/qwen3-next.jinja');
		GgufFixture::model($path, 'qwen2', 1000, [['tokenizer.chat_template', GgufReader::T_STRING, $fixture]]);
		return $path;
	}

	private function enginesAndPresets(): array
	{
		$engines = new EngineRepository($this->dir . '/engines');
		$engines->save(new Engine(['id' => 'e', 'port_range' => ['min' => 5880, 'max' => 5889]]));
		$presets = new PresetRepository($this->dir . '/presets');
		return [$engines, $presets];
	}

	public function testSpecTypeListValidation(): void
	{
		[$engines, $presets] = $this->enginesAndPresets();
		$check = function (string $v) use ($engines, $presets): ?string {
			$e = PresetValidator::validate(
				new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'args' => ['spec_type' => $v]]),
				$engines, true, $presets);
			return $e['args.spec_type'] ?? null;
		};
		foreach (['', 'draft-mtp', 'draft-mtp,ngram-mod', 'ngram-mod, draft-mtp'] as $ok) {
			$this->assertNull($check($ok), "'{$ok}' must pass");
		}
		$this->assertStringContainsString('leave it empty', (string)$check('none'));
		$this->assertStringContainsString('none', (string)$check('none,draft-mtp'));
		$this->assertStringContainsString('twice', (string)$check('ngram-mod,ngram-mod'));
		$this->assertStringContainsString('bogus', (string)$check('draft-mtp,bogus'));
		$this->assertStringContainsString('Empty item', (string)$check(' , '));
		$this->assertStringContainsString('Empty item', (string)$check('draft-mtp,,ngram-mod'));
	}

	public function testSpecTypeFromPostJoinsCheckboxesInListOrder(): void
	{
		// hidden '' item first, then ticked boxes in any order
		$d = PresetForm::fromPost(['id' => 'p', 'args' => ['spec_type' => ['', 'ngram-mod', 'draft-mtp']]]);
		$this->assertSame('draft-mtp,ngram-mod', $d['args']['spec_type']);
		$d = PresetForm::fromPost(['id' => 'p', 'args' => ['spec_type' => ['']]]);
		$this->assertSame('', $d['args']['spec_type']);
		// a plain string (CLI / old clients) is left alone
		$d = PresetForm::fromPost(['id' => 'p', 'args' => ['spec_type' => 'draft-mtp']]);
		$this->assertSame('draft-mtp', $d['args']['spec_type']);
	}

	public function testSpeculativeRowsGreyedByMethodAndDraftBoxesByDraftFile(): void
	{
		$html = PresetForm::render(new Preset(['id' => 'p', 'args' => ['spec_type' => 'ngram-mod']]), $this->models(), false);
		// ngram-mod rows active, draft row greyed
		$this->assertMatchesRegularExpression('/<div class="field-row advanced( non-default)?" data-active-field="spec_type" data-active-prefix="ngram-mod">/', $html);
		$this->assertMatchesRegularExpression('/<div class="field-row advanced( non-default)? inactive" data-active-field="spec_type" data-active-prefix="draft-">/', $html);
		// no draft file: unticked draft-* boxes disabled, ngram boxes not
		$this->assertStringContainsString('value="draft-mtp" data-needs-draft disabled>', $html);
		$this->assertStringContainsString('value="ngram-simple">', $html);

		// with a draft file, draft boxes are enabled
		$html = PresetForm::render(new Preset(['id' => 'p', 'model_draft_path' => '/d.gguf', 'args' => ['spec_type' => '']]), $this->models(), false);
		$this->assertStringContainsString('value="draft-mtp" data-needs-draft>', $html);

		// a ticked draft box stays enabled without a draft file (so it can be unticked)
		$html = PresetForm::render(new Preset(['id' => 'p', 'args' => ['spec_type' => 'draft-mtp']]), $this->models(), false);
		$this->assertStringContainsString('value="draft-mtp" checked data-needs-draft>', $html);
	}

	public function testNgramModRangesValidated(): void
	{
		[$engines, $presets] = $this->enginesAndPresets();
		$e = PresetValidator::validate(
			new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e',
				'args' => ['spec_ngram_mod_n_min' => 40, 'spec_ngram_mod_n_max' => 30, 'spec_ngram_mod_n_match' => 0]]),
			$engines, true, $presets);
		$this->assertArrayHasKey('args.spec_ngram_mod_n_max', $e);
		$this->assertArrayHasKey('args.spec_ngram_mod_n_match', $e);
		$this->assertArrayNotHasKey('args.spec_ngram_mod_n_min', $e);
	}

	public function testSpecTypeRendersAsCheckboxGroup(): void
	{
		$html = PresetForm::render(new Preset(['id' => 'p', 'args' => ['spec_type' => 'draft-mtp,ngram-mod']]), $this->models(), false);
		$this->assertStringContainsString('<input type="hidden" name="args[spec_type][]" value="">', $html);
		$this->assertStringContainsString('value="draft-mtp" checked data-needs-draft>', $html);
		$this->assertStringContainsString('value="ngram-mod" checked>', $html);
		$this->assertStringContainsString('value="ngram-cache">', $html);
		$this->assertStringNotContainsString('<select name="args[spec_type]"', $html);
		// grouped: headings, labels without the family prefix
		$this->assertStringContainsString('<span class="multi-head">Draft:</span>', $html);
		$this->assertStringContainsString('<span class="multi-head">N-gram:</span>', $html);
		$this->assertStringContainsString('value="ngram-map-k4v"> map-k4v</label>', $html);
		$this->assertLessThan(strpos($html, 'N-gram:'), strpos($html, 'value="draft-dspark"'));
	}

	public function testReasoningEffortRejectedForKnownFamily(): void
	{
		[$engines, $presets] = $this->enginesAndPresets();
		$model = $this->qwenModel('qwen.gguf');
		$e = PresetValidator::validate(
			new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => $model,
				'args' => ['reasoning_effort' => 'minimal']]),
			$engines, true, $presets);
		$this->assertArrayHasKey('args.reasoning_effort', $e);
		$this->assertStringContainsString('xhigh, medium, low', $e['args.reasoning_effort']);
		$this->assertStringContainsString("got 'minimal'", $e['args.reasoning_effort']);
	}

	public function testReasoningEffortAcceptedForKnownFamily(): void
	{
		[$engines, $presets] = $this->enginesAndPresets();
		$model = $this->qwenModel('qwen.gguf');
		// '' is rejected by the pre-existing generic SELECT loop (not in
		// FieldHints::SELECT), independent of the family check; the family
		// check itself treats '' as "unset" and never adds its error.
		foreach (['low', 'medium', 'xhigh', 'default'] as $ok) {
			$e = PresetValidator::validate(
				new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => $model,
					'args' => ['reasoning_effort' => $ok]]),
				$engines, true, $presets);
			$this->assertArrayNotHasKey('args.reasoning_effort', $e, "effort '{$ok}' must pass");
		}
	}

	public function testReasoningEffortPermissiveForUnknownTemplate(): void
	{
		[$engines, $presets] = $this->enginesAndPresets();
		// no chat template at all
		$plain = $this->dir . '/plain.gguf';
		GgufFixture::model($plain, 'llama', 1000);
		$e = PresetValidator::validate(
			new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => $plain,
				'args' => ['reasoning_effort' => 'minimal']]),
			$engines, true, $presets);
		$this->assertArrayNotHasKey('args.reasoning_effort', $e);

		// a chat template that isn't in the family table
		$other = $this->dir . '/other.gguf';
		GgufFixture::model($other, 'llama', 1000, [['tokenizer.chat_template', GgufReader::T_STRING, 'Hello {{ message }}']]);
		$e = PresetValidator::validate(
			new Preset(['id' => 'q', 'name' => 'N', 'engine_id' => 'e', 'model_path' => $other,
				'args' => ['reasoning_effort' => 'minimal']]),
			$engines, true, $presets);
		$this->assertArrayNotHasKey('args.reasoning_effort', $e);
	}

	// ---- Phase 13: form control for reasoning_effort ----

	public function testRenderFamilySelectForKnownTemplate(): void
	{
		$model = $this->qwenModel('qwen.gguf');
		$info  = GgufReader::read($model);
		$entry = new ModelEntry($model, 'qwen', 1000, [$model],
			['mmproj' => [], 'draft' => [], 'ngrams' => []], $info, null);
		$html  = PresetForm::render(
			new Preset(['id' => 'p', 'engine_id' => 'e', 'model_path' => $model,
				'args' => ['reasoning_effort' => 'low']]), [$entry], false);
		// exactly default + the family's set, current value preselected
		$this->assertMatchesRegularExpression(
			'/<select name="args\[reasoning_effort\]"[^>]*>'
			. '<option value="default">default<\/option>'
			. '<option value="xhigh">xhigh<\/option>'
			. '<option value="medium">medium<\/option>'
			. '<option value="low" selected>low<\/option>'
			. '<\/select>/', $html);
		$this->assertStringNotContainsString('minimal', $html);
	}

	public function testRenderFamilySelectShowsStaleValueWithoutCoercing(): void
	{
		$model = $this->qwenModel('qwen.gguf');
		$info  = GgufReader::read($model);
		$entry = new ModelEntry($model, 'qwen', 1000, [$model],
			['mmproj' => [], 'draft' => [], 'ngrams' => []], $info, null);
		$html  = PresetForm::render(
			new Preset(['id' => 'p', 'engine_id' => 'e', 'model_path' => $model,
				'args' => ['reasoning_effort' => 'minimal']]), [$entry], false);
		// the saved-but-invalid value is still shown, flagged, not rewritten
		$this->assertMatchesRegularExpression(
			'/<option value="minimal" selected>minimal \(invalid for this model\)<\/option>/', $html);
	}

	public function testRenderGenericSelectForUnknownTemplate(): void
	{
		// the models() fixture has no chat template -> generic FieldHints select
		$html = PresetForm::render(
			new Preset(['id' => 'p', 'engine_id' => 'e', 'model_path' => $this->dir . '/m.gguf']), $this->models(), false);
		$this->assertMatchesRegularExpression('/<select name="args\[reasoning_effort\]"/', $html);
		$this->assertStringContainsString('<option value="minimal">', $html);
	}

	// ---- Phase 10: OPNsense row shape ----

	public function testRenderIncludesHelpTogglePerField(): void
	{
		$html  = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), true);
		$count = substr_count($html, 'class="help-toggle"');
		// every PresetArgs field plus the General fields get one
		$this->assertGreaterThanOrEqual(count((new PresetArgs())->getPublicNames()), $count);
	}

	public function testRenderMarksNonDefaultField(): void
	{
		$p = new Preset(['id' => 'p', 'engine_id' => 'e', 'args' => ['temp' => 0.3]]);
		$html = PresetForm::render($p, $this->models(), false);
		$this->assertMatchesRegularExpression('/<div class="field-row [^"]*non-default[^"]*">(?:(?!field-row).)*args\[temp\]/s', $html);
	}

	public function testLoadModeWithoutMmapWarnsUnlessLazyOff(): void
	{
		$warn = 'does not memory-map the model';
		$render = fn(array $args): string => PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e', 'args' => $args]), $this->models(), false);

		foreach (['none', 'mlock', 'dio'] as $mode) {
			$this->assertStringContainsString($warn, $render(['load_mode' => $mode]), $mode);
		}
		$this->assertStringNotContainsString($warn, $render(['load_mode' => 'mmap']));
		$this->assertStringNotContainsString($warn, $render(['load_mode' => 'mmap+mlock']));
		$this->assertStringNotContainsString($warn, $render([]));
		$this->assertStringNotContainsString($warn, $render(['load_mode' => 'none', 'lazy_mode' => 'off']));
	}

	public function testDefaultFieldHasNoDot(): void
	{
		$html = PresetForm::render(new Preset(['id' => '', 'engine_id' => 'e']), $this->models(), true);
		// jinja is true by default; its row must not carry the dot
		$this->assertMatchesRegularExpression('/<div class="field-row (?:basic|advanced)">(?:(?!field-row).)*?<input type="checkbox" name="args\[jinja\]" value="1" checked[^>]*>/s', $html);
	}

	public function testRenderTooltipUsesShortText(): void
	{
		$short = FieldHints::load()['ctx_size']['short'];
		$html  = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), false);
		$this->assertStringContainsString('title="' . htmlspecialchars($short, ENT_QUOTES) . '"', $html);
	}

	public function testRenderFullHelpTextPresentButHidden(): void
	{
		$full = FieldHints::load()['ctx_size']['notes'];
		$html = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), false);
		$first_paragraph = htmlspecialchars(explode("\n", $full)[0], ENT_QUOTES);
		$this->assertStringContainsString('<div class="help" hidden>', $html);
		$this->assertStringContainsString($first_paragraph, $html);
		// the real CLI flag is inside the help, not the label
		$this->assertStringContainsString('<code class="flag">-c, --ctx-size</code>', $html);
	}

	public function testUpstreamTextAndNotesAreSeparateParagraphs(): void
	{
		$reviewed = FieldHints::load()['ctx_size']['reviewed'];
		$text     = 'size of the prompt context (default: 0, 0 = loaded from model)';
		$entries  = ['--ctx-size' => ['flags' => '-c, --ctx-size N', 'text' => $text]];
		$html     = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), false, [], false, null, null, $entries);

		$this->assertStringContainsString('<p class="help-upstream"><span class="help-src">llama.cpp:</span> ' . $text . '</p>', $html);
		// our notes for the same field follow the upstream paragraph
		$this->assertNotFalse(strpos($html, '<p class="help-notes">', strpos($html, 'help-upstream')));
		// unchanged wording is not flagged
		$this->assertSame(\LlmChooser\Engine\HelpParser::hash($text) !== $reviewed, str_contains($html, 'help-stale'));
	}

	public function testChangedUpstreamTextShowsStaleBadgeOnlyForThatField(): void
	{
		$entries = ['--ctx-size' => ['flags' => '-c, --ctx-size N', 'text' => 'completely different wording']];
		$html    = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), false, [], false, null, null, $entries);
		$this->assertSame(1, substr_count($html, 'class="help-stale"'));
		$this->assertStringContainsString('changed since these notes were reviewed', $html);
	}

	public function testWithoutEngineHelpOnlyNotesAreShown(): void
	{
		$html = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), false);
		$this->assertStringNotContainsString('help-upstream', $html);
		$this->assertStringNotContainsString('help-stale', $html);
		$this->assertStringContainsString('help-notes', $html);
	}

	public function testEnabledCheckboxRendersFirst(): void
	{
		$html = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), false);
		$this->assertLessThan(
			strpos($html, 'name="id"'),
			strpos($html, 'name="enabled"'),
			'enabled must come before id in the form'
		);
	}

	public function testModelDerivedDefaultShownForCtxZero(): void
	{
		// The GGUF fixture carries llama.context_length = 8192; the entry
		// must be built with its parsed info for the hint to appear.
		$m    = $this->dir . '/ctx.gguf';
		GgufFixture::model($m, 'llama', 3000);
		$info = (new GgufReader())->read($m);
		$entry = new ModelEntry($m, 'ctx', 3000, [$m], ['mmproj' => [], 'draft' => [], 'ngrams' => []], $info, null);

		$p    = new Preset(['id' => 'p', 'engine_id' => 'e', 'model_path' => $m]);
		$html = PresetForm::render($p, [$entry], false);
		$this->assertStringContainsString('default model: 8192', $html);
	}

	public function testSizeFieldsGetPow2SpinnerAndModelCtx(): void
	{
		$m    = $this->dir . '/ctx.gguf';
		GgufFixture::model($m, 'llama', 3000);
		$entry = new ModelEntry($m, 'ctx', 3000, [$m], ['mmproj' => [], 'draft' => [], 'ngrams' => []], (new GgufReader())->read($m), null);
		$html  = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e', 'model_path' => $m]), [$entry], true);

		$this->assertMatchesRegularExpression('/name="args\\[ctx_size\\]"[^>]* min="0" data-pow2-step data-max-from="model_path"/', $html);
		$this->assertMatchesRegularExpression('/name="args\\[batch_size\\]"[^>]* min="1" data-pow2-step>/', $html);
		$this->assertMatchesRegularExpression('/name="args\\[ubatch_size\\]"[^>]* min="1" data-pow2-step>/', $html);
		$this->assertDoesNotMatchRegularExpression('/name="args\\[top_k\\]"[^>]*data-pow2-step/', $html);
		$this->assertStringContainsString('data-ctx="8192"', $html);
	}

	public function testToolbarSwitchesRender(): void
	{
		$html = PresetForm::render(new Preset(['id' => 'p', 'engine_id' => 'e']), $this->models(), false);
		$this->assertStringContainsString('id="advanced-toggle"', $html);
		$this->assertStringContainsString('id="full-help-toggle"', $html);
	}

	public function testSaveAndRestartOnlyWhenRunning(): void
	{
		$p = new Preset(['id' => 'p', 'engine_id' => 'e']);
		$this->assertStringNotContainsString('save_restart', PresetForm::render($p, $this->models(), false));
		$this->assertStringContainsString('save_restart', PresetForm::render($p, $this->models(), false, [], true));
	}
}
