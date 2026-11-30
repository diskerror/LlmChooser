# Changelog

Branches: features land on `dev`; bug fixes go to `master` and are merged into `dev`.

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
