<?php

declare(strict_types=1);

namespace PigMobileUse;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Ai\Usage;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ToolDefinition;
use PigMobileUse\Android\AdbClient;
use PigMobileUse\Ios\Phone;
use RuntimeException;

/** One public tool set, backed by the existing platform implementations. */
final class Extension
{
    /** @var array<string, ToolDefinition> */
    private array $drivers = [];
    private ?array $selected = null;
    private ?string $lastGuideKey = null;
    /** Latest observed coordinate space, separately for each selected screen. */
    private array $observedSpaces = [];
    private bool $busy = false;

    private readonly AdbClient $adb;
    private readonly Android\Helper $androidHelper;
    private readonly Phone $iphone;
    private readonly DeviceManager $devices;

    private function __construct()
    {
        $this->adb = new AdbClient();
        $this->androidHelper = new Android\Helper($this->adb);
        $this->iphone = new Phone();
        $this->devices = new DeviceManager($this->adb);
    }

    public static function register(ExtensionApi $pig): void
    {
        $self = new self();
        $collect = static function (ToolDefinition $tool) use ($self, $pig): void {
            $self->drivers[$tool->name] = $tool;
            // Platform-specific tools are available on explicit opt-in.
            $pig->registerTool(new ToolDefinition(
                name: $tool->name, label: $tool->label, description: $tool->description,
                parameters: $tool->parameters, execute: $tool->execute,
                promptGuidelines: $tool->promptGuidelines, defaultActive: false,
            ));
        };
        Android\Extension::register($pig, $collect, $self->adb, $self->androidHelper);
        Ios\Extension::register($pig, $collect, $self->iphone);
        $self->registerMobileTools($pig);
        $pig->registerCommand('mobile', static function (string $args, $ctx) use ($self): void {
            try {
                if (preg_match('/^ios(?:\s+(.*))?$/s', trim($args), $match)) {
                    $command = $match[1] ?? '';
                    $result = $self->exclusive(function () use ($self, $command): AgentToolResult {
                        [$operation] = Ios\SetupCommand::parse($command);
                        if (in_array($operation, ['setup', 'build', 'update', 'start', 'stop', 'restart'], true) && ($self->selected['platform'] ?? null) === 'ios') {
                            $self->selected = null;
                        }
                        return self::result((new Ios\SetupCommand($self->devices))->execute($command));
                    });
                    $ctx->ui->notify(self::json(self::facts($result)));
                    return;
                }
                if (in_array(trim($args), ['background', 'background off'], true)) {
                    $off = trim($args) === 'background off';
                    $result = $self->exclusive(function () use ($self, $off): AgentToolResult {
                        $device = $self->requireSelected();
                        if ($device['platform'] !== 'android') {
                            throw new RuntimeException('Background screen is Android only.');
                        }
                        $serial = $device['device'];
                        $id = $self->androidHelper->existingScreen($serial);
                        return self::result($off
                            ? ['device' => $serial, 'released' => $self->androidHelper->releaseBackground($serial)]
                            : ['device' => $serial, 'display' => $id]);
                    });
                    $ctx->ui->notify(self::json(self::facts($result)));
                    return;
                }
                if (trim($args) === 'screenshot') {
                    $result = $self->exclusive(fn () => $self->observe('slash', ['mode' => 'screenshot']));
                    $ctx->ui->notify(self::json(self::facts($result)));
                    return;
                }
                if (!in_array(trim($args), ['', 'status', 'devices'], true)) {
                    $ctx->ui->notify('Usage: /mobile status | devices | screenshot | background [off] | ios help. Platform-specific commands: /android, /iphone.', 'warning');
                    return;
                }
                $ctx->ui->notify(self::json($self->devices->discover() + ['selected' => $self->selected]));
            } catch (RuntimeException | \JsonException $error) {
                $ctx->ui->notify($error->getMessage(), 'error');
            }
        }, 'Mobile devices, screenshot, background screen and iOS setup (ios help)');
    }

    private function registerMobileTools(ExtensionApi $pig): void
    {
        $tool = function (string $name, string $description, array $properties, array $required, Closure $execute) use ($pig): void {
            $pig->registerTool(new ToolDefinition(
                name: 'mobile_' . $name,
                label: 'Mobile ' . ucwords(str_replace('_', ' ', $name)),
                description: $description,
                parameters: ['type' => 'object', 'properties' => $properties, 'required' => $required],
                execute: fn (string $id, array $params) => $this->exclusive(fn () => $execute($id, $params)),
            ));
        };
        $screen = ['type' => 'string', 'enum' => ['main', 'background'], 'description' => 'Default main. Background is Android only; open an app there first and keep specifying background.'];
        $observe = ['type' => 'string', 'enum' => ['none', 'tree', 'ocr', 'screenshot', 'both'], 'description' => 'Observation after action, default none. Prefer tree for native UI and ocr for text on a custom-drawn game.'];
        $image = ['type' => 'string', 'enum' => ['auto', 'never', 'always'], 'description' => 'For tree/ocr: auto (default) sends an image only when text evidence is insufficient; never suppresses image data; always includes it. Screenshot/both always return images.'];
        $platform = ['type' => 'string', 'enum' => ['android', 'ios']];
        $maxNodes = ['type' => 'integer', 'minimum' => 1, 'maximum' => 200];
        $resolution = Screen\Resolution::parameter();
        $action = ['screen' => $screen, 'observe' => $observe, 'image' => $image, 'resolution' => $resolution];
        $tool('devices', 'List available Android and iOS devices without changing the screen.', [], [], fn () => self::result($this->devices->discover() + ['selected' => $this->selected]));
        $tool('ready', 'Select a device and check readiness before a task. Specify platform/device if ambiguous. iOS starts its configured WDA build if needed. If locked, ask the person to unlock; do not act until ready=true.', [
            'platform' => $platform, 'device' => ['type' => 'string'], 'screenshot' => ['type' => 'boolean', 'description' => 'Include a screenshot, default false.'], 'resolution' => $resolution,
        ], [], fn ($id, $p) => $this->ready($id, $p));
        $tool('doctor', 'Read local ADB/usbmuxd and WDA configuration/service status; does not start WDA or change the screen.', [], [], fn () => $this->doctor());
        $tool('connect', 'Connect an Android device with wireless debugging already enabled. For iOS configure IPHONE_WDA_URL instead.', ['address' => ['type' => 'string']], ['address'], fn ($id, $p) => $this->driver('android_connect', $id, $p));
        $tool('apps', 'List apps on the selected device. Android lists installed package IDs; iOS lists names and bundle IDs through devicectl or simctl.', [], [], fn () => $this->apps());
        $tool('observe', 'Observe the selected screen. Default tree (text first); ocr reads screen text without dumping the native tree, especially useful in games. Use screenshot or both only when a visual target is needed. Coordinates are screenshot pixels.', [
            'screen' => $screen, 'mode' => ['type' => 'string', 'enum' => ['tree', 'ocr', 'screenshot', 'both']], 'max_nodes' => $maxNodes, 'image' => $image, 'resolution' => $resolution,
        ], [], fn ($id, $p) => $this->observe($id, $p));
        $tool('tree', 'Preferred observation for native UI. Compact nodes with tap coordinates and OCR lines if needed. An unusable native tree retains its image for visual targets unless image=never; use ocr mode for text-only game menus.', ['screen' => $screen, 'max_nodes' => $maxNodes, 'image' => $image, 'resolution' => $resolution], [], fn ($id, $p) => $this->observe($id, ['mode' => 'tree'] + $p));
        foreach ([
            'tap' => ['Tap a node tap coordinate or a point observed in the latest screenshot; never guess.', ['x' => ['type' => 'number'], 'y' => ['type' => 'number']], ['x', 'y']],
            'swipe' => ['Swipe by direction or four explicit screenshot coordinates.', ['direction' => ['type' => 'string', 'enum' => ['up', 'down', 'left', 'right']], 'from_x' => ['type' => 'number'], 'from_y' => ['type' => 'number'], 'to_x' => ['type' => 'number'], 'to_y' => ['type' => 'number'], 'duration_ms' => ['type' => 'integer']], []],
            'type_text' => ['Type into a focused field. Check verified before continuing. Never type passwords or authentication codes for the person.', ['text' => ['type' => 'string']], ['text']],
            'press_button' => ['Press home, volumeup or volumedown; Android also supports back, power, menu, enter and app_switch. No iOS back button.', ['name' => ['type' => 'string', 'enum' => ['home', 'volumeup', 'volumedown', 'back', 'power', 'menu', 'enter', 'app_switch', 'recent']]], ['name']],
            'launch_app' => ['Open an app by name or known package/bundle ID. Android name lookup uses the bundled catalog; iOS also uses installed apps.', ['app' => ['type' => 'string']], ['app']],
        ] as $name => [$description, $properties, $required]) {
            $tool($name, $description, $properties + $action, $required, fn ($id, $p) => $this->action($name, $id, $p));
        }
        $tool('batch', 'Execute up to 15 known steps on the selected screen, stopping at a failure or unverified input. Inspect the result before retrying; do not replay uncertain actions.', [
            'steps' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 15, 'items' => ['type' => 'object', 'properties' => [
                'op' => ['type' => 'string', 'enum' => ['tap', 'swipe', 'type_text', 'press_button', 'launch_app', 'wait']], 'args' => ['type' => 'object'],
            ], 'required' => ['op']]],
        ] + $action, ['steps'], fn ($id, $p) => $this->batch($id, $p));

        // Classic is an explicit comparison profile; the normal game path uses verified decisions.
        if (GameDecision::profile() !== 'enhanced') { return; }
        $pig->registerTool(new ToolDefinition(
            name: 'mobile_game',
            label: 'Pokémon Fast Decision',
            description: 'For Pokémon TCG Pocket battles use this fast vision decision tool instead of screenshot/OCR polling loops. phase identifies the current game phase; wait handles matchmaking/intro and returns as soon as opening setup, own turn, target selection or result is visible (bounded timeout); choose selects among fresh observed legal candidates, optionally executes their known steps, and verifies the visible game outcome. Uses a configured vision classifier directly, without sending intermediate images to the main model.',
            parameters: ['type' => 'object', 'properties' => [
                'mode' => ['type' => 'string', 'enum' => ['phase', 'wait', 'choose'], 'description' => 'Default phase.'],
                'screen' => $screen,
                'wait_for' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['matchmaking', 'intro', 'animation', 'setup', 'own_turn', 'choose_target', 'result', 'menu', 'opponent_turn']], 'description' => 'For wait; default setup, own_turn, choose_target, result.'],
                'timeout_seconds' => ['type' => 'number', 'minimum' => 1, 'maximum' => 25, 'description' => 'Bounded wait time, default 15 seconds.'],
                'state' => ['type' => 'object', 'description' => 'Known current board facts for choose. Unknown facts remain unknown.'],
                'candidates' => ['type' => 'array', 'maxItems' => 12, 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'meaning' => ['type' => 'string'], 'expected' => ['type' => 'string', 'description' => 'Expected visible game-state change; required for execute=true.'], 'steps' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['id', 'meaning', 'steps']], 'description' => 'Observed legal actions; coordinates must come from the current view.'],
                'execute' => ['type' => 'boolean', 'description' => 'For choose only: run the selected observed gameplay steps. Default false.'],
                'text' => ['type' => 'boolean', 'description' => 'Read OCR on the final phase frame, default true. During waits OCR is used only when vision cannot determine the phase.'],
                'image' => $image,
                'resolution' => $resolution,
            ], 'required' => []],
            execute: function (string $id, array $params, ?Closure $onUpdate = null, ?ExtensionContext $ctx = null): AgentToolResult {
                if ($ctx === null) { throw new RuntimeException('Game decisions require a Pig session with configured classifiers.'); }
                return $this->exclusive(fn () => $this->game($id, $params, $ctx));
            },
        ));
    }

    private function exclusive(Closure $run): AgentToolResult
    {
        if ($this->busy) {
            throw new RuntimeException('A mobile operation is still running. Wait for it before the next call.');
        }
        $this->busy = true;
        try {
            return $run();
        } finally {
            $this->busy = false;
        }
    }

    private function ready(string $id, array $params): AgentToolResult
    {
        $requested = $params['resolution'] ?? Screen\Resolution::AUTO;
        Screen\Resolution::validate($requested);
        $this->selected = null;
        $this->lastGuideKey = null;
        $this->observedSpaces = [];
        $device = $this->devices->choose($params['platform'] ?? null, $params['device'] ?? null);
        $args = ['screenshot' => $params['screenshot'] ?? false, 'resolution' => $requested];
        if ($device['platform'] === 'ios') {
            if (($device['kind'] ?? 'device') !== 'external') {
                $this->iphone->config->selectUdid($device['device'], $device['kind'] ?? 'device');
            }
            $this->iphone->wda->reset();
            $this->iphone->forget();
        } else {
            $args['serial'] = $device['device'];
        }
        $result = $this->driver($device['platform'] === 'ios' ? 'iphone_ready' : 'android_ready', $id, $args);
        $facts = self::facts($result);
        if (($facts['ready'] ?? false) === true) {
            if (($facts['device'] ?? null) !== $device['device']) {
                throw new RuntimeException('Unexpected device in ready response; no device selected.');
            }
            $android = $device['platform'] === 'android';
            $sdk = null;
            if ($android) {
                $version = $this->adb->executeShell('getprop ro.build.version.sdk', $device['device']);
                $sdk = $version['exit'] === 0 && ctype_digit(trim($version['stdout'])) ? (int) trim($version['stdout']) : null;
            }
            $helper = $sdk === null ? null : $sdk >= Android\Helper::MIN_SDK;
            $facts['capabilities'] = [
                'background_screen' => $android ? $helper : false,
                'back_button' => $android,
                'native_tree' => $android ? $helper : true,
                'ocr' => Screen\VisionOcr::available(),
                'android_wireless_connect' => $android,
            ];
            $this->selected = $device;
            if ($args['screenshot']) {
                $facts = ($facts['observation'] ?? []) + $facts;
                $this->rememberSpace('main', $facts);
            }
            $facts = $this->attachGuide($facts, $device);
        }
        return self::result(['platform' => $device['platform'], 'device' => $device['device']] + $facts, self::images($result));
    }

    private function doctor(): AgentToolResult
    {
        $config = $this->iphone->config;
        [$build, $why] = $config->build();
        // Do not create a WDA session or choose an ambiguous iPhone just to diagnose it.
        $status = null;
        if (($config->externalUrl() !== null || $config->udid() !== null) && ($config->kind() !== 'simulator' || $config->externalUrl() !== null || $this->iphone->runner->running() !== null)) {
            $status = $this->iphone->wda->status();
        }
        return self::result($this->devices->discover() + [
            'selected' => $this->selected, 'adb_available' => $this->adb->isAvailable(),
            'usbmuxd_available' => Ios\Usbmux::available(), 'wda_configured' => $config->file() !== null,
            'wda_build_available' => $build !== null, 'wda_build_error' => $why,
            'wda_status' => $status, 'wda_runner_pid' => $this->iphone->runner->running(),
            'ios_environment' => PHP_OS_FAMILY === 'Darwin' ? Ios\Setup::environment() : null,
        ]);
    }

    private function apps(): AgentToolResult
    {
        $device = $this->requireSelected();
        if ($device['platform'] === 'ios') {
            $udid = $this->iphone->config->udid();
            if ($udid === null) {
                throw new RuntimeException('Installed app listing requires the iPhone UDID and devicectl.');
            }
            $apps = $this->iphone->apps->installed($udid, $this->iphone->config->externalUrl() === null ? $this->iphone->config->kind() : 'device');
            if ($apps === []) {
                throw new RuntimeException('Could not read installed apps through devicectl.');
            }
        } else {
            $reply = $this->adb->executeAdb(['shell', 'pm', 'list', 'packages'], $device['device']);
            if ($reply['exit'] !== 0) {
                throw new RuntimeException('Could not list packages: ' . $reply['stderr']);
            }
            preg_match_all('/^package:(\S+)\s*$/m', $reply['stdout'], $matches);
            $apps = array_map(static fn ($p) => ['package' => $p], $matches[1]);
        }
        return self::result(['platform' => $device['platform'], 'device' => $device['device'], 'apps' => $apps]);
    }

    private function requireSelected(): array
    {
        return $this->selected ?? throw new RuntimeException('Call mobile_ready and obtain ready=true before operating a device.');
    }

    private function driver(string $name, string $id, array $args): AgentToolResult
    {
        return ($this->drivers[$name]->execute)($id, $args);
    }

    private function call(string $op, string $id, array $args): AgentToolResult
    {
        $device = $this->requireSelected();
        $screen = $args['screen'] ?? 'main';
        if (!in_array($screen, ['main', 'background'], true) || ($device['platform'] === 'ios' && $screen !== 'main')) {
            throw new RuntimeException('This screen is not supported on the selected platform.');
        }
        if ($device['platform'] === 'android') {
            $args['serial'] = $device['device'];
            return $this->driver('android_' . $op, $id, $args);
        }
        if (($device['kind'] ?? 'device') !== 'external' && $this->iphone->config->managed() && $this->iphone->runner->running() === null) {
            $this->selected = null;
            throw new RuntimeException('The selected managed WDA process is no longer running. Call mobile_ready again.');
        }
        if ($this->iphone->wda->locked()) {
            $this->selected = null;
            throw new RuntimeException('The iPhone is locked. Ask the person to unlock it, then call mobile_ready.');
        }
        return $this->driver('iphone_' . $op, $id, $args);
    }

    private function observe(string $id, array $params): AgentToolResult
    {
        $device = $this->requireSelected();
        $mode = $params['mode'] ?? 'tree';
        Screen\Resolution::validate($params['resolution'] ?? Screen\Resolution::AUTO);
        $screen = $params['screen'] ?? 'main';
        $policy = self::imagePolicy($params);
        if (!in_array($mode, ['screenshot', 'tree', 'ocr', 'both'], true)) {
            throw new RuntimeException('Invalid observation mode.');
        }
        if ($mode === 'screenshot' || $mode === 'ocr') {
            $shot = $this->call('observe', $id, ['mode' => 'screenshot'] + $params);
            $facts = self::facts($shot);
            $facts = $facts['observation'] ?? $facts;
            $images = self::images($shot);
            if ($mode === 'ocr') {
                if (!Screen\VisionOcr::available()) {
                    $facts['ocr'] = 'Vision OCR is unavailable on this host.';
                } else {
                    try {
                        $lines = Screen\VisionOcr::recognize($facts['image_path'], $facts['viewport']['width'], $facts['viewport']['height']);
                        $facts['ocr_lines'] = Screen\TreeText::missingLines($lines, []);
                    } catch (RuntimeException $error) {
                        $facts['ocr'] = 'OCR failed: ' . $error->getMessage();
                    }
                }
            }
            $this->rememberSpace($screen, $facts);
            return $this->observationResult($device, $facts, $images, $mode, $policy);
        }
        $tree = $this->call('tree', $id, $params);
        $facts = self::facts($tree);
        $facts = $facts['observation'] ?? $facts;
        $images = self::images($tree);
        if (($mode === 'both' || $policy === 'always') && $images === []) {
            $shot = $this->call('observe', $id, ['mode' => 'screenshot'] + $params);
            $shotFacts = self::facts($shot);
            $shotFacts = $shotFacts['observation'] ?? $shotFacts;
            $facts = self::alignTreeToScreenshot($facts, $shotFacts);
            $facts['screenshot'] = $shotFacts;
            $images = self::images($shot);
        }
        $this->rememberSpace($screen, $facts);
        return $this->observationResult($device, $facts, $images, $mode, $policy);
    }

    private function rememberSpace(string $screen, array $facts): void
    {
        if (isset($facts['viewport'], $facts['pixel_to_point'], $facts['resolution'])) {
            $this->observedSpaces[$screen] = array_intersect_key($facts, array_flip(['app', 'viewport', 'pixel_to_point', 'resolution']));
        }
    }

    /** Re-align coordinates only when the underlying display and foreground app are still the same. */
    public static function alignTreeToScreenshot(array $tree, array $shot): array
    {
        $oldApp = $tree['app'] ?? null;
        $newApp = $shot['app'] ?? null;
        if (is_string($oldApp) && $oldApp !== 'unknown' && is_string($newApp) && $newApp !== 'unknown' && $oldApp !== $newApp) {
            throw new RuntimeException('Foreground app changed during observation. Observe again before tapping.');
        }
        $from = $tree['viewport'] ?? null;
        $to = $shot['viewport'] ?? null;
        $raw = $tree['screen_size'] ?? $tree['screen_points'] ?? null;
        $shotRaw = $shot['screen_size'] ?? $shot['screen_points'] ?? null;
        if ($raw !== null && $shotRaw !== null && $raw !== $shotRaw) {
            throw new RuntimeException('Screen geometry changed during observation. Observe again before tapping.');
        }
        if ($from === $to) {
            if (isset($shot['resolution'])) { $tree['resolution'] = $shot['resolution']; }
            return $tree;
        }
        if ($raw === null || $raw !== $shotRaw || min($from['width'] ?? 0, $from['height'] ?? 0, $to['width'] ?? 0, $to['height'] ?? 0) <= 0) {
            throw new RuntimeException('Screen geometry changed during observation. Observe again before tapping.');
        }
        $sx = $to['width'] / $from['width'];
        $sy = $to['height'] / $from['height'];
        foreach (['nodes', 'ocr_lines'] as $field) {
            foreach ($tree[$field] ?? [] as $index => $node) {
                if (count($node['rect'] ?? []) !== 4) { continue; }
                [$x, $y, $w, $h] = $node['rect'];
                $left = max(0, min($to['width'] - 1, (int) round($x * $sx)));
                $top = max(0, min($to['height'] - 1, (int) round($y * $sy)));
                $right = min($to['width'], (int) round(($x + $w) * $sx));
                $bottom = min($to['height'], (int) round(($y + $h) * $sy));
                if ($right <= $left || $bottom <= $top) { unset($tree[$field][$index]); continue; }
                $tree[$field][$index]['rect'] = [$left, $top, $right - $left, $bottom - $top];
                $tree[$field][$index]['tap'] = [$left + intdiv($right - $left, 2), $top + intdiv($bottom - $top, 2)];
            }
            if (isset($tree[$field])) { $tree[$field] = array_values($tree[$field]); }
        }
        $tree['viewport'] = $to;
        $tree['pixel_to_point'] = $shot['pixel_to_point'];
        if (isset($shot['resolution'])) { $tree['resolution'] = $shot['resolution']; }
        return $tree;
    }

    private static function imagePolicy(array $params): string
    {
        $policy = $params['image'] ?? 'auto';
        if (!in_array($policy, ['auto', 'never', 'always'], true)) {
            throw new RuntimeException('Invalid image policy.');
        }
        return $policy;
    }

    /** Whether an already captured image should be sent to the model. */
    public static function includeObservationImage(array $facts, string $mode, string $policy): bool
    {
        if (in_array($mode, ['screenshot', 'both'], true) || $policy === 'always') { return true; }
        if ($policy === 'never') { return false; }
        // A self-drawn battle board may contain text yet still need card art and Energy icons.
        // Match the original tree fallback: a genuinely unusable native tree includes its image.
        if ($mode === 'tree' && ($facts['tree_quality'] ?? null) === 'unusable') { return true; }
        if (!empty($facts['ocr_lines'])) { return false; }
        if ($mode === 'tree' && ($facts['tree_quality'] ?? null) === 'partial' && array_key_exists('ocr_lines', $facts)) {
            foreach ($facts['nodes'] ?? [] as $node) {
                if (Screen\TreeText::labels($node) !== []) { return false; }
            }
        }
        return true;
    }

    private function observationResult(array $device, array $facts, array $images, string $mode, string $policy): AgentToolResult
    {
        foreach ($facts['ocr_lines'] ?? [] as $index => $line) {
            $rect = $line['rect'] ?? [];
            if (count($rect) === 4 && $rect[2] > 0 && $rect[3] > 0) {
                $facts['ocr_lines'][$index]['tap'] = [(int) round($rect[0] + $rect[2] / 2), (int) round($rect[1] + $rect[3] / 2)];
            }
        }
        if (!self::includeObservationImage($facts, $mode, $policy)) {
            $images = [];
            unset($facts['image_path']);
        }
        if (($facts['app'] ?? null) === GameDecision::PACKAGE && !empty($facts['ocr_lines'])) {
            $hint = GameDecision::phaseFromText($facts['ocr_lines']);
            if ($hint !== null) { $facts['game_ui_hint'] = $hint; }
        }
        $facts['image_attached'] = $images !== [];
        if (!$facts['image_attached'] && ($mode === 'ocr' || ($facts['tree_quality'] ?? 'adequate') !== 'adequate')) {
            $facts['image_hint'] = 'Use visible text targets; request mobile_observe(mode="screenshot") if the target is not represented or the screen is ambiguous.';
        }
        $facts = $this->attachGuide($facts, $device);
        return self::result(['platform' => $device['platform'], 'device' => $device['device']] + $facts, $images);
    }

    /** Surface the local guide once per observed app so game-specific execution is not missed. */
    private function attachGuide(array $facts, array $device, ?string $identifier = null): array
    {
        $identifier ??= is_string($facts['app'] ?? null) ? $facts['app'] : null;
        if ($identifier === null || $identifier === '' || $identifier === 'unknown') { return $facts; }
        $key = $device['platform'] . ':' . $device['device'] . ':' . $identifier;
        if ($key === $this->lastGuideKey) { return $facts; }
        $this->lastGuideKey = $key;
        $guide = AppCatalog::guideFor($device['platform'], $identifier);
        if ($guide !== null) { $facts['app_guide'] = $guide; }
        return $facts;
    }

    private function action(string $op, string $id, array $params): AgentToolResult
    {
        $device = $this->requireSelected();
        $args = $params;
        $observe = $args['observe'] ?? 'none';
        Screen\Resolution::validate($args['resolution'] ?? Screen\Resolution::AUTO);
        self::imagePolicy($args);
        if (!in_array($observe, ['none', 'screenshot', 'tree', 'ocr', 'both'], true)) {
            throw new RuntimeException('Invalid post-action observation mode.');
        }
        if (isset($args['submit']) && $args['submit'] !== false) {
            throw new RuntimeException('Submit separately after checking the input.');
        }
        unset($args['observe'], $args['submit'], $args['image'], $args['resolution']);
        $args = self::actionArgs($device['platform'], $op, $args);
        $result = $this->call($op, $id, $args);
        $facts = ['platform' => $device['platform'], 'device' => $device['device']] + self::facts($result);
        if ($op === 'launch_app' && ($facts['success'] ?? true) !== false) {
            $identifier = $facts['package'] ?? $facts['bundle_id'] ?? null;
            if (is_string($identifier)) { $facts = $this->attachGuide($facts, $device, $identifier); }
        }
        return $this->after($id, $params, $facts, self::images($result));
    }

    public static function actionArgs(string $platform, string $op, array $args): array
    {
        switch ($op) {
            case 'tap':
                if (!isset($args['x'], $args['y']) || !is_numeric($args['x']) || !is_numeric($args['y']) || !is_finite((float) $args['x']) || !is_finite((float) $args['y']) || $args['x'] < 0 || $args['y'] < 0) {
                    throw new RuntimeException('Tap requires nonnegative coordinates.');
                }
                break;
            case 'swipe':
                $explicit = isset($args['from_x'], $args['from_y'], $args['to_x'], $args['to_y']);
                if (!$explicit && !in_array($args['direction'] ?? '', ['up', 'down', 'left', 'right'], true)) {
                    throw new RuntimeException('Swipe requires a direction or all four coordinates.');
                }
                if ($explicit) {
                    foreach (['from_x', 'from_y', 'to_x', 'to_y'] as $coordinate) {
                        if (!is_numeric($args[$coordinate]) || !is_finite((float) $args[$coordinate]) || $args[$coordinate] < 0) {
                            throw new RuntimeException('Swipe coordinates must be nonnegative numbers.');
                        }
                    }
                    unset($args['direction']);
                }
                break;
            case 'type_text':
                if (!is_string($args['text'] ?? null)) {
                    throw new RuntimeException('Text is required.');
                }
                break;
            case 'press_button':
                $buttons = $platform === 'ios' ? ['home', 'volumeup', 'volumedown'] : array_keys(Android\InputManager::BUTTON_KEYCODES);
                if (!in_array($args['name'] ?? '', $buttons, true)) {
                    throw new RuntimeException('Button not supported on this platform.');
                }
                break;
            case 'launch_app':
                if (!is_string($args['app'] ?? null) || trim($args['app']) === '') {
                    throw new RuntimeException('App name or identifier is required.');
                }
                if ($platform === 'android') {
                    $args['package'] = AppCatalog::androidPackage($args['app']);
                }
                break;
            default:
                throw new RuntimeException('Unknown mobile action.');
        }
        return $args;
    }

    private function after(string $id, array $params, array $facts, array $images = []): AgentToolResult
    {
        if (($params['observe'] ?? 'none') !== 'none') {
            try {
                $obs = $this->observe($id, ['mode' => $params['observe'], 'screen' => $params['screen'] ?? 'main', 'image' => self::imagePolicy($params), 'resolution' => $params['resolution'] ?? Screen\Resolution::AUTO]);
                $facts['observation'] = self::facts($obs);
                $images = self::images($obs);
            } catch (RuntimeException $error) {
                $facts['observation_error'] = $error->getMessage();
            }
        }
        return self::result($facts, $images);
    }

    private function batch(string $id, array $params): AgentToolResult
    {
        $device = $this->requireSelected();
        $steps = $params['steps'] ?? [];
        if (!is_array($steps) || count($steps) < 1 || count($steps) > 15) {
            throw new RuntimeException('Batch requires 1–15 steps.');
        }
        $screen = $params['screen'] ?? 'main';
        if (!in_array($screen, ['main', 'background'], true) || ($device['platform'] === 'ios' && $screen !== 'main')) {
            throw new RuntimeException('Screen not supported on the selected platform.');
        }
        Screen\Resolution::validate($params['resolution'] ?? Screen\Resolution::AUTO);
        self::imagePolicy($params);
        if (!in_array($params['observe'] ?? 'none', ['none', 'screenshot', 'tree', 'ocr', 'both'], true)) {
            throw new RuntimeException('Invalid post-action observation mode.');
        }
        $prepared = [];
        foreach ($steps as $step) {
            if (!is_array($step) || !is_string($step['op'] ?? null)) {
                throw new RuntimeException('Each batch step must contain an operation.');
            }
            $op = $step['op'];
            $args = $step['args'] ?? [];
            if (!is_array($args)) {
                throw new RuntimeException('Batch arguments must be an object.');
            }
            if (isset($args['submit']) && $args['submit'] !== false) {
                throw new RuntimeException('Submit separately after checking the input.');
            }
            if ($op === 'wait' && (!is_numeric($args['seconds'] ?? 1) || !is_finite((float) ($args['seconds'] ?? 1)))) {
                throw new RuntimeException('Wait duration must be a finite number.');
            }
            $args = $op === 'wait' ? ['seconds' => max(0.1, min(10.0, (float) ($args['seconds'] ?? 1)))] : self::actionArgs($device['platform'], $op, $args);
            $prepared[] = [$op, $args];
        }
        $run = function () use ($prepared, $device, $id, $screen): array {
            $done = [];
            $facts = ['platform' => $device['platform'], 'device' => $device['device']];
            foreach ($prepared as $index => [$op, $args]) {
                try {
                    if ($op === 'wait') {
                        \Fiber::getCurrent() !== null ? \Pig\Async\Async::delay($args['seconds']) : usleep((int) ($args['seconds'] * 1e6));
                        $stepFacts = ['seconds' => $args['seconds']];
                    } else {
                        unset($args['observe'], $args['submit'], $args['image'], $args['resolution']);
                        $stepFacts = self::facts($this->call($op, $id, ['screen' => $screen, 'observe' => 'none'] + $args));
                    }
                    if (($stepFacts['success'] ?? true) === false || ($op === 'type_text' && ($stepFacts['verified'] ?? null) !== true)) {
                        $facts['failed_step'] = $stepFacts;
                        throw new RuntimeException('Step failed or input was not verified. Inspect before continuing.');
                    }
                    $done[] = ['op' => $op] + $stepFacts;
                } catch (RuntimeException $error) {
                    $facts['stopped_at'] = $index;
                    $facts['error'] = $error->getMessage();
                    break;
                }
            }
            return $facts + ['completed' => count($done), 'results' => $done];
        };
        // An already validated Android virtual display can be reused for adjacent steps.
        // Launching another app stays on the ordinary path (orientation and focus may change).
        $pin = $device['platform'] === 'android' && $screen === 'background'
            && !in_array('launch_app', array_column($prepared, 0), true);
        $facts = $pin ? $this->androidHelper->withBackgroundBatch($device['device'], $run) : $run();
        return $this->after($id, $params, $facts);
    }

    /** Fast game observation/choice. One capture per decision; OCR only on the final frame. */
    private function game(string $id, array $params, ExtensionContext $ctx): AgentToolResult
    {
        $device = $this->requireSelected();
        if ($device['platform'] !== 'android') { throw new RuntimeException('The game decision profile currently identifies the Android Pokémon TCG Pocket package.'); }
        $mode = $params['mode'] ?? 'phase';
        if (!in_array($mode, ['phase', 'wait', 'choose'], true)) { throw new RuntimeException('Unknown game decision mode.'); }
        $screen = $params['screen'] ?? 'main';
        if (!in_array($screen, ['main', 'background'], true)) { throw new RuntimeException('Invalid game screen.'); }
        $policy = self::imagePolicy($params);
        $prior = $this->observedSpaces[$screen] ?? null;
        $requested = $params['resolution'] ?? Screen\Resolution::AUTO;
        Screen\Resolution::validate($requested);
        // Candidate coordinates belong to the preceding observation, including its resolution.
        if ($mode === 'choose' && $requested === Screen\Resolution::AUTO && ($prior['app'] ?? null) === GameDecision::PACKAGE) {
            $requested = $prior['resolution'];
        }
        $model = GameDecision::selectModel($ctx->modelRegistry);
        if ($model === null) {
            return self::result(['needs_inspection' => true, 'error' => 'No configured image-capable classifier; inspect the game or configure a fast decision model.']);
        }
        $targets = $params['wait_for'] ?? GameDecision::DEFAULT_WAIT_TARGETS;
        if (!is_array($targets) || $targets === [] || count(array_filter($targets, 'is_string')) !== count($targets)
            || array_diff($targets, array_keys(GameDecision::PHASES)) !== [] || in_array('inspect', $targets, true)) {
            throw new RuntimeException('Invalid wait_for phases.');
        }
        $seconds = $params['timeout_seconds'] ?? 15;
        if (!is_numeric($seconds) || !is_finite((float) $seconds) || $seconds < 1 || $seconds > 25) {
            throw new RuntimeException('Game wait timeout must be between 1 and 25 seconds.');
        }
        $state = $params['state'] ?? [];
        if (!is_array($state)) { throw new RuntimeException('Game board state must be an object.'); }
        $candidates = $mode === 'choose' ? GameDecision::validateCandidates($params['candidates'] ?? null) : [];
        if ($mode === 'choose' && ($params['execute'] ?? false) === true) {
            foreach ($candidates as $candidate) {
                if ($candidate['expected'] === null) { throw new RuntimeException('An executed game candidate needs its expected visible outcome.'); }
            }
        }
        $allowed = $mode === 'choose' ? [...array_keys($candidates), 'inspect'] : array_keys(GameDecision::PHASES);
        $started = microtime(true);
        $deadline = $started + (float) $seconds;
        $usage = new Usage();
        $attempts = 0;
        $facts = [];
        $images = [];
        $answer = null;
        $observedPhase = null;
        $knownChoicePhase = null;
        $textPhase = null;
        $result = null;
        do {
            if ($ctx->signal?->aborted() || $ctx->hasPendingMessages()) { break; }
            $shot = $this->observe($id, ['mode' => 'screenshot', 'screen' => $screen, 'resolution' => $requested]);
            $facts = self::facts($shot);
            $images = self::images($shot);
            if (($facts['app'] ?? null) !== GameDecision::PACKAGE || $images === []) {
                throw new RuntimeException('The selected screen does not currently show Pokémon TCG Pocket.');
            }
            if ($mode === 'choose'
                && (($prior['app'] ?? null) !== GameDecision::PACKAGE || ($prior['viewport'] ?? null) !== ($facts['viewport'] ?? null)
                    || ($prior['pixel_to_point'] ?? null) !== ($facts['pixel_to_point'] ?? null))) {
                return self::result(['needs_inspection' => true, 'error' => 'Candidate coordinates belong to a different or unknown viewport. Observe again and rebuild the candidates.'] + $facts, $images);
            }
            $attempts++;
            if ($mode === 'choose') {
                $facts = $this->gameOcr($facts);
                $knownChoicePhase = GameDecision::phaseFromText($facts['ocr_lines'] ?? []);
                if ($knownChoicePhase !== null && !in_array($knownChoicePhase['phase'], GameDecision::ACTIONABLE_PHASES, true)) { break; }
            }
            $result = $mode === 'choose'
                ? GameDecision::choose($ctx->modelRegistry, $model, $images, $state, $candidates, $ctx->signal, $knownChoicePhase)
                : GameDecision::phase($ctx->modelRegistry, $model, $images, $ctx->signal);
            if ($result->usage !== null) { $usage = $usage->plus($result->usage); }
            $answer = GameDecision::acceptedChoice($result, $allowed);
            $textPhase = null;
            if ($mode !== 'choose' && ($answer === null || $answer->choice === 'inspect') && $result->stopReason === \Pig\Ai\StopReason::Stop) {
                // An uncertain visual classification can still be settled by an explicit
                // waiting/setup/result label. Do not OCR every confident waiting frame.
                $facts = $this->gameOcr($facts);
                $textPhase = GameDecision::phaseFromText($facts['ocr_lines'] ?? []);
            }
            if ($mode === 'choose' && $knownChoicePhase === null) {
                $observedPhase = GameDecision::acceptedChoice($result, array_keys(GameDecision::PHASES), 'phase');
                if ($observedPhase === null || !in_array($observedPhase->choice, GameDecision::ACTIONABLE_PHASES, true)) { $answer = null; }
            }
            $phase = $textPhase['phase'] ?? $answer?->choice ?? 'inspect';
            if ($mode !== 'wait' || $phase === 'inspect' || in_array($phase, $targets, true)) { break; }
            // Only confirmed waiting phases justify more polls. Opening setup and other
            // player decisions must return immediately.
            if (!in_array($phase, GameDecision::WAITING_PHASES, true) || microtime(true) >= $deadline) { break; }
            $delay = min(0.8, max(0.0, $deadline - microtime(true)));
            if ($delay > 0) {
                \Fiber::getCurrent() !== null ? \Pig\Async\Async::delay($delay) : usleep((int) ($delay * 1e6));
            }
        } while (microtime(true) < $deadline);
        $phaseHint = $mode !== 'choose' && $textPhase === null && $answer === null ? GameDecision::phaseHint($result) : null;
        $choice = $textPhase['phase'] ?? $answer?->choice ?? $phaseHint?->choice ?? 'inspect';
        $needsInspection = $choice === 'inspect' || $phaseHint !== null;
        $rawAnswer = $result?->answers['decision'] ?? null;
        if (!$rawAnswer instanceof \Pig\Ai\ClassifierChoiceAnswer) { $rawAnswer = null; }
        $meta = ['mode' => $mode, $mode === 'choose' ? 'choice' : 'phase' => $choice,
            'confidence' => $textPhase === null ? ($answer?->confidence ?? $phaseHint?->confidence) : null, 'phase_source' => $textPhase !== null ? 'ocr' : ($phaseHint !== null ? 'classifier_hint' : 'classifier'),
            'model' => $model->provider . '/' . $model->id,
            'observations' => $attempts, 'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
            'needs_inspection' => $needsInspection];
        if ($textPhase !== null) { $meta['phase_text'] = $textPhase['text']; if (isset($textPhase['target_type'])) { $meta['target_type'] = $textPhase['target_type']; } }
        if ($needsInspection || $textPhase !== null) {
            $meta['classifier_choice'] = $rawAnswer?->choice ?? null;
            $meta['classifier_confidence'] = $rawAnswer?->confidence ?? null;
        }
        if ($mode === 'wait') { $meta['matched'] = !$needsInspection && in_array($choice, $targets, true); }
        if ($mode === 'choose') {
            $meta['observed_phase'] = $knownChoicePhase['phase'] ?? $observedPhase?->choice;
            if ($knownChoicePhase !== null) { $meta['phase_text'] = $knownChoicePhase['text']; }
        }
        if ($result?->errorMessage !== null) { $meta['classifier_error'] = $result->errorMessage; }
        if ($mode === 'choose' && ($params['execute'] ?? false) === true && isset($candidates[$choice]) && !$needsInspection
            && !($ctx->signal?->aborted() ?? false) && !$ctx->hasPendingMessages()) {
            $candidate = $candidates[$choice];
            // Keep the already captured before frame and request one after frame for verification.
            $execution = $this->batch($id, ['screen' => $screen, 'steps' => $candidate['steps'], 'observe' => 'ocr', 'image' => 'always', 'resolution' => $requested]);
            $executionFacts = self::facts($execution);
            $afterImages = self::images($execution);
            $outcome = null;
            if (($executionFacts['completed'] ?? 0) === count($candidate['steps']) && $afterImages !== []
                && !($ctx->signal?->aborted() ?? false) && !$ctx->hasPendingMessages()) {
                $verification = GameDecision::verify($ctx->modelRegistry, $model, $images[0], $afterImages[0], $candidate['meaning'], $candidate['expected'], $ctx->signal);
                if ($verification->usage !== null) { $usage = $usage->plus($verification->usage); }
                $outcome = GameDecision::acceptedChoice($verification, array_keys(GameDecision::OUTCOMES), 'outcome');
            }
            $outcomeName = $outcome?->choice ?? 'inspect';
            $meta['game_outcome'] = $outcomeName;
            $meta['outcome_confidence'] = $outcome?->confidence;
            $meta['needs_inspection'] = $outcomeName !== 'applied';
            $meta['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
            if ($outcomeName !== 'applied') {
                $meta['next'] = $outcomeName === 'transition' ? 'Wait for the stable board; do not repeat the move.' : 'Inspect the current target and legal move; do not repeat the same coordinates blindly.';
            }
            $showImage = $policy === 'always' || ($policy === 'auto' && in_array($outcomeName, ['unchanged', 'invalid', 'inspect'], true));
            if (!$showImage && isset($executionFacts['observation'])) {
                unset($executionFacts['observation']['image_path']);
                $executionFacts['observation']['image_attached'] = false;
            }
            $meta['execution'] = $executionFacts;
            return new AgentToolResult([new TextContent(self::json($meta)), ...($showImage ? $afterImages : [])], usage: $usage);
        }
        if (($params['text'] ?? true) === true) { $facts = $this->gameOcr($facts); }
        $visualPlanning = $mode !== 'choose' && in_array($choice, GameDecision::ACTIONABLE_PHASES, true);
        $imagePolicy = $policy === 'always' || ($policy === 'auto' && ($needsInspection || $visualPlanning)) ? 'always' : 'never';
        $shown = $this->observationResult($device, $meta + $facts, $images, 'ocr', $imagePolicy);
        return new AgentToolResult($shown->content, usage: $usage);
    }

    private function gameOcr(array $facts): array
    {
        if (array_key_exists('ocr_lines', $facts) || isset($facts['ocr']) || !isset($facts['image_path'], $facts['viewport']) || !Screen\VisionOcr::available()) {
            return $facts;
        }
        try {
            $lines = Screen\VisionOcr::recognize($facts['image_path'], $facts['viewport']['width'], $facts['viewport']['height']);
            $facts['ocr_lines'] = Screen\TreeText::missingLines($lines, []);
        } catch (RuntimeException $error) {
            $facts['ocr'] = 'OCR failed: ' . $error->getMessage();
        }
        return $facts;
    }

    private static function json(array $facts): string
    {
        return json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function facts(AgentToolResult $result): array
    {
        $content = $result->content[0] ?? null;
        if (!$content instanceof TextContent) {
            throw new RuntimeException('Driver returned no structured facts.');
        }
        return json_decode($content->text, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function images(AgentToolResult $result): array
    {
        return array_values(array_filter($result->content, static fn ($c) => $c instanceof ImageContent));
    }

    private static function result(array $facts, array $images = []): AgentToolResult
    {
        return new AgentToolResult([new TextContent(self::json($facts)), ...$images]);
    }
}
