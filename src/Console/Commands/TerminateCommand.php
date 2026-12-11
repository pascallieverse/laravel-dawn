<?php

namespace Dawn\Console\Commands;

use Dawn\Contracts\CommandQueue;
use Dawn\Contracts\MasterSupervisorRepository;
use Dawn\DawnServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Redis\Factory as RedisFactory;

class TerminateCommand extends Command
{
    protected $signature = 'dawn:terminate
        {--wait : Block until all Dawn supervisors have exited}
        {--timeout=60 : Seconds to wait when --wait is set}';

    protected $description = 'Terminate all Dawn processes';

    public function handle(
        CommandQueue $commands,
        MasterSupervisorRepository $masters,
        RedisFactory $redis,
    ): int {
        // Remember what we signal, so --wait waits for exactly these and not
        // for the fresh master a process manager (supervisor) starts at once.
        $targetMasters = $masters->names();
        $targetPids = iterator_to_array($this->enumerateDawnBinaryPids((int) getmypid()), false);

        $signalled = $this->signalRegisteredMasters($masters, $commands, $redis);
        $signalled += $this->signalLocalOrphans($targetPids);

        if ($signalled === 0) {
            $this->warn('No Dawn supervisors found to terminate.');
        } else {
            $this->info("Sent SIGTERM to {$signalled} Dawn process(es).");
        }

        if ($this->option('wait')) {
            $timeout = max(1, (int) $this->option('timeout'));

            if (! $this->waitForShutdown($masters, $timeout, $targetMasters, $targetPids)) {
                $this->error("Dawn supervisors did not terminate within {$timeout}s.");

                return 1;
            }

            $this->info('All Dawn supervisors have exited.');
        }

        return 0;
    }

    /**
     * Signal each master registered in Redis. Same-host masters get SIGTERM
     * by PID (bypassing the Redis command queue); cross-host masters fall
     * back to the Redis command queue.
     */
    protected function signalRegisteredMasters(
        MasterSupervisorRepository $masters,
        CommandQueue $commands,
        RedisFactory $redis,
    ): int {
        $hostname = gethostname() ?: 'unknown';
        $prefix = DawnServiceProvider::resolvePrefix();
        $connection = $redis->connection('dawn');
        $signalled = 0;

        foreach ($masters->names() as $master) {
            $localMaster = is_string($master) && str_starts_with($master, "dawn-{$hostname}-");

            if ($localMaster && $this->signalLocalMaster($connection, $prefix, $master)) {
                $signalled++;

                continue;
            }

            $commands->push($master, 'terminate', [
                'wait' => (bool) $this->option('wait'),
            ]);
        }

        return $signalled;
    }

    /**
     * Send SIGTERM to a same-host master PID looked up from Redis.
     */
    protected function signalLocalMaster($connection, string $prefix, string $master): bool
    {
        $pid = (int) $connection->get($prefix . 'master:' . $master . ':pid');

        if ($pid <= 0) {
            return false;
        }

        return $this->kill($pid);
    }

    /**
     * Fallback: scan the local host for any `dawn-linux-x64` (or equivalent)
     * processes and SIGTERM them directly. Handles the case where a master
     * is running but failed to register itself in Redis.
     *
     * Linux-only; relies on procfs. No-op on other platforms.
     */
    protected function signalLocalOrphans(?array $pids = null): int
    {
        if (! is_dir('/proc')) {
            return 0;
        }

        $signalled = 0;
        $pids ??= iterator_to_array($this->enumerateDawnBinaryPids((int) getmypid()), false);

        foreach ($pids as $pid) {
            if ($this->kill($pid)) {
                $signalled++;
            }
        }

        return $signalled;
    }

    /**
     * Poll until no masters remain registered and no local dawn binaries are
     * running, or the timeout elapses. Returns true on clean shutdown.
     */
    protected function waitForShutdown(
        MasterSupervisorRepository $masters,
        int $timeout,
        ?array $targetMasters = null,
        ?array $targetPids = null,
    ): bool {
        $deadline = microtime(true) + $timeout;
        $targetMasters ??= $masters->names();
        $targetPids ??= iterator_to_array($this->enumerateDawnBinaryPids((int) getmypid()), false);

        while (microtime(true) < $deadline) {
            $registered = array_intersect($targetMasters, $masters->names()) !== [];
            $localRunning = array_filter($targetPids, fn (int $pid) => $this->processAlive($pid)) !== [];

            if (! $registered && ! $localRunning) {
                return true;
            }

            usleep(250_000);
        }

        return false;
    }

    protected function processAlive(int $pid): bool
    {
        if (is_dir('/proc')) {
            return is_dir("/proc/{$pid}");
        }

        return function_exists('posix_kill') && @posix_kill($pid, 0);
    }

    /**
     * Only this application's Dawn: its binary lives under, or it was started
     * from, this app. Before, every `dawn-*` binary on the host was signalled,
     * so one app's terminate (or a deploy hook run as root) stopped the Dawn
     * of every other app on the server.
     */
    protected function belongsToThisApp(int $pid, string $argv0): bool
    {
        $cwd = @readlink("/proc/{$pid}/cwd") ?: '';

        foreach ($this->appRoots() as $root) {
            foreach ([$argv0, $cwd] as $path) {
                if ($path !== '' && ($path === $root || str_starts_with($path, $root . '/'))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * base_path(), its real path, and for zero-downtime layouts
     * (<site>/releases/<n>) the site root, because a Dawn started from an
     * older release runs as <site>/current/vendor/... with cwd releases/<old>.
     */
    protected function appRoots(): array
    {
        $base = rtrim(base_path(), '/');
        $roots = [$base];

        if (($real = realpath($base)) !== false) {
            $roots[] = $real;
        }

        foreach ($roots as $root) {
            $parent = dirname($root);
            if (basename($parent) === 'releases') {
                $roots[] = dirname($parent);
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * Yield PIDs of running dawn binaries on this host, excluding the given PID.
     *
     * @return \Generator<int>
     */
    protected function enumerateDawnBinaryPids(int $excludePid): \Generator
    {
        if (! is_dir('/proc')) {
            return;
        }

        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
            $pid = (int) basename(dirname($path));

            if ($pid <= 0 || $pid === $excludePid) {
                continue;
            }

            $cmdline = @file_get_contents($path);

            if ($cmdline === false || $cmdline === '') {
                continue;
            }

            // /proc/<pid>/cmdline is NUL-separated; argv[0] is the binary path.
            $argv0 = strstr($cmdline, "\0", true) ?: $cmdline;
            $basename = basename($argv0);

            // Match the distributed binaries (dawn-linux-x64, dawn-linux-arm64)
            // and the plain `dawn` name (used in dev or when renamed).
            if ((str_starts_with($basename, 'dawn-') || $basename === 'dawn')
                && $this->belongsToThisApp($pid, $argv0)) {
                yield $pid;
            }
        }
    }

    /**
     * Send SIGTERM to a PID. Returns true if the signal was accepted (or the
     * process is already gone).
     */
    protected function kill(int $pid): bool
    {
        if (! function_exists('posix_kill')) {
            return false;
        }

        // SIGTERM = 15
        return @posix_kill($pid, 15);
    }
}
