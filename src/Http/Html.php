<?php

declare(strict_types=1);

namespace LlmChooser\Http;

use LlmChooser\Cli\Format;
use LlmChooser\Memory\Allocation;

final class Html
{
	public static function e(mixed $v): string
	{
		return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	/**
	 * Full page. $body is already-escaped HTML. $msg is plain text (escaped here).
	 * $head is extra already-escaped markup inserted before </head> (e.g. a
	 * meta-refresh, see the dashboard's loading state). $path is the current
	 * request path, used to mark the active tab (GUI-DESIGN.md §2).
	 * $summary is the plain-text header status line (GUI-DESIGN.md §2:
	 * "host · 3 running · RAM 61/124 GB"), escaped here.
	 */
	public static function page(string $title, string $body, string $msg = '', string $head = '', string $path = '', string $summary = ''): string
	{
		$flash = $msg !== '' ? '<p class="flash flash-top">' . self::e($msg) . '</p>' : '';
		$sum   = $summary !== '' ? '<span class="summary">' . self::e($summary) . '</span>' : '';
		return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . self::e($title) . ' · LlmChooser</title>'
			. '<link rel="stylesheet" href="/assets/style.css">'
			// No JS: help panels are permanently open (GUI-DESIGN.md §4).
			. '<noscript><style>.help{display:block!important}</style></noscript>'
			. $head . '</head><body>'
			. '<header class="topbar"><a href="/" class="brand">LlmChooser</a>'
			. '<nav class="tabs">' . self::tabLinks($path) . '</nav>' . $sum . '</header>'
			. '<main><h1>' . self::e($title) . '</h1>' . $flash . $body . '</main>'
			. '<script src="/assets/app.js" defer></script>'
			. '</body></html>';
	}

	/** The four tabs; active rule per GUI-DESIGN.md §2. */
	private static function tabLinks(string $path): string
	{
		$out = '';
		foreach (['/' => 'Dashboard', '/presets' => 'Presets', '/models' => 'Models', '/engines' => 'Engines'] as $href => $label) {
			$active = match ($href) {
				'/'        => $path === '/' || $path === '',
				'/presets' => $path === '/presets' || str_starts_with($path, '/presets/'),
				'/models'  => $path === '/models' || str_starts_with($path, '/models/'),
				default    => $path === '/engines' || str_starts_with($path, '/engines/'),
			};
			$out .= '<a href="' . self::e($href) . '"' . ($active ? ' class="active"' : '') . '>'
				. self::e($label) . '</a> ';
		}
		return rtrim($out);
	}

	/** A one-button POST form. */
	public static function postButton(string $action, string $label, string $class = '', string $confirm = '', string $form_class = '', array $form_attrs = []): string
	{
		$onsubmit = $confirm !== '' ? ' onsubmit="return confirm(' . self::e(json_encode($confirm)) . ')"' : '';
		$attrs    = '';
		foreach ($form_attrs as $k => $v) {
			$attrs .= ' ' . self::e($k) . '="' . self::e($v) . '"';
		}
		$cls = trim('inline ' . $form_class);
		return '<form method="post" action="' . self::e($action) . '" class="' . self::e($cls) . '"' . $onsubmit . $attrs . '>'
			. '<button type="submit" class="' . self::e($class) . '">' . self::e($label) . '</button></form>';
	}

	/**
	 * Attribute string for an element: string key => key="value", int key
	 * => bare attribute (value is its name), false => omitted.
	 *
	 * @param array<int|string,string|bool> $attrs
	 */
	public static function attrs(array $attrs): string
	{
		$a = '';
		foreach ($attrs as $k => $v) {
			if ($v === false) {
				continue;
			}
			$a .= is_int($k) ? ' ' . self::e($v) : ' ' . self::e($k) . '="' . self::e($v) . '"';
		}
		return $a;
	}

	/** <option> list with the one equal to $selected marked. @param list<string> $opts */
	public static function options(array $opts, string $selected): string
	{
		$out = '';
		foreach ($opts as $opt) {
			$out .= '<option value="' . self::e($opt) . '"' . ($selected === $opt ? ' selected' : '') . '>' . self::e($opt) . '</option>';
		}
		return $out;
	}

	/** Hidden-first checkbox: an unchecked box still submits 0. $extra is appended raw (e.g. a title attribute). */
	public static function checkbox(string $name, bool $checked, string $extra = ''): string
	{
		return '<input type="hidden" name="' . self::e($name) . '" value="0">'
			. '<input type="checkbox" name="' . self::e($name) . '" value="1"' . ($checked ? ' checked' : '') . $extra . '>';
	}

	/** Hover popup on "113.8 + 51.1": what the two numbers are. */
	public const MAPPED_TIP = 'First number: memory the model holds resident; it counts against free memory. '
		. 'Second number (+): memory-mapped weights, read from disk on demand and kept in page cache. '
		. 'They do not have to fit, but if larger than free RAM the model streams from disk and runs slower.';

	public const MAPPED_TITLE = 'Memory-mapped: read from disk on demand and kept in page cache. '
		. 'It does not have to fit (start is not refused); if it is larger than free RAM, the model streams from disk and runs slower.';

	/** "≈ 2.0 GiB read per token if uncached." — '' when nothing mapped is read per token. */
	public static function readPerToken(Allocation $a): string
	{
		return $a->read_per_token > 0
			? '≈ ' . Format::humanBytes($a->read_per_token) . ' read per token if uncached.'
			: '';
	}

	public const STREAMS_TITLE = 'Mapped part is larger than free RAM: it will stream from disk, so the model runs slower.';

	/**
	 * " + 51.1 GB mapped" after a memory estimate, '' when nothing is mapped.
	 * $streams adds a warning sign (mapped part larger than free RAM).
	 *
	 * @param callable(int):string $format Byte formatter used for the number next to it.
	 */
	public static function mapped(?Allocation $a, callable $format, string $unit = '', bool $streams = false): string
	{
		if ($a === null || $a->mappedBytes() === 0) {
			return '';
		}
		$tip = self::MAPPED_TIP . ($a->read_per_token > 0 ? ' ' . self::readPerToken($a) : '');
		return ' <span class="mapped" data-tip="' . self::e($tip) . '">+ '
			. self::e($format($a->mappedBytes()) . $unit) . '</span>'
			. ($streams ? ' <span class="streams" title="' . self::e(self::STREAMS_TITLE) . '">⚠</span>' : '');
	}
}
