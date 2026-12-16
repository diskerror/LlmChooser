# Changelog

Branches: features land on `dev`; bug fixes go to `master` and are merged into `dev`.

## 0.10.1 — 2026-12-16

- New `GET /slots` on the web port: llama-server's own `/slots` for every
  ready model, joined into one list, each slot tagged with `preset_id`. With
  one model loaded it matches that server's reply, so tools that ask
  llama-server "is any slot processing?" (for example a script that pauses
  Folding@home while you generate) can point at LlmChooser instead. Models
  whose `/slots` cannot be read (e.g. `--no-slots`) are left out.

## 0.10.0 — 2026-12-02

- Preset field `no_context_shift` is now `context_shift` (on/off, default off;
  same llama-server behaviour). Presets saved with the old key are converted
  when loaded and use the new key the next time they are saved. A preset saved
  by this version loses the setting if you go back to 0.9.x.
- Default for `spec_draft_n_max` is now 3, matching llama.cpp and the help
  text (it was 16). Presets that already have a saved value keep it.
- Fix: the "advanced mode" checkbox on the preset form did nothing, because
  the stylesheet overrode the `hidden` attribute. Group headings whose rows are
  all hidden now disappear too; "Other" (extra flags) is always shown.
- Dashboard: the status message at the top of a page blinks once, then fades
  out after 10 s and the page below moves up. Error boxes in the page body are
  unchanged.
- Dashboard: Loaded panel gains a PID column; Uptime and Last used share one
  monospace cell as `HH:MM:SS` over `HH:MM:SS`.
- Memory estimates read `113.8 + 51.1` (resident + memory-mapped) instead of
  "+ 51.1 mapped"; hovering the second number explains both. The CLI output is
  unchanged.

## 0.9.1 — 2026-11-29

- Fix: a running server could be reported lost (and orphaned by a second start)
  when the host was too short of memory to fork `kill`/`ps`. Liveness checks now
  use `posix_kill()` and `/proc` on Linux; `start()` takes back an instance whose
  saved PID is still ours.
- Speculative methods (`--spec-type`) are a multiple-choice field: checkboxes
  grouped by family (Draft, N-gram), ngram-mod size settings greyed while their
  family is unticked.

## 0.9.0 — 2026-11-26

First tagged release. Web dashboard + CLI for running llama.cpp `llama-server`
presets on one host, with an OpenAI-compatible `/v1` proxy.

- Presets and engines as JSON, generated preset form with llama-server help.
- Memory estimates per device (weights, KV, recurrent, draft, mmproj), split
  into resident vs memory-mapped bytes; admission check against free memory;
  uncached read-per-token hint for streamed MoE experts.
- Start/stop/health, n-gram speculative decoding support, load modes.
- Untracked llama-server processes: Adopt (by `--alias`) or Kill.
- Linux (systemd: php -S system/user, nginx + php-fpm) and Apple Silicon
  macOS (launchd) via `install.sh`.
- PHP 8.2+.
