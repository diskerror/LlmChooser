<?php

declare(strict_types=1);

namespace LlmChooser\Http;

use JsonException;
use LlmChooser\Engine\HelpParser;

use function Diskerror\Library\Json\decode as jsonDecode;

/**
 * Widget choices the PHP types alone cannot express. Lists come from
 * DESIGN.md §10 and `llama-server --help`.
 */
final class FieldHints
{
	public const CACHE_TYPES = ['f32', 'f16', 'bf16', 'q8_0', 'q4_0', 'q4_1', 'iq4_nl', 'q5_0', 'q5_1'];

	/** field => list of allowed values (rendered as <select>) */
	public const SELECT = [
		'flash_attn'       => ['auto', 'on', 'off'],
		'cache_type_k'     => self::CACHE_TYPES,
		'cache_type_v'     => self::CACHE_TYPES,
		'split_mode'       => ['none', 'layer', 'row', 'tensor'],
		'reasoning_effort' => ['default', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'],
		'fit'              => ['on', 'off'],
		'lazy_mode'        => ['auto', 'on', 'off'],
		'load_mode'        => ['auto', 'none', 'mmap', 'mlock', 'mmap+mlock', 'dio'],
	];

	/**
	 * field => allowed values for a comma-separated multi-choice field
	 * (rendered as a checkbox group). The stored value is a string: the
	 * chosen values joined with ',' in this list's order, or '' when nothing
	 * is chosen (then the flag is not sent at all). llama-server's
	 * --spec-type takes such a list.
	 */
	public const MULTI = [
		'spec_type' => ['draft-simple', 'draft-eagle3', 'draft-mtp', 'draft-dflash', 'draft-dspark',
		                'ngram-simple', 'ngram-map-k', 'ngram-map-k4v', 'ngram-mod', 'ngram-cache'],
	];

	/**
	 * Split a stored multi value into its items (trimmed, empties dropped).
	 *
	 * @return list<string>
	 */
	public static function multiItems(string $value): array
	{
		return array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $s): bool => $s !== ''));
	}

	/**
	 * Join chosen items into the stored form, in MULTI order; unknown items
	 * keep their place at the end so validation can still report them.
	 *
	 * @param list<string> $items
	 */
	public static function multiJoin(string $field, array $items): string
	{
		$items   = array_values(array_unique(self::multiItems(implode(',', $items))));
		$known   = array_values(array_intersect(self::MULTI[$field] ?? [], $items));
		$unknown = array_values(array_diff($items, self::MULTI[$field] ?? []));
		return implode(',', array_merge($known, $unknown));
	}

	/**
	 * field => [multi field, item prefix]: the field only takes effect when an
	 * item of that multi field starting with the prefix is chosen. The form
	 * greys the row out otherwise (the value is kept and still saved) and
	 * CommandBuilder only sends the flag then.
	 */
	public const ACTIVE_IF = [
		'spec_draft_n_max'       => ['spec_type', 'draft-'],
		'spec_ngram_mod_n_min'   => ['spec_type', 'ngram-mod'],
		'spec_ngram_mod_n_max'   => ['spec_type', 'ngram-mod'],
		'spec_ngram_mod_n_match' => ['spec_type', 'ngram-mod'],
	];

	/**
	 * field => [item prefix => group heading]: the checkbox group renders one
	 * line per prefix, headed, with the prefix stripped from each label
	 * ("Draft: simple mtp …"). The stored values keep the full names.
	 */
	public const MULTI_GROUPS = [
		'spec_type' => ['draft-' => 'Draft:', 'ngram-' => 'N-gram:'],
	];

	/** Multi items that need a draft model file (model_draft_path). */
	public const NEEDS_DRAFT_PREFIX = 'draft-';

	/** True when $value (a stored multi list) has an item starting with $prefix. */
	public static function hasItemPrefix(string $value, string $prefix): bool
	{
		foreach (self::multiItems($value) as $item) {
			if (str_starts_with($item, $prefix)) {
				return true;
			}
		}
		return false;
	}

	/** group label => list of field names; groups render in this order */
	public const GROUPS = [
		'Context & memory' => ['ctx_size', 'n_predict', 'batch_size', 'ubatch_size', 'flash_attn', 'cache_type_k', 'cache_type_v', 'parallel', 'no_context_shift', 'fit', 'lazy_mode', 'load_mode', 'threads'],
		'GPU'              => ['n_gpu_layers', 'split_mode', 'tensor_split', 'main_gpu'],
		'Sampling'         => ['temp', 'top_k', 'top_p', 'min_p', 'repeat_penalty', 'repeat_last_n', 'presence_penalty', 'frequency_penalty', 'seed'],
		'Speculative'      => ['spec_type', 'spec_draft_n_max', 'spec_ngram_mod_n_min', 'spec_ngram_mod_n_max', 'spec_ngram_mod_n_match'],
		'Chat'             => ['alias', 'jinja', 'reasoning_effort'],
		'Other'            => ['extra_flags'],
	];

	/**
	 * $help plus, for every field whose flag exists in the engine's own --help,
	 * the engine's wording ('upstream', 'upstream_flags') and whether it has
	 * changed since our notes were reviewed ('stale'; needs a 'reviewed' hash).
	 *
	 * @param array<string,array<string,mixed>> $help
	 * @param array<string,array{flags:string,text:string}> $entries from HelpParser::parse()
	 * @return array<string,array<string,mixed>>
	 */
	public static function withUpstream(array $help, array $entries): array
	{
		$index = HelpParser::aliasIndex($entries);
		foreach ($help as $name => $e) {
			$m = HelpParser::match($entries, $index, (string)($e['flag'] ?? ''));
			if ($m === null) {
				continue;
			}
			$help[$name]['upstream']       = $m['text'];
			$help[$name]['upstream_flags'] = $m['flags'];
			$help[$name]['stale']          = isset($e['reviewed']) && $e['reviewed'] !== HelpParser::hash($m['text']);
		}
		return $help;
	}

	/**
	 * Int fields whose spinner steps through 1, 2, 3, 4, 6, 8, 12, 16, ...
	 * (2^k and 2^k + 2^(k-1)) instead of by 1. Value = lowest allowed value.
	 * Any typed value is still accepted.
	 */
	public const POW2_STEP = ['ctx_size' => 0, 'batch_size' => 1, 'ubatch_size' => 1];

	public const HELP_FILE = __DIR__ . '/../../resources/field_help.json';

	/** @var array<string, array{label:string,flag:string,level:string,upstream_default:string,short:string,notes:string,reviewed?:string}>|null */
	private static ?array $loaded = null;

	/**
	 * Field help from resources/field_help.json, the single source of the
	 * help shown on the preset form. Loaded once per request.
	 *
	 * @return array<string, array{label:string,flag:string,level:string,upstream_default:string,short:string,notes:string,reviewed?:string}>
	 */
	public static function load(): array
	{
		if (self::$loaded === null) {
			try {
				$data = jsonDecode(@file_get_contents(self::HELP_FILE));
			}
			catch (JsonException) {
				$data = null;
			}
			if (!is_array($data)) {
				throw new \RuntimeException('Cannot read or parse ' . self::HELP_FILE);
			}
			self::$loaded = $data;
		}
		return self::$loaded;
	}
}
