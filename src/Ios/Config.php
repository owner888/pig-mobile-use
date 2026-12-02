<?php

declare(strict_types=1);

namespace PigMobileUse\Ios;

use Closure;
use Pig\CodingAgent\Config as PigConfig;
use RuntimeException;

/** Per-device configuration stored under mobile-use/ios/devices. */
final class Config
{
    private ?array $values = null;
    private ?string $file = null;
    private ?string $selectedUdid = null;
    private string $kind = 'device';

    public function __construct(private readonly ?string $root = null)
    {
    }

    public function selectUdid(string $udid, string $kind = 'device'): void
    {
        self::validateUdid($udid);
        if (!in_array($kind, ['device', 'simulator'], true)) {
            throw new RuntimeException('Unsupported iOS target kind.');
        }
        $this->selectedUdid = $udid;
        $this->kind = $kind;
        $this->reload();
    }

    public function reload(): void
    {
        $this->values = null;
        $this->file = null;
    }

    public static function validateUdid(string $udid): void
    {
        if (!preg_match('/\A[A-Za-z0-9-]{1,128}\z/', $udid)) {
            throw new RuntimeException('Invalid iOS device identifier.');
        }
    }

    public function root(): string
    {
        return $this->root ?? PigConfig::home() . '/mobile-use/ios';
    }

    public function own(): string
    {
        $udid = $this->selectedUdid ?? (getenv('IPHONE_UDID') ?: null);
        if ($udid === null) {
            return $this->root();
        }
        self::validateUdid($udid);
        return $this->root() . '/devices/' . $udid;
    }

    public function file(): ?string
    {
        $this->values();
        return $this->file;
    }

    public function values(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }
        $wanted = $this->udid();
        if ($wanted === null) {
            return $this->values = [];
        }
        $file = $this->own() . '/config.json';
        if (!is_file($file)) {
            return $this->values = [];
        }
        $json = json_decode((string) file_get_contents($file), true);
        if (!is_array($json)) {
            throw new RuntimeException('Invalid WDA configuration: ' . $file);
        }
        if (($json['udid'] ?? null) !== $wanted) {
            throw new RuntimeException('WDA configuration does not match the selected iOS device.');
        }
        $this->file = $file;
        return $this->values = $json;
    }

    public function udid(): ?string
    {
        $value = $this->selectedUdid ?? (getenv('IPHONE_UDID') ?: null);
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function kind(): string
    {
        $kind = $this->values()['kind'] ?? $this->kind;
        if (!in_array($kind, ['device', 'simulator'], true) || ($this->selectedUdid !== null && $kind !== $this->kind)) {
            throw new RuntimeException('WDA configuration kind does not match the selected target.');
        }
        return $kind;
    }

    public function managed(): bool
    {
        return $this->file() !== null;
    }

    public function devicePort(): int
    {
        $value = $this->managed() ? ($this->values()['device_port'] ?? null) : (getenv('IPHONE_WDA_PORT') ?: ($this->values()['device_port'] ?? Wda::DEFAULT_PORT));
        if (!is_numeric($value) || (int) $value <= 0 || (int) $value > 65535) {
            throw new RuntimeException('Invalid WDA port in configuration.');
        }
        return (int) $value;
    }

    public function externalUrl(): ?string
    {
        $value = getenv('IPHONE_WDA_URL');
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function wdaUrl(): ?string
    {
        return $this->externalUrl() ?? ($this->kind() === 'simulator' ? 'http://127.0.0.1:' . $this->devicePort() : null);
    }

    /** Build arguments are also needed before the first build has been made. */
    public function buildPlan(): array
    {
        $values = $this->values();
        if ($this->file === null) {
            return [null, 'no WDA has been set up on this Mac yet'];
        }
        $udid = $this->udid();
        $team = $values['team_id'] ?? '';
        $bundle = $values['bundle_id'] ?? null;
        $source = $values['source_dir'] ?? null;
        $kind = $this->kind();
        if ($udid === null || !is_string($bundle) || $bundle === '' || !is_string($source) || ($kind === 'device' && (!is_string($team) || $team === ''))) {
            return [null, 'WDA configuration lacks a target, signing team, bundle ID or source'];
        }
        if (!is_string($values['version'] ?? null)) {
            return [null, 'WDA configuration lacks a release version'];
        }
        Setup::validateVersion($values['version']);
        Setup::validateSigning($kind, (string) $team, $bundle);
        $mjpeg = (int) ($values['mjpeg_port'] ?? 9100);
        if ($mjpeg < 1 || $mjpeg > 65535 || ($kind === 'simulator' && $mjpeg === $this->devicePort())) {
            throw new RuntimeException('Invalid WDA MJPEG port.');
        }
        $source = str_starts_with($source, '~/') ? rtrim((string) getenv('HOME'), '/') . substr($source, 1) : $source;
        $project = rtrim($source, '/') . '/WebDriverAgent.xcodeproj';
        if (!is_dir($project)) {
            return [null, 'WDA source is not present: ' . $source];
        }
        return [[
            'udid' => $udid, 'kind' => $kind, 'team_id' => $team, 'bundle_id' => $bundle,
            'port' => $this->devicePort(), 'mjpeg_port' => $mjpeg,
            'project' => $project, 'derived_data' => $this->own() . '/derived_data/' . $values['version'],
        ], null];
    }

    public function build(): array
    {
        [$plan, $why] = $this->buildPlan();
        if ($plan === null) {
            return [$plan, $why];
        }
        $marker = $this->own() . '/build.json';
        $record = is_file($marker) ? json_decode((string) file_get_contents($marker), true) : null;
        if (!is_dir($plan['derived_data']) || ($record['fingerprint'] ?? null) !== self::fingerprint($plan) || glob($plan['derived_data'] . '/Build/Products/*.xctestrun') === []) {
            return [null, 'WDA has not been built successfully; run /mobile ios build ' . $plan['udid']];
        }
        return [$plan, null];
    }

    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
    }

    public function save(array $values): void
    {
        if ($this->selectedUdid === null || ($values['udid'] ?? null) !== $this->selectedUdid || ($values['kind'] ?? null) !== $this->kind) {
            throw new RuntimeException('Select the matching device before saving WDA configuration.');
        }
        self::writeJson($this->own() . '/config.json', $values);
        $this->reload();
    }

    public static function writeJson(string $path, array $value): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }
        $tmp = tempnam($dir, '.json-');
        if ($tmp === false) {
            throw new RuntimeException('Cannot create configuration temporary file.');
        }
        try {
            if (file_put_contents($tmp, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false || !rename($tmp, $path)) {
                throw new RuntimeException('Cannot save ' . $path);
            }
        } finally {
            if (is_file($tmp)) { unlink($tmp); }
        }
    }

    public function exclusive(Closure $operation): mixed
    {
        return self::withLock($this->own() . '/operation.lock', $operation);
    }

    public static function withLock(string $file, Closure $operation): mixed
    {
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0o700, true) && !is_dir(dirname($file))) {
            throw new RuntimeException('Cannot create state directory.');
        }
        $lock = fopen($file, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open operation lock.');
        }
        $acquired = false;
        try {
            if (!($acquired = flock($lock, LOCK_EX | LOCK_NB))) {
                throw new RuntimeException('Another WDA management operation is running.');
            }
            return $operation();
        } finally {
            // A detached xcodebuild can inherit the file descriptor. Explicit unlock releases
            // the operation lock even while that running child still holds the open file.
            if ($acquired) { flock($lock, LOCK_UN); }
            fclose($lock);
        }
    }
}
