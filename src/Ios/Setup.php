<?php

declare(strict_types=1);

namespace PigMobileUse\Ios;

use Pig\Tui\Process;
use RuntimeException;

/** User-initiated installation/build flow. Ordinary ready never downloads or changes signing. */
final class Setup
{
    public const string DEFAULT_VERSION = 'v16.15.3';
    public const string WDA_REPOSITORY = 'https://github.com/appium/WebDriverAgent.git';

    public function __construct(private readonly Config $config)
    {
    }

    public static function validateVersion(string $version): void
    {
        if (!preg_match('/\Av\d+\.\d+\.\d+\z/', $version)) {
            throw new RuntimeException('Specify a released WDA tag such as ' . self::DEFAULT_VERSION . '.');
        }
    }

    public static function validateSigning(string $kind, string $team, string $bundle): void
    {
        if ($kind === 'device' && !preg_match('/\A[A-Z0-9]{10}\z/', $team)) {
            throw new RuntimeException('A real iPhone needs your Apple Development Team ID (10 characters).');
        }
        if (!preg_match('/\A[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+\z/', $bundle)) {
            throw new RuntimeException('Specify a valid, unique WDA bundle identifier.');
        }
    }

    public static function environment(): array
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return ['macos' => false, 'xcode_available' => false];
        }
        [$exit, $xcode, $error] = Process::run(['xcodebuild', '-version'], timeout: 10.0);
        [$sdkExit, $sdks] = Process::run(['xcodebuild', '-showsdks'], timeout: 10.0);
        [$identityExit, $identities] = Process::run(['security', 'find-identity', '-v', '-p', 'codesigning'], timeout: 10.0);
        return [
            'macos' => true, 'xcode_available' => $exit === 0, 'xcode' => $exit === 0 ? trim($xcode) : null,
            'xcode_error' => $exit === 0 ? null : trim($error), 'sdks' => $sdkExit === 0 ? trim($sdks) : null,
            'signing_identities' => $identityExit === 0 ? trim($identities) : null,
            'usbmuxd_available' => Usbmux::available(),
        ];
    }

    public function configure(string $version, string $team, string $bundle): void
    {
        $this->requireMac();
        self::validateVersion($version);
        self::validateSigning($this->config->kind(), $team, $bundle);
        $this->config->exclusive(function () use ($version, $team, $bundle): void {
            if (is_file($this->config->own() . '/config.json')) {
                throw new RuntimeException('This device is already configured. Use build/start or update instead.');
            }
            $source = $this->source($version);
            Config::withLock($this->config->root() . '/configuration.lock', function () use ($version, $team, $bundle, $source): void {
                $sim = $this->config->kind() === 'simulator';
                $ports = $sim ? $this->allocatePorts() : [8100, 9100];
                $this->config->save([
                    'udid' => $this->config->udid(), 'kind' => $this->config->kind(), 'version' => $version,
                    'team_id' => $sim ? '' : $team, 'bundle_id' => $bundle, 'source_dir' => $source,
                    'device_port' => $ports[0], 'mjpeg_port' => $ports[1],
                ]);
            });
        });
    }

    public function update(string $version): void
    {
        $this->requireMac();
        self::validateVersion($version);
        $this->config->exclusive(function () use ($version): void {
            $this->config->reload();
            if (!$this->config->managed()) {
                throw new RuntimeException('This target is not independently configured; run setup first.');
            }
            $this->requireStopped();
            $source = $this->source($version);
            $values = $this->config->values();
            $values['version'] = $version;
            $values['source_dir'] = $source;
            $this->config->save($values);
        });
        $this->build();
    }

    public function build(): void
    {
        $this->requireMac();
        $this->config->exclusive(function (): void {
            $this->config->reload();
            $this->requireStopped();
            [$plan, $why] = $this->config->buildPlan();
            if ($plan === null || !$this->config->managed()) {
                throw new RuntimeException('Run /mobile ios setup first: ' . ($why ?? 'device is not configured'));
            }
            $marker = $this->config->own() . '/build.json';
            if (is_file($marker)) { unlink($marker); }
            $command = ['env', ...Runner::environment($plan), ...Runner::command($plan, true)];
            // Explicit user command, bounded build time. Keep the full diagnostics in local state.
            [$exit, $stdout, $stderr] = Process::run($command, timeout: 900.0, maxBuffer: 32 * 1024 * 1024);
            $log = $this->config->own() . '/build.log';
            file_put_contents($log, $stdout . "\n" . $stderr);
            if ($exit !== 0 || glob($plan['derived_data'] . '/Build/Products/*.xctestrun') === []) {
                throw new RuntimeException('WDA build failed or produced no xctestrun. See ' . $log . "\n" . mb_substr($stderr, -2000));
            }
            Config::writeJson($marker, ['fingerprint' => Config::fingerprint($plan), 'built_at' => gmdate(DATE_ATOM)]);
        });
    }

    public function status(bool $probe = true): array
    {
        [$build, $why] = $this->config->build();
        $runner = new Runner($this->config);
        $pid = $runner->running();
        $status = null;
        if ($probe && ($this->config->kind() !== 'simulator' || $pid !== null)) {
            $status = (new Wda($this->config))->status();
        }
        return [
            'udid' => $this->config->udid(), 'kind' => $this->config->kind(), 'configured' => $this->config->file() !== null,
            'managed' => $this->config->managed(), 'version' => $this->config->values()['version'] ?? null,
            'build_available' => $build !== null, 'build_error' => $why, 'runner_pid' => $pid,
            'wda_status' => $status, 'log' => $runner->log(),
        ];
    }

    private function requireMac(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin' || $this->config->externalUrl() !== null) {
            throw new RuntimeException('Independent setup requires macOS/Xcode and a local device. Unset IPHONE_WDA_URL for setup.');
        }
        [$exit, , $error] = Process::run(['xcodebuild', '-version'], timeout: 10.0);
        if ($exit !== 0) {
            throw new RuntimeException('Xcode is unavailable. Open Xcode and complete its setup first. ' . trim($error));
        }
    }

    private function requireStopped(): void
    {
        if ((new Runner($this->config))->running() !== null) {
            throw new RuntimeException('Stop the current WDA with /mobile ios stop before building or updating.');
        }
    }

    private function source(string $version): string
    {
        $dir = $this->config->root() . '/sources';
        return Config::withLock($dir . '/download.lock', static function () use ($dir, $version): string {
            $target = $dir . '/' . $version;
            if (is_dir($target . '/WebDriverAgent.xcodeproj')) {
                return $target;
            }
            if (file_exists($target)) {
                throw new RuntimeException('Incomplete WDA source directory: ' . $target);
            }
            $temporary = $dir . '/download-' . bin2hex(random_bytes(6));
            [$exit, $out, $err] = Process::run(['git', 'clone', '--depth', '1', '--single-branch', '--branch', $version, '--', self::WDA_REPOSITORY, $temporary], timeout: 180.0);
            if ($exit !== 0 || !is_dir($temporary . '/WebDriverAgent.xcodeproj')) {
                throw new RuntimeException('Could not fetch official WDA ' . $version . ': ' . trim($err) . '. Partial source: ' . $temporary);
            }
            if (!rename($temporary, $target)) {
                throw new RuntimeException('Could not save downloaded WDA source.');
            }
            return $target;
        });
    }

    private function allocatePorts(): array
    {
        $reserved = [];
        foreach (glob($this->config->root() . '/devices/*/config.json') ?: [] as $file) {
            $values = json_decode((string) file_get_contents($file), true);
            if (($values['kind'] ?? null) === 'simulator') {
                $reserved[] = (int) ($values['device_port'] ?? 0);
                $reserved[] = (int) ($values['mjpeg_port'] ?? 0);
            }
        }
        $sockets = [];
        $ports = [];
        try {
            for ($attempt = 0; $attempt < 30 && count($ports) < 2; $attempt++) {
                $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
                if ($socket === false) { throw new RuntimeException('Cannot allocate local simulator port.'); }
                $sockets[] = $socket;
                $addr = stream_socket_get_name($socket, false);
                $port = (int) substr((string) $addr, strrpos((string) $addr, ':') + 1);
                if ($port > 0 && !in_array($port, $reserved, true)) { $ports[] = $port; }
            }
            if (count($ports) !== 2) { throw new RuntimeException('Cannot reserve two distinct simulator ports.'); }
            return $ports;
        } finally {
            foreach ($sockets as $socket) { fclose($socket); }
        }
    }
}
