<?php

declare(strict_types=1);

namespace LlmChooser\Process;

use LlmChooser\Engine\EngineRepository;
use LlmChooser\Memory\Allocation;
use LlmChooser\Memory\MemoryService;
use LlmChooser\Preset\Preset;
use LlmChooser\Preset\PresetRepository;
use RuntimeException;
use function LlmChooser\Config\ensureDir;

/**
 * Starts, watches and stops llama-server instances.
 *
 * The rules that shape this class:
 * - A PID is never trusted on its own. PIDs get reused, so isOurs() also
 *   requires the recorded --port to appear in the process command line
 *   before anything is signalled.
 * - Nothing blocks the caller except waitUntilReady(), which exists so the
 *   CLI can wait while the web UI polls refresh().
 * - Stopped instances are removed from state; the log file stays on disk,
 *   which is where the reason for a failure lives.
 */
final readonly class ProcessManager
{
	public function __construct(
		private PresetRepository $presets,
		private EngineRepository $engines,
		private RuntimeState $state,
		private MemoryService $memory,
		private string $log_dir,
		private CommandBuilder $builder = new CommandBuilder(),
		private ProcessControl $proc = new ProcessControl(),
		private HealthChecker $health = new HealthChecker(),
		private int $stop_timeout_seconds = 15,
		private int $release_timeout_seconds = 15,
	) {}

	public function start(string $preset_id, bool $force = false): Instance
	{
		$this->reconcile();

		// Already up? Starting twice is a no-op, not an error. An instance in
		// error state does not count: it gets replaced.
		$existing = $this->state->get($preset_id);
		if ($existing !== null && $existing->isLive()) {
			return $existing;
		}

		// Marked in error because its process could not be found, yet it is
		// ours and alive now: the earlier check was wrong (e.g. a transient
		// failure). Take it back instead of starting a second copy, which
		// would also fail admission against its own memory.
		if ($existing !== null && self::lostProcess($existing) && $this->isOurs($existing)) {
			error_log("LlmChooser: {$preset_id}: recovered PID {$existing->pid} (was: {$existing->message})");
			return $this->state->update(static function ($c) use ($preset_id): void {
				$c[$preset_id]->status  = Instance::LOADING; // refresh() confirms READY
				$c[$preset_id]->message = 'recovered after a failed process check';
			})[$preset_id];
		}

		// An instance in error may still have a live process (e.g. "not ready
		// after 600s" only gives up waiting; it does not kill the server).
		// Replacing its state entry would orphan that process, so stop it.
		if ($existing !== null) {
			$this->stop($preset_id);
		}

		$preset = $this->presets->load($preset_id);
		if (!$preset->enabled) {
			throw new RuntimeException("Preset '{$preset_id}' is disabled. Enable it first.");
		}
		$engine = $this->engines->load($preset->engine_id);

		if ($force) {
			$allocation = $this->memory->estimate($preset);
		} else {
			$running = [];
			foreach ($this->state->all() as $i) {
				if ($i->isLive() && $i->allocation !== []) {
					$running[] = Allocation::fromArray($i->allocation);
				}
			}
			$result = $this->memory->admit($preset, $running);
			if (!$result->fits) {
				throw new AdmissionException($result);
			}
			// admit() refreshed the topology; estimate once more for storage.
			$allocation = $this->memory->estimate($preset);
		}

		$port = (new PortAllocator($this->presets))->portFor($preset, $engine);
		if (!PortAllocator::isFree($engine->host, $port)) {
			throw new RuntimeException("Port {$port} is already in use");
		}

		$cmd = $this->builder->build($preset, $engine, $port);

		ensureDir($this->log_dir);
		$log_file = $this->log_dir . '/' . $preset_id . '-' . date('Ymd-His') . '.log';
		file_put_contents($log_file, '# ' . date('c') . ' ' . $cmd->toString() . "\n");

		$argv = self::detachedArgv($cmd->argv);
		$env  = array_merge(getenv(), $cmd->env);
		$proc = proc_open($argv, [
			0 => ['file', '/dev/null', 'r'],
			1 => ['file', $log_file, 'a'],
			2 => ['file', $log_file, 'a'],
		], $pipes, null, $env);

		if ($proc === false) {
			throw new RuntimeException('Failed to start process');
		}
		$pid = proc_get_status($proc)['pid'];
		// Deliberately no proc_close(): it would block until the server exits.

		$this->state->update(static function ($c) use ($preset_id, $pid, $engine, $port, $log_file, $cmd, $allocation): void {
			$c[$preset_id] = new Instance([
				'preset_id'  => $preset_id,
				'pid'        => $pid,
				'host'       => $engine->host,
				'port'       => $port,
				'started_at' => time(),
				'status'     => Instance::LOADING,
				'log_file'   => $log_file,
				'command'    => $cmd->toString(),
				'allocation' => $allocation->toArray(),
				'last_used'  => time(),
			]);
		});

		return $this->state->get($preset_id);
	}

	/**
	 * Wrap $argv so the child (a) runs in its own session and (b) does not
	 * inherit this process's open descriptors.
	 *
	 * (a) lets an instance survive the CLI or web request that started it;
	 * setsid does not fork here, so the PID we record is the server's.
	 *
	 * (b) matters under `php -S`: its listening socket is not close-on-exec,
	 * so a model server started from a request would keep the web port bound
	 * after the web server restarts ("Address already in use"). bash closes
	 * every descriptor above 2, then execs the real command (same PID).
	 * Without bash or /dev/fd the command is returned with setsid only.
	 *
	 * @param list<string> $argv
	 * @return list<string>
	 */
	public static function detachedArgv(array $argv): array
	{
		if (is_executable('/bin/bash') && is_dir('/dev/fd')) {
			$close = 'for f in /dev/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; exec "$@"';
			$argv  = ['/bin/bash', '-c', $close, 'bash', ...$argv];
		}
		if (is_executable('/usr/bin/setsid')) {
			array_unshift($argv, '/usr/bin/setsid');
		}
		return $argv;
	}

	/**
	 * Start a preset, making room if needed: when admission refuses, stop
	 * the least-recently-used OTHER instances one at a time until it fits.
	 * Only if nothing is left to stop does the AdmissionException propagate.
	 *
	 * @return list<string> ids that were stopped to make room
	 */
	public function startEvicting(string $preset_id, ?Instance &$started = null): array
	{
		$evicted = [];
		while (true) {
			try {
				// After an eviction, allow driver-release time before naming
				// the next victim: stale "available" readings would otherwise
				// evict more instances than the freed memory actually needs.
				$started = $evicted === []
					? $this->start($preset_id)
					: $this->startAllowingRelease($preset_id);
				return $evicted;
			} catch (AdmissionException $e) {
				$victims = [];
				foreach ($this->state->all() as $i) {
					if ($i->preset_id !== $preset_id && $i->isLive()) {
						$victims[] = $i;
					}
				}
				if ($victims === []) {
					throw $e;
				}
				usort($victims, static fn($a, $b): int => $a->last_used <=> $b->last_used);
				$this->stop($victims[0]->preset_id);
				$evicted[] = $victims[0]->preset_id;
			}
		}
	}

	/** Update statuses without waiting for anything. */
	public function refresh(): InstanceCollection
	{
		return $this->state->update(function ($c): void {
			foreach ($c as $i) {
				if (!$i->isLive()) {
					continue;
				}
				if (($why = $this->whyNotOurs($i)) !== null) {
					error_log("LlmChooser: {$i->preset_id}: PID {$i->pid} {$why}; marked error");
					$i->status  = Instance::ERROR;
					$i->message = self::MSG_EXITED . $this->tailOfLog($i);
					continue;
				}
				[$state] = $this->health->check($i->host, $i->port, 1.0);
				if ($state === HealthChecker::READY) {
					$i->status = Instance::READY;
				} elseif ($state === HealthChecker::LOADING) {
					$i->status = Instance::LOADING;
				}
				// unreachable: leave as is, it may still be starting up.
			}
		});
	}

	/** Block until the instance is ready, errors, or the timeout passes. */
	public function waitUntilReady(string $preset_id, int $timeout_seconds = 600): Instance
	{
		$deadline = microtime(true) + $timeout_seconds;
		while (true) {
			$this->refresh();
			$i = $this->state->get($preset_id);
			if ($i === null) {
				throw new RuntimeException("No instance for preset {$preset_id}");
			}
			if (in_array($i->status, [Instance::READY, Instance::ERROR], true)) {
				return $i;
			}
			if (microtime(true) >= $deadline) {
				$this->state->update(static function ($c) use ($preset_id, $timeout_seconds): void {
					$i = $c[$preset_id];
					$i->status  = Instance::ERROR;
					$i->message = "not ready after {$timeout_seconds}s";
				});
				return $this->state->get($preset_id);
			}
			usleep(500000);
		}
	}

	/**
	 * Enable or disable a preset. Disabling also stops it and clears any
	 * leftover state row (an errored instance included).
	 *
	 * @return bool True if a live instance was stopped.
	 */
	public function setEnabled(string $preset_id, bool $enabled): bool
	{
		$was_running = false;
		if (!$enabled) {
			$this->reconcile();
			$i = $this->state->get($preset_id);
			if ($i !== null) {
				$was_running = $i->isLive();
				$this->stop($preset_id);
			}
		}
		$this->presets->setEnabled($preset_id, $enabled);
		return $was_running;
	}

	public function stop(string $preset_id): void
	{
		$i = $this->state->get($preset_id);
		if ($i === null) {
			return;
		}

		if ($this->isOurs($i)) {
			$this->proc->signal($i->pid, 'TERM');
			if ($this->waitWhileAlive($i->pid, $this->stop_timeout_seconds)) {
				$this->proc->signal($i->pid, 'KILL');
				$this->waitWhileAlive($i->pid, 2);
			}
		}

		$this->state->update(static function ($c) use ($preset_id): void {
			unset($c[$preset_id]);
		});
	}

	/**
	 * Stop, then start. A killed llama-server releases its pinned GTT/VRAM
	 * in the driver only seconds AFTER the process is reaped, so an immediate
	 * admission check would measure the dying instance's memory as still
	 * held and refuse a restart that fits. Retry admission briefly before
	 * giving up; a genuine over-commit still fails, just later.
	 */
	public function restart(string $preset_id, bool $force = false): Instance
	{
		$this->stop($preset_id);
		return $this->startAllowingRelease($preset_id, $force);
	}

	/**
	 * start() with a bounded grace period for driver memory release: on
	 * admission refusal, re-check every second up to releaseTimeoutSeconds.
	 */
	private function startAllowingRelease(string $preset_id, bool $force = false): Instance
	{
		$deadline = microtime(true) + $this->release_timeout_seconds;
		while (true) {
			try {
				return $this->start($preset_id, $force);
			} catch (AdmissionException $e) {
				if (microtime(true) >= $deadline) {
					throw $e;
				}
				sleep(1);
			}
		}
	}

	/**
	 * Reconcile state against real processes. Called when the web app or CLI
	 * comes up, since either the manager or the host may have restarted.
	 *
	 * Instances already in error are kept so the message can be read; they go
	 * away on stop() or are replaced by start().
	 */
	public function reconcile(): InstanceCollection
	{
		return $this->state->update(function ($c): void {
			foreach ($c as $i) {
				if (!$i->isLive()) {
					continue;
				}
				if (($why = $this->whyNotOurs($i)) !== null) {
					error_log("LlmChooser: {$i->preset_id}: PID {$i->pid} {$why}; marked error");
					$i->status  = Instance::ERROR;
					$i->message = self::MSG_NOT_FOUND;
				}
			}
		});
	}

	/**
	 * llama-server processes started from one of our engine binaries (or a
	 * preset's binary override) that no recorded instance accounts for.
	 * These are invisible to the dashboard, yet still hold their model in
	 * memory. Matching on OUR binaries, not on the name "llama-server",
	 * means an unrelated server someone else runs is never listed.
	 *
	 * 'adopt' is the preset this server can be adopted into, or null: the
	 * preset named by its --alias (LlmChooser always passes the preset id
	 * there), when that preset exists and has no live instance. 'differs'
	 * is true when the process's command line is not what the preset builds
	 * now (edited preset or engine, older LlmChooser): it then runs with
	 * older settings until restarted.
	 *
	 * @return list<array{pid:int,rss:int,port:string,model:string,args:string,alias:string,adopt:?string,differs:bool}>
	 */
	public function orphans(): array
	{
		$binaries = [];
		foreach ($this->engines->loadAll() as $e) {
			if ($e->binary_path_default !== '') {
				$binaries[$e->binary_path_default] = true;
			}
		}
		foreach ($this->presets->loadAll() as $p) {
			if ($p->binary_path !== '') {
				$binaries[$p->binary_path] = true;
			}
		}

		$managed = [];
		$live    = [];
		foreach ($this->state->all() as $id => $i) {
			$managed[$i->pid] = true;
			if ($i->isLive()) {
				$live[$id] = true;
			}
		}

		$out = [];
		foreach ($this->proc->listProcesses() as $p) {
			if (isset($managed[$p['pid']]) || $p['pid'] === getmypid()) {
				continue;
			}
			// argv[0], or argv[1] when the binary is a script run by an interpreter.
			$tokens = preg_split('/\s+/', $p['args'], 3) ?: [];
			if (!isset($binaries[$tokens[0] ?? '']) && !isset($binaries[$tokens[1] ?? ''])) {
				continue;
			}
			$port  = preg_match('/--port\s+(\d+)/', $p['args'], $m) ? $m[1] : '?';
			$alias = preg_match('/--alias\s+(\S+)/', $p['args'], $m) ? $m[1] : '';
			[$adopt, $differs] = $this->adoptionCandidate($alias, $port, $p['args'], $live);
			$out[] = $p + [
				'port'    => $port,
				'model'   => preg_match('/--model\s+(\S+)/', $p['args'], $m) ? basename($m[1]) : '?',
				'alias'   => $alias,
				'adopt'   => $adopt,
				'differs' => $differs,
			];
		}
		return $out;
	}

	/**
	 * Stop untracked servers: all of them, or just $pid. The list is always
	 * recomputed here, so a PID from a stale page can never signal a process
	 * that has since become something else.
	 *
	 * @return int how many were signalled
	 */
	public function killOrphans(?int $pid = null): int
	{
		$n = 0;
		foreach ($this->orphans() as $o) {
			if ($pid !== null && $o['pid'] !== $pid) {
				continue;
			}
			$this->proc->signal($o['pid'], 'TERM');
			if ($this->waitWhileAlive($o['pid'], $this->stop_timeout_seconds)) {
				$this->proc->signal($o['pid'], 'KILL');
			}
			$n++;
		}
		return $n;
	}

	/**
	 * [preset id or null, command differs from what the preset builds now].
	 *
	 * @param array<string,true> $live preset ids with a live instance
	 * @return array{0:?string,1:bool}
	 */
	private function adoptionCandidate(string $alias, string $port, string $args, array $live): array
	{
		if ($alias === '' || !ctype_digit($port) || isset($live[$alias])) {
			return [null, false];
		}
		try {
			$preset = $this->presets->load($alias);
			$cmd    = $this->builder->build($preset, $this->engines->load($preset->engine_id), (int)$port);
		} catch (\Throwable) {
			return [null, false];
		}
		// ps shows argv joined by spaces (quoting lost); our args carry none.
		return [$alias, implode(' ', $cmd->argv) !== $args];
	}

	/**
	 * Take over an untracked server as the instance of the preset named by
	 * its --alias (see orphans()). The list is recomputed here, so a PID
	 * from a stale page is never adopted. A disabled preset is enabled: the
	 * user evidently runs it.
	 *
	 * @throws RuntimeException when $pid is not an adoptable untracked server
	 */
	public function adopt(int $pid): Instance
	{
		$orphan = null;
		foreach ($this->orphans() as $o) {
			if ($o['pid'] === $pid) {
				$orphan = $o;
			}
		}
		if ($orphan === null) {
			throw new RuntimeException("PID {$pid} is not an untracked server");
		}
		$id = $orphan['adopt'];
		if ($id === null) {
			throw new RuntimeException("PID {$pid} has no preset to adopt it into"
				. ($orphan['alias'] !== '' ? " (alias '{$orphan['alias']}' is unknown or already running)" : ' (no --alias)'));
		}

		$preset = $this->presets->load($id);
		if (!$preset->enabled) {
			$this->presets->setEnabled($id, true);
		}
		try {
			$allocation = $this->memory->estimate($preset)->toArray();
		} catch (\Throwable) {
			$allocation = [];
		}
		$host = preg_match('/--host\s+(\S+)/', $orphan['args'], $m) ? $m[1] : $this->engines->load($preset->engine_id)->host;
		$log  = $this->proc->stdoutPath($pid);
		$dir  = realpath($this->log_dir);
		if ($log === null || $dir === false || !str_starts_with($log, $dir . '/')) {
			$log = '';
		}
		$elapsed = $this->proc->elapsedSeconds($pid) ?? 0;

		$this->state->update(static function ($c) use ($id, $pid, $host, $orphan, $log, $elapsed, $allocation): void {
			$c[$id] = new Instance([
				'preset_id'  => $id,
				'pid'        => $pid,
				'host'       => $host,
				'port'       => (int)$orphan['port'],
				'started_at' => time() - $elapsed,
				'status'     => Instance::LOADING, // the next refresh() health check settles it
				'message'    => $orphan['differs'] ? 'adopted; running with older settings — restart to apply the preset' : '',
				'log_file'   => $log,
				'command'    => $orphan['args'],
				'allocation' => $allocation,
				'last_used'  => time(),
			]);
		});

		return $this->state->get($id);
	}

	/** @return InstanceCollection instances with status loading or ready */
	public function running(): InstanceCollection
	{
		$all = $this->refresh();
		$out = new InstanceCollection();
		foreach ($all as $id => $i) {
			if ($i->isLive()) {
				$out[$id] = $i;
			}
		}
		return $out;
	}

	/**
	 * Does this PID belong to the instance we recorded?
	 *
	 * The --port check is the part that matters: without it, a recycled PID
	 * that happens to belong to something else would be reported alive and
	 * then signalled.
	 */
	private function isOurs(Instance $i): bool
	{
		return $this->whyNotOurs($i) === null;
	}

	/** null when the PID is ours, else the reason (for the log). */
	private function whyNotOurs(Instance $i): ?string
	{
		if (!$this->proc->isAlive($i->pid)) {
			return 'not alive';
		}
		$cmdline = $this->proc->commandLine($i->pid);
		if ($cmdline === null) {
			return 'alive but command line unreadable';
		}
		if (!str_contains($cmdline, '--port ' . $i->port)) {
			return "alive but not on --port {$i->port} (" . substr($cmdline, 0, 120) . ')';
		}
		return null;
	}

	/** Messages set when a recorded process failed the isOurs() check. */
	private const MSG_NOT_FOUND = 'process not found (LlmChooser or host restarted?)';
	private const MSG_EXITED    = 'process exited';

	/** Was this instance put in error because its process check failed? */
	private static function lostProcess(Instance $i): bool
	{
		return $i->status === Instance::ERROR
			&& (str_starts_with($i->message, self::MSG_NOT_FOUND) || str_starts_with($i->message, self::MSG_EXITED));
	}

	/** @return bool true if still alive when the wait ran out */
	private function waitWhileAlive(int $pid, int $seconds): bool
	{
		$deadline = microtime(true) + $seconds;
		while (microtime(true) < $deadline) {
			if (!$this->proc->isAlive($pid)) {
				return false;
			}
			usleep(200000);
		}
		return $this->proc->isAlive($pid);
	}

	/** Last few log lines, appended to an error message — that is where the
	 *  reason for a failed start actually lives. */
	private function tailOfLog(Instance $i): string
	{
		if ($i->log_file === '' || !is_file($i->log_file)) {
			return '';
		}
		$lines = file($i->log_file, FILE_IGNORE_NEW_LINES);
		if ($lines === false || $lines === []) {
			return '';
		}
		return ': ' . implode(' | ', array_slice($lines, -5));
	}
}
