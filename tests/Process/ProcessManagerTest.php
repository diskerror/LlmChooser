<?php

declare(strict_types=1);

namespace LlmChooser\Tests\Process;

use LlmChooser\Engine\Engine;
use LlmChooser\Engine\EngineRepository;
use LlmChooser\Memory\Device;
use LlmChooser\Memory\FixedTopologyProbe;
use LlmChooser\Memory\MemoryService;
use LlmChooser\Memory\MemoryTopology;
use LlmChooser\Preset\Preset;
use LlmChooser\Preset\PresetRepository;
use LlmChooser\Process\AdmissionException;
use LlmChooser\Process\Instance;
use LlmChooser\Process\ProcessControl;
use LlmChooser\Process\ProcessManager;
use LlmChooser\Process\RuntimeState;
use LlmChooser\Tests\Fixtures\FakeServer;
use LlmChooser\Tests\Fixtures\ScriptedTopologyProbe;
use LlmChooser\Tests\Model\GgufFixture;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Starts REAL processes (the fake llama-server). Every started process is
 * stopped in tearDown(), even when the test fails midway.
 */
class ProcessManagerTest extends TestCase
{
    private string $dir;
    private PresetRepository $presets;
    private EngineRepository $engines;
    private RuntimeState $state;
    private ProcessManager $pm;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/llmchooser-pm-' . uniqid('', true);

        $bin = FakeServer::makeBinary($this->dir . '/bin');
        GgufFixture::model($this->dir . '/models/m.gguf', 'llama', 5000);

        $this->engines = new EngineRepository($this->dir . '/engines');
        $this->engines->save(new Engine([
            'id' => 'e',
            'host' => '127.0.0.1',
            'binary_path_default' => $bin,
            'port_range' => ['min' => 5850, 'max' => 5869],
        ]));

        $this->presets = new PresetRepository($this->dir . '/presets');
        $this->presets->save(new Preset([
            'id' => 'p1',
            'engine_id' => 'e',
            'model_path' => $this->dir . '/models/m.gguf',
        ]));

        $this->state = new RuntimeState($this->dir . '/state.json');
        $this->pm = $this->manager(100);
    }

    private function manager(float $available_gb): ProcessManager
    {
        $g = 1024 ** 3;
        $topo = new MemoryTopology([
            new Device('cpu', Device::KIND_RAM, 100 * $g, (int)($available_gb * $g)),
            new Device('gpu0', Device::KIND_VRAM, $g / 2, (int)($available_gb * $g / 2), 'cpu'),
        ]);
        return new ProcessManager(
            $this->presets,
            $this->engines,
            $this->state,
            new MemoryService(new FixedTopologyProbe($topo)),
            $this->dir . '/logs',
            stop_timeout_seconds: 2,
        );
    }

    protected function tearDown(): void
    {
        // setUp() may have failed partway, so nothing here may assume the
        // services exist — but if a process is running it MUST be stopped.
        if (isset($this->state, $this->pm)) {
            foreach ($this->state->all() as $id => $instance) {
                $this->pm->stop((string)$id);
            }
        }
        putenv('FAKE_LOAD_MS');
        putenv('FAKE_EXIT_AFTER_MS');
        putenv('FAKE_IGNORE_TERM');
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

    public function test_start_wait_stop(): void
    {
        $i = $this->pm->start('p1');
        $this->assertSame(Instance::LOADING, $i->status);
        $this->assertGreaterThan(0, $i->pid);
        $this->assertSame(5850, $i->port);
        $this->assertFileExists($i->log_file);
        $this->assertStringStartsWith('# ', (string)file_get_contents($i->log_file));

        $ready = $this->pm->waitUntilReady('p1', 10);
        $this->assertSame(Instance::READY, $ready->status);

        $pid = $i->pid;
        $this->pm->stop('p1');

        $this->assertNull($this->state->get('p1'));
        // Give the OS a beat to tear the process down.
        usleep(300000);
        $this->assertFalse((new ProcessControl())->isAlive($pid));
    }

    public function test_start_twice_is_noop(): void
    {
        $a = $this->pm->start('p1');
        $b = $this->pm->start('p1');
        $this->assertSame($a->pid, $b->pid);
    }

    public function test_crash_becomes_error(): void
    {
        putenv('FAKE_EXIT_AFTER_MS=200');
        $this->pm->start('p1');

        $i = $this->pm->waitUntilReady('p1', 10);
        $this->assertSame(Instance::ERROR, $i->status);
        $this->assertStringContainsString('fake crash', $i->message);
    }

    public function test_sigkill_fallback(): void
    {
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('no pcntl');
        }
        putenv('FAKE_IGNORE_TERM=1');
        $i = $this->pm->start('p1');
        $this->pm->waitUntilReady('p1', 10);

        $t0  = microtime(true);
        $this->pm->stop('p1');
        // TERM is ignored, so stop() must wait out its 2 s timeout, then KILL.
        $elapsed = microtime(true) - $t0;
        $this->assertGreaterThanOrEqual(1.5, $elapsed);
        $this->assertLessThan(10, $elapsed);
        usleep(200000);
        $this->assertFalse((new ProcessControl())->isAlive($i->pid));
    }

    public function test_reconcile_marks_dead_process(): void
    {
        $i = $this->pm->start('p1');
        $this->pm->waitUntilReady('p1', 10);

        // Kill it behind the manager's back, as an OOM kill or a reboot would.
        (new ProcessControl())->signal($i->pid, 'KILL');
        usleep(300000);

        $this->pm->reconcile();
        $this->assertSame(Instance::ERROR, $this->state->get('p1')->status);
    }

    public function test_start_recovers_a_live_instance_wrongly_marked_lost(): void
    {
        // A failed process check (e.g. fork failure under memory pressure)
        // once marked a running server in error; the next start() then
        // dropped the record and tried a second copy, orphaning the first.
        $i = $this->pm->start('p1');
        $this->pm->waitUntilReady('p1', 10);
        foreach (['process not found (LlmChooser or host restarted?)', 'process exited'] as $msg) {
            $this->state->update(static function ($c) use ($msg): void {
                $c['p1']->status  = Instance::ERROR;
                $c['p1']->message = $msg;
            });
            $again = $this->pm->start('p1');
            $this->assertSame($i->pid, $again->pid, "no second process after '{$msg}'");
            $this->assertTrue($again->isLive());
            $this->assertTrue((new ProcessControl())->isAlive($i->pid));
        }
        $this->assertSame(Instance::READY, $this->pm->waitUntilReady('p1', 10)->status);
    }

    public function test_start_still_replaces_a_dead_lost_instance(): void
    {
        $i = $this->pm->start('p1');
        $this->pm->waitUntilReady('p1', 10);
        (new ProcessControl())->signal($i->pid, 'KILL');
        usleep(300000);
        $this->pm->reconcile();
        $this->assertSame(Instance::ERROR, $this->state->get('p1')->status);

        $new = $this->pm->start('p1');
        $this->assertNotSame($i->pid, $new->pid);
    }

    public function test_process_control_reads_own_process_without_ps(): void
    {
        $pc = new ProcessControl();
        $this->assertTrue($pc->isAlive(getmypid()));
        $this->assertStringContainsString('phpunit', (string)$pc->commandLine(getmypid()));
        $this->assertFalse($pc->isAlive(0));
        $this->assertNull($pc->commandLine(0));
    }

    public function test_pid_reuse_protection(): void
    {
        // This very PHPUnit process recorded as a "server" on a port it does
        // not serve. A PID-only check would report it alive; the --port check
        // in isOurs() must reject it, so reconcile errors it and stop() must
        // NOT signal it. If this test survives to its end, we did not kill
        // ourselves.
        $mypid = getmypid();
        $this->state->update(static function ($c) use ($mypid): void {
            $c['ghost'] = new Instance([
                'preset_id' => 'ghost',
                'pid'       => $mypid,
                'port'      => 5869,
                'status'    => Instance::READY,
            ]);
        });

        $this->pm->reconcile();
        $this->assertSame(Instance::ERROR, $this->state->get('ghost')->status);

        $this->pm->stop('ghost');
        $this->assertTrue((new ProcessControl())->isAlive($mypid), 'test process must still be alive');
    }

    public function test_admission_refused_and_forced(): void
    {
        $tiny = $this->manager(0.001); // 1 MB available
        try {
            $tiny->start('p1');
            $this->fail('expected AdmissionException');
        } catch (AdmissionException $e) {
            $this->assertStringContainsString('Not enough memory', $e->getMessage());
        }

        // force skips admission but still records the allocation.
        $i = $tiny->start('p1', force: true);
        $this->assertGreaterThan(0, $i->pid);
        $this->assertArrayHasKey('weights', $i->allocation['breakdown']);
    }

    public function test_port_busy(): void
    {
        $busy = stream_socket_server('tcp://127.0.0.1:5850', $errno, $errstr);
        $this->assertNotFalse($busy, 'could not occupy 5850 for the test');

        try {
            $this->presets->save(new Preset([
                'id' => 'p1',
                'engine_id' => 'e',
                'model_path' => $this->dir . '/models/m.gguf',
                'assigned_port' => 5850,
            ]));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('5850');
            $this->pm->start('p1');
        } finally {
            fclose($busy);
        }
    }

    public function test_start_refuses_disabled_preset(): void
    {
        $this->presets->setEnabled('p1', false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/disabled/i');
        $this->pm->start('p1');
    }

    public function test_disable_stops_running_instance(): void
    {
        $this->pm->start('p1');
        $this->assertTrue($this->pm->setEnabled('p1', false));
        $this->assertNull($this->state->get('p1'));
        $this->assertFalse($this->presets->load('p1')->enabled);
    }

    public function test_disable_clears_errored_row_without_reporting_running(): void
    {
        $this->state->update(static function ($c): void {
            $c['p1'] = new Instance(['preset_id' => 'p1', 'status' => Instance::ERROR, 'pid' => 0]);
        });
        $this->assertFalse($this->pm->setEnabled('p1', false));
        $this->assertNull($this->state->get('p1'));
    }

    public function test_enable_starts_nothing(): void
    {
        $this->presets->setEnabled('p1', false);
        $this->assertFalse($this->pm->setEnabled('p1', true));
        $this->assertTrue($this->presets->load('p1')->enabled);
        $this->assertNull($this->state->get('p1'));
    }

    /** A ProcessControl with a canned process list that records signals. */
    private function stubProc(array $list, array &$signals): ProcessControl
    {
        return new class($list, $signals) extends ProcessControl {
            public function __construct(private array $list, private array &$signals) {}
            public function listProcesses(): array { return $this->list; }
            public function isAlive(int $pid): bool { return false; }
            public function signal(int $pid, string $signal): void { $this->signals[] = "$signal:$pid"; }
        };
    }

    public function test_orphans_only_lists_our_binaries_and_untracked_pids(): void
    {
        $bin = $this->engines->load('e')->binary_path_default;
        $signals = [];
        $proc = $this->stubProc([
            ['pid' => 111, 'rss' => 1024, 'args' => "$bin --port 5851 --model /m/big.gguf"],
            ['pid' => 222, 'rss' => 1024, 'args' => "/usr/bin/php $bin --port 5852 --model /m/b.gguf"],
            ['pid' => 333, 'rss' => 1024, 'args' => '/other/llama-server --port 9999'],
            ['pid' => 444, 'rss' => 1024, 'args' => "$bin --port 5853"],
        ], $signals);
        // 444 is tracked in state, so it is not an orphan.
        $this->state->update(function ($c): void {
            $c['t'] = new Instance(['preset_id' => 't', 'pid' => 444, 'port' => 5853, 'status' => Instance::READY]);
        });
        $pm = $this->managerWith($proc);

        $o = $pm->orphans();
        $this->assertSame([111, 222], array_column($o, 'pid'));
        $this->assertSame('5851', $o[0]['port']);
        $this->assertSame('big.gguf', $o[0]['model']);

        $this->assertSame(1, $pm->killOrphans(222));
        $this->assertSame(['TERM:222'], $signals);
        $signals = [];
        $this->assertSame(2, $pm->killOrphans());
        $this->assertSame(['TERM:111', 'TERM:222'], $signals);
        // A pid that is not an orphan is never signalled.
        $signals = [];
        $this->assertSame(0, $pm->killOrphans(444));
        $this->assertSame([], $signals);
    }

    /** Process list for adoption tests: fixed elapsed time and stdout path. */
    private function adoptProc(array $list, ?string $stdout = null): ProcessControl
    {
        return new class($list, $stdout) extends ProcessControl {
            public function __construct(private array $list, private ?string $stdout) {}
            public function listProcesses(): array { return $this->list; }
            public function isAlive(int $pid): bool { return false; }
            public function signal(int $pid, string $signal): void {}
            public function elapsedSeconds(int $pid): ?int { return 120; }
            public function stdoutPath(int $pid): ?string { return $this->stdout; }
        };
    }

    /** What CommandBuilder makes for $id at $port, as ps shows it. */
    private function argsFor(string $id, int $port): string
    {
        $p = $this->presets->load($id);
        return implode(' ', (new \LlmChooser\Process\CommandBuilder())->build($p, $this->engines->load($p->engine_id), $port)->argv);
    }

    public function test_adopt_by_alias_writes_a_loading_row(): void
    {
        mkdir($this->dir . '/logs', 0775, true);
        $log = $this->dir . '/logs/p1-x.log';
        touch($log);
        $pm = $this->managerWith($this->adoptProc([['pid' => 501, 'rss' => 1, 'args' => $this->argsFor('p1', 5851)]], realpath($log)));

        $o = $pm->orphans();
        $this->assertSame('p1', $o[0]['alias']);
        $this->assertSame('p1', $o[0]['adopt']);
        $this->assertFalse($o[0]['differs']);

        $i = $pm->adopt(501);
        $this->assertSame([501, 5851, Instance::LOADING, '', '127.0.0.1'], [$i->pid, $i->port, $i->status, $i->message, $i->host]);
        $this->assertNotSame([], $i->allocation);
        $this->assertEqualsWithDelta(time() - 120, $i->started_at, 2);
        $this->assertSame(realpath($log), $i->log_file);
        $this->assertSame($this->argsFor('p1', 5851), $i->command);
        $this->assertSame([], $pm->orphans()); // tracked now
    }

    public function test_adopt_with_changed_settings_flags_them(): void
    {
        $pm = $this->managerWith($this->adoptProc([['pid' => 502, 'rss' => 1, 'args' => $this->argsFor('p1', 5852) . ' --temp 0.1']], '/var/log/elsewhere.log'));
        $this->assertTrue($pm->orphans()[0]['differs']);
        $i = $pm->adopt(502);
        $this->assertStringContainsString('older settings', $i->message);
        $this->assertSame('', $i->log_file); // outside storage/logs
    }

    public function test_adopt_enables_a_disabled_preset(): void
    {
        $this->presets->setEnabled('p1', false);
        $pm = $this->managerWith($this->adoptProc([['pid' => 503, 'rss' => 1, 'args' => $this->argsFor('p1', 5853)]]));
        $pm->adopt(503);
        $this->assertTrue($this->presets->load('p1')->enabled);
    }

    public function test_no_adoption_without_a_free_known_preset(): void
    {
        $bin  = $this->engines->load('e')->binary_path_default;
        $live = $this->argsFor('p1', 5854);
        $pm   = $this->managerWith($this->adoptProc([
            ['pid' => 504, 'rss' => 1, 'args' => "$bin --port 5855 --alias nope"],
            ['pid' => 505, 'rss' => 1, 'args' => "$bin --port 5856"],
            ['pid' => 506, 'rss' => 1, 'args' => $live],
        ]));
        $this->state->update(function ($c): void {
            $c['p1'] = new Instance(['preset_id' => 'p1', 'pid' => 999, 'port' => 5857, 'status' => Instance::READY]);
        });
        $this->assertSame([null, null, null], array_column($pm->orphans(), 'adopt'));
        foreach ([504, 505, 506, 777] as $pid) {
            try {
                $pm->adopt($pid);
                $this->fail("adopted {$pid}");
            } catch (RuntimeException) {
            }
        }
        $this->assertSame(999, $this->state->get('p1')->pid); // untouched
    }

    private function managerWith(ProcessControl $proc): ProcessManager
    {
        $g = 1024 ** 3;
        $topo = new MemoryTopology([
            new Device('cpu', Device::KIND_RAM, 100 * $g, 100 * $g),
            new Device('gpu0', Device::KIND_VRAM, $g / 2, 50 * $g, 'cpu'),
        ]);
        return new ProcessManager(
            $this->presets, $this->engines, $this->state,
            new MemoryService(new FixedTopologyProbe($topo)),
            $this->dir . '/logs',
            proc: $proc,
            stop_timeout_seconds: 2,
        );
    }

    private function topo(float $available_gb): MemoryTopology
    {
        $g = 1024 ** 3;
        return new MemoryTopology([
            new Device('cpu', Device::KIND_RAM, 100 * $g, (int)($available_gb * $g)),
            new Device('gpu0', Device::KIND_VRAM, $g / 2, (int)($available_gb * $g / 2), 'cpu'),
        ]);
    }

    private function scriptedManager(array $topos, int $release_timeout): ProcessManager
    {
        return new ProcessManager(
            $this->presets, $this->engines, $this->state,
            new MemoryService(new ScriptedTopologyProbe($topos)),
            $this->dir . '/logs',
            stop_timeout_seconds: 2,
            release_timeout_seconds: $release_timeout,
        );
    }

    public function test_restart_waits_for_driver_release(): void
    {
        // The first two admission checks still see the dying instance's
        // memory as held; the third sees it released and the restart fits.
        $this->pm->start('p1');
        $this->pm->waitUntilReady('p1', 10);

        $pm = $this->scriptedManager([$this->topo(0.001), $this->topo(0.001), $this->topo(100)], 5);

        $t0 = microtime(true);
        $i = $pm->restart('p1');
        $elapsed = microtime(true) - $t0;

        $this->assertGreaterThan(0, $i->pid);
        $this->assertSame(Instance::LOADING, $i->status);
        $this->assertGreaterThanOrEqual(1.9, $elapsed, 'must wait through two refusals');
        $this->assertLessThan(8, $elapsed);
    }

    public function test_restart_gives_up_after_release_timeout(): void
    {
        $this->pm->start('p1');
        $this->pm->waitUntilReady('p1', 10);

        $pm = $this->scriptedManager([$this->topo(0.001)], 2);

        $t0 = microtime(true);
        try {
            $pm->restart('p1');
            $this->fail('expected AdmissionException');
        } catch (AdmissionException $e) {
            $this->assertStringContainsString('Not enough memory', $e->getMessage());
        }
        $this->assertGreaterThanOrEqual(1.9, microtime(true) - $t0, 'must use the release window');
        $this->assertLessThan(6, microtime(true) - $t0);
        $this->assertNull($this->state->get('p1'), 'old instance stays stopped');
    }

    public function test_start_evicting_waits_for_release_before_next_victim(): void
    {
        // p2 does not fit while p1 runs. After evicting p1 the first check
        // is still stale; the retry inside the release window succeeds, so
        // exactly one victim is evicted.
        $this->pm->start('p1');
        $this->pm->waitUntilReady('p1', 10);
        $this->presets->save(new Preset([
            'id' => 'p2',
            'engine_id' => 'e',
            'model_path' => $this->dir . '/models/m.gguf',
        ]));

        $pm = $this->scriptedManager([$this->topo(0.001), $this->topo(0.001), $this->topo(100)], 5);

        $t0 = microtime(true);
        $evicted = $pm->startEvicting('p2', $started);
        $elapsed = microtime(true) - $t0;

        $this->assertSame(['p1'], $evicted);
        $this->assertNotNull($started);
        $this->assertGreaterThan(0, $started->pid);
        $this->assertGreaterThanOrEqual(0.9, $elapsed, 'must wait after eviction before retrying');
    }

    /** @return array<string, array{string, bool}> */
    public static function isLiveCases(): array
    {
        return [
            'loading' => [Instance::LOADING, true],
            'ready'   => [Instance::READY, true],
            'error'   => [Instance::ERROR, false],
            'stopped' => [Instance::STOPPED, false],
        ];
    }

    /** @dataProvider isLiveCases */
    public function test_isLive(string $status, bool $expected): void
    {
        $i = new Instance(['preset_id' => 'p1', 'status' => $status]);
        $this->assertSame($expected, $i->isLive());
    }

    /** Descriptors above 2 that a child started with $argv can see. */
    private function childFds(array $argv): array
    {
        $code = 'echo implode(",", array_filter(scandir("/dev/fd"), "is_numeric"));';
        $proc = proc_open([...$argv, PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $out  = stream_get_contents($pipes[1]);
        proc_close($proc);
        return array_values(array_filter(explode(',', $out), static fn(string $n): bool => (int)$n > 2));
    }

    public function test_detached_child_does_not_inherit_listening_socket(): void
    {
        if (!is_executable('/bin/bash') || !is_dir('/dev/fd')) {
            $this->markTestSkipped('needs /bin/bash and /dev/fd');
        }
        $wrap = ProcessManager::detachedArgv([]);
        // What a clean child sees anyway (scandir's own descriptors).
        $baseline = count($this->childFds($wrap));

        // PHP's own server sockets are not close-on-exec, same as php -S.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        try {
            $this->assertGreaterThan($baseline, count($this->childFds([])), 'control: a plain child inherits the open socket');
            $this->assertSame($baseline, count($this->childFds($wrap)), 'wrapped child still sees the socket');
        } finally {
            fclose($server);
        }
    }

    public function test_detached_argv_keeps_the_command_intact(): void
    {
        $argv = ProcessManager::detachedArgv(['/bin/echo', 'a b', "c'd"]);
        $this->assertSame(['/bin/echo', 'a b', "c'd"], array_slice($argv, -3));
    }
}
