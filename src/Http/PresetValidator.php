<?php

declare(strict_types=1);

namespace LlmChooser\Http;

use LlmChooser\Config\Id;
use LlmChooser\Engine\EngineRepository;
use LlmChooser\Model\ChatTemplateFamily;
use LlmChooser\Model\GgufReader;
use LlmChooser\Preset\Preset;
use LlmChooser\Preset\PresetRepository;
use Throwable;

final class PresetValidator
{
	/** @return array<string,string> field => message */
	public static function validate(Preset $p, EngineRepository $engines, bool $is_new, PresetRepository $presets): array
	{
		$errors = [];

		if (!Id::isValid($p->id)) {
			$errors['id'] = 'Only letters, digits, - . and _ (no leading/trailing dot, no "..")';
		} elseif ($is_new) {
			try {
				$presets->load($p->id);
				$errors['id'] = 'Already exists';
			} catch (Throwable) {
				// fine: it must not exist yet
			}
		}

		if ($p->name === '') {
			$errors['name'] = 'Required';
		}

		try {
			$engines->load($p->engine_id);
		} catch (Throwable) {
			$errors['engine_id'] = 'Unknown engine';
		}

		if ($p->model_path === '') {
			$errors['model_path'] = 'Required';
		} elseif (!is_file($p->model_path)) {
			$errors['model_path'] = 'File not found';
		}

		foreach (['mmproj_path', 'model_draft_path'] as $f) {
			$v = $p->{$f};
			if ($v !== null && $v !== '' && !is_file($v)) {
				$errors[$f] = 'File not found';
			}
		}

		if (!preg_match('/^(auto|all|-?\d+)$/', (string)$p->args->n_gpu_layers)) {
			$errors['args.n_gpu_layers'] = "number, 'auto' or 'all'";
		}

		$ts = (string)$p->args->tensor_split;
		if ($ts !== '' && !preg_match('/^\d+(\.\d+)?(,\d+(\.\d+)?)*$/', $ts)) {
			$errors['args.tensor_split'] = 'comma-separated ratios, e.g. 3,1';
		}

		if ($p->args->repeat_last_n < -1) {
			$errors['args.repeat_last_n'] = '-1 (whole context), 0 (off) or more';
		}

		if (preg_match('/(^|\s)--(host|port)(\s|=|$)/', (string)$p->args->extra_flags)) {
			$errors['args.extra_flags'] = 'Must not set --host or --port';
		}

		foreach (FieldHints::SELECT as $field => $allowed) {
			if (!in_array((string)$p->args->{$field}, $allowed, true)) {
				$errors['args.' . $field] = 'Not an allowed value';
			}
		}

		if ($p->args->spec_ngram_mod_n_min < 1) {
			$errors['args.spec_ngram_mod_n_min'] = 'At least 1';
		}
		if ($p->args->spec_ngram_mod_n_max < $p->args->spec_ngram_mod_n_min) {
			$errors['args.spec_ngram_mod_n_max'] = 'Must not be below the minimum';
		}
		if ($p->args->spec_ngram_mod_n_match < 1) {
			$errors['args.spec_ngram_mod_n_match'] = 'At least 1';
		}

		// Comma-separated multi-choice fields: every item allowed, no
		// repeats, no empty items. '' means off; there is no "none" value.
		foreach (FieldHints::MULTI as $field => $allowed) {
			$raw = trim((string)$p->args->{$field});
			if ($raw === '') {
				continue;
			}
			$items = FieldHints::multiItems($raw);
			if (count($items) !== count(explode(',', $raw))) {
				$errors['args.' . $field] = 'Empty item in the list';
			} elseif (count($items) !== count(array_unique($items))) {
				$errors['args.' . $field] = 'A value is listed twice';
			} elseif (($bad = array_values(array_diff($items, $allowed))) !== []) {
				$errors['args.' . $field] = 'Not an allowed value: ' . implode(', ', $bad)
					. (in_array('none', $bad, true) ? " (leave it empty for off)" : '');
			}
		}

		// Template-specific reasoning_effort enum (Phase 13). Runs AFTER the
		// generic SELECT loop so the more informative family message wins
		// when a value is outside both domains. Unknown families (and
		// unreadable headers) stay permissive: we don't know their rules.
		if ($p->model_path !== '' && is_file($p->model_path)) {
			try {
				$family = ChatTemplateFamily::detect(GgufReader::read($p->model_path)->chatTemplate());
			} catch (Throwable) {
				$family = null; // corrupt/unreadable header: model_path errors cover it
			}
			if ($family !== null) {
				$valid  = ChatTemplateFamily::reasoningEfforts($family);
				$effort = (string)$p->args->reasoning_effort;
				if ($effort !== '' && $effort !== 'default' && !in_array($effort, $valid, true)) {
					$errors['args.reasoning_effort'] =
						'This model only accepts: ' . implode(', ', $valid) . " (got '{$effort}')";
				}
			}
		}

		return $errors;
	}
}
