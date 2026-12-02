<?php

declare(strict_types=1);

namespace PigMobileUse\Ios;

use Pig\Tui\Process;
use RuntimeException;

/** Owns only the xcodebuild process that this device's configuration started. */
final class Runner
{
    public function __construct(private readonly Config $config)
    {
    }

    public function log(): string
    {
        return $this->config->own() . '/wda.log';
    }

    private function pidFile(): string
    {
        return $this->config->own() . '/wda-process.json';
    }

    public function running(): ?int
    {
        if (!is_file($this->pidFile())) {
            return null;
        }
        $record = json_decode((string) file_get_contents($this->pidFile()), true);
        $pid = $record['pid'] ?? null;
        if (!is_int($pid) || $pid <= 1 || ($record['udid'] ?? null) !== $this->config->udid()) {
            return null;
        }
        $identity = self::identity($pid);
        if ($identity === null || $identity['started'] !== ($record['started'] ?? null)
            || !str_contains($identity['command'], 'xcodebuild') || !str_contains($identity['command'], 'test-without-building')
            || !is_string($record['derived_data'] ?? null) || !str_contains($identity['command'], $record['derived_data'])) {
            return null;
        }
        return $pid;
    }

    public static function command(array $build, bool $compile = false): array
    {
        $simulator = ($build['kind'] ?? 'device') === 'simulator';
        $command = [
            'xcodebuild', '-project', $build['project'], '-scheme', 'WebDriverAgentRunner',
            '-configuration', 'Debug', '-destination', ($simulator ? 'platform=iOS Simulator,' : '') . 'id=' . $build['udid'],
            '-derivedDataPath', $build['derived_data'], '-parallel-testing-enabled', 'NO',
        ];
        if ($simulator) {
            $command[] = 'CODE_SIGNING_ALLOWED=NO';
            $command[] = 'CODE_SIGNING_REQUIRED=NO';
            $command[] = 'USE_IP=127.0.0.1';
        } else {
            $command = [...$command, '-allowProvisioningUpdates', 'DEVELOPMENT_TEAM=' . $build['team_id'], 'CODE_SIGN_STYLE=Automatic', 'CODE_SIGN_IDENTITY=Apple Development'];
        }
        $command[] = 'PRODUCT_BUNDLE_IDENTIFIER=' . $build['bundle_id'];
        $command[] = 'USE_PORT=' . $build['port'];
        $command[] = 'MJPEG_SERVER_PORT=' . ($build['mjpeg_port'] ?? 9100);
        $command[] = $compile ? 'build-for-testing' : 'test-without-building';
        return $command;
    }

    /** The scheme's build settings plus explicit XCTest runner environment. */
    public static function environment(array $build): array
    {
        $port = (string) $build['port'];
        $mjpeg = (string) ($build['mjpeg_port'] ?? 9100);
        $env = ['USE_PORT=' . $port, 'TEST_RUNNER_USE_PORT=' . $port, 'MJPEG_SERVER_PORT=' . $mjpeg, 'TEST_RUNNER_MJPEG_SERVER_PORT=' . $mjpeg];
        if (($build['kind'] ?? 'device') === 'simulator') {
            $env[] = 'USE_IP=127.0.0.1';
            $env[] = 'TEST_RUNNER_USE_IP=127.0.0.1';
        }
        return $env;
    }

    public function start(): int
    {
        if (PHP_OS_FAMILY !== 'Darwin' || $this->config->externalUrl() !== null) {
            throw new RuntimeException('Starting a managed WDA requires local macOS/Xcode, not an external WDA URL.');
        }
        return $this->config->exclusive(function (): int {
            $this->config->reload();
            $running = $this->running();
            if ($running !== null) { return $running; }
            [$build, $why] = $this->config->build();
            if ($build === null) {
                throw new RuntimeException('Cannot start WDA: ' . $why . '. Run /mobile ios setup or build first.');
            }
            if ($build['kind'] === 'simulator') {
                foreach ([$build['port'], $build['mjpeg_port']] as $port) {
                    if (!self::portAvailable($port)) {
                        throw new RuntimeException('Simulator WDA port ' . $port . ' is already in use; refusing to attach to an unrelated server.');
                    }
                }
            }
            $argv = ['nohup', 'env', ...self::environment($build), ...self::command($build)];
            $line = implode(' ', array_map('escapeshellarg', $argv));
            $pid = (int) trim((string) shell_exec($line . ' > ' . escapeshellarg($this->log()) . ' 2>&1 < /dev/null & echo $!'));
            $identity = null;
            for ($attempt = 0; $pid > 1 && $attempt < 10; $attempt++) {
                $identity = self::identity($pid);
                if ($identity !== null && str_contains($identity['command'], 'xcodebuild') && str_contains($identity['command'], $build['derived_data'])) { break; }
                usleep(50_000);
                $identity = null;
            }
            if ($identity === null) {
                throw new RuntimeException('Could not start xcodebuild. See ' . $this->log());
            }
            Config::writeJson($this->pidFile(), ['pid' => $pid, 'udid' => $build['udid'], 'started' => $identity['started'], 'derived_data' => $build['derived_data']]);
            return $pid;
        });
    }

    public function stop(): bool
    {
        return $this->config->exclusive(function (): bool {
            $pid = $this->running();
            if ($pid === null) { return false; }
            [$exit] = Process::run(['kill', '-TERM', (string) $pid], timeout: 3.0);
            if ($exit !== 0) { throw new RuntimeException('Could not stop the owned WDA process.'); }
            for ($i = 0; $i < 30 && $this->running() !== null; $i++) { usleep(100_000); }
            if ($this->running() !== null) {
                throw new RuntimeException('WDA is still stopping. Inspect status before starting again.');
            }
            // XCTest's runner app can finish shutting down after xcodebuild exits on both
            // real devices and simulators. Wait for its listeners before allowing restart.
            $deadline = microtime(true) + 10.0;
            while ($this->portsBusy()) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('The owned xcodebuild exited, but WDA ports are still closing. Inspect status before restarting.');
                }
                usleep(200_000);
            }
            @unlink($this->pidFile());
            return true;
        });
    }

    public function failure(): ?string
    {
        $log = $this->tail($this->log());
        $lines = array_values(array_filter(explode("\n", $log), static fn (string $line): bool => preg_match('/error|failed|unable|not been|untrusted|locked|developer mode/i', $line) === 1));
        return $lines === [] ? null : implode("\n", array_slice($lines, -5));
    }

    public function tail(string $file): string
    {
        if (!is_file($file)) { return ''; }
        [$exit, $out] = Process::run(['tail', '-n', '80', $file], timeout: 3.0, maxBuffer: 128 * 1024);
        return $exit === 0 ? $out : '';
    }

    private function portsBusy(): bool
    {
        $ports = [$this->config->devicePort(), (int) ($this->config->values()['mjpeg_port'] ?? 9100)];
        if ($this->config->kind() === 'simulator') {
            return array_filter($ports, static fn (int $port): bool => !self::portAvailable($port)) !== [];
        }
        try {
            $device = (new Wda($this->config))->device();
        } catch (RuntimeException) {
            return false; // Disconnected selected device: no local service to wait for.
        }
        foreach ($ports as $port) {
            try {
                $stream = Usbmux::connect($device['device_id'], $port, 0.7);
                fclose($stream);
                return true;
            } catch (RuntimeException) {
                // No listener at this selected phone's port.
            }
        }
        return false;
    }

    private static function portAvailable(int $port): bool
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
        if ($probe === false) { return false; }
        fclose($probe);
        return true;
    }

    private static function identity(int $pid): ?array
    {
        [$exit, $start] = Process::run(['ps', '-p', (string) $pid, '-o', 'lstart='], timeout: 2.0);
        if ($exit !== 0 || trim($start) === '') { return null; }
        [$exit, $command] = Process::run(['ps', '-ww', '-p', (string) $pid, '-o', 'command='], timeout: 2.0);
        return $exit === 0 && trim($command) !== '' ? ['started' => trim($start), 'command' => trim($command)] : null;
    }
}
