<?php

declare(strict_types=1);

namespace PigMobileUse;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Ai\Usage;
use Pig\Async\AbortSignal;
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
    /** @var array<string, string> last confirmed or hinted game phase, per screen */
    private array $observedGamePhases = [];
    /** Short-lived wrong-card rejection evidence, isolated by screen. */
    private array $cardRetryGuards = [];
    private bool $busy = false;

    private readonly AdbClient $adb;
    private readonly Android\Helper $androidHelper;
    private readonly Phone $iphone;
    private readonly DeviceManager $devices;
    private readonly GameTrace $gameTrace;

    private function __construct()
    {
        $this->adb = new AdbClient();
        $this->androidHelper = new Android\Helper($this->adb);
        $this->iphone = new Phone();
        $this->devices = new DeviceManager($this->adb);
        $this->gameTrace = new GameTrace();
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
        $pig->registerCommand('mobile', ['handler' => static function (string $args, $ctx) use ($self): void {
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
        }, 'description' => 'Mobile devices, screenshot, background screen and iOS setup (ios help)']);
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
            description: 'Default Pokémon battle path: choose a legal move from the current board and execute it once. Local evidence checks explicit rejection, phase transitions and unchanged frames; the returned board image is for immediate main-model outcome review. No outcome classifier by default. Use phase/wait only when waiting or unclear, state for missing board facts, and choose only for genuine alternatives. Active card drags use execute, not raw swipes.',
            promptGuidelines: ['For Pokémon TCG Pocket, use execute for each chosen battle move. Read its returned image directly; observed means review that image and continue, not repeat observation or assume failure. Do not call state after a usable phase/wait/execute image. Supply action_type, concise tactical reason and expected result. After a wrong-card rejection, inspect the intended hand card with a visual tap before retrying, or choose another useful move. Prioritize ready attacks and actual displayed turn time. When a known attack is ready, use one execute candidate with action_type=attack, attack_label (exact localized name), and one tap on the observed Active Pokémon; do not open the picker in a separate model turn.'],
            parameters: ['type' => 'object', 'properties' => [
                'mode' => ['type' => 'string', 'enum' => ['phase', 'state', 'wait', 'choose', 'execute'], 'description' => 'Default phase. state returns observed interaction, board evidence, timer and unknown facts. execute runs one observed legal move, checks local evidence and returns the actual board for immediate review.'],
                'screen' => $screen,
                'wait_for' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['matchmaking', 'intro', 'animation', 'setup', 'own_turn', 'choose_target', 'result', 'menu', 'opponent_turn']], 'description' => 'For wait; default setup, own_turn, choose_target, result.'],
                'timeout_seconds' => ['type' => 'number', 'minimum' => 1, 'maximum' => 25, 'description' => 'Bounded wait time, default 15 seconds.'],
                'state' => ['type' => 'object', 'description' => 'Known current board facts for choose. Unknown facts remain unknown.'],
                'detail' => ['type' => 'boolean', 'description' => 'For state: explicitly request image classification for interaction and categorical board facts. Default false (OCR and image only).'],
                'verify' => ['type'=>'string','enum'=>['local','classifier'],'description'=>'Execute outcome checking: local (default) returns the board for main-model review; classifier explicitly adds an image comparison when local evidence is insufficient.'],
                'candidates' => ['type' => 'array', 'maxItems' => 12, 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'meaning' => ['type' => 'string'], 'reason' => ['type' => 'string', 'description' => 'Concise tactical rationale based on observed facts and known card rules; retained for post-match review.'], 'action_type' => ['type' => 'string', 'enum' => array_keys(GameDecision::ACTION_TYPES), 'description' => 'Semantic game action used for outcome verification and diagnosis.'], 'attack_label'=>['type'=>'string','description'=>'For attack: exact localized attack name. Supply one observed Active Pokémon tap; tool opens picker, reads and taps the unique visible label in the same call.'], 'expected' => ['type' => 'string', 'description' => 'Expected visible game-state change; required for execution.'], 'expect_kind' => ['type' => 'string', 'enum' => ['card_placement', 'other'], 'description' => 'card_placement for a visible hand-to-board move; enables fast unchanged detection.'], 'steps' => ['type' => 'array', 'items' => ['type' => 'object']]], 'required' => ['id', 'meaning', 'steps']], 'description' => 'Observed legal actions; coordinates must come from the current view.'],
                'execute' => ['type' => 'boolean', 'description' => 'For choose only: run the selected observed gameplay steps. Default false.'],
                'text' => ['type' => 'boolean', 'description' => 'Return OCR on the final phase frame, default true. Phase/wait use explicit OCR evidence before classifying an ambiguous frame.'],
                'image' => $image,
                'resolution' => $resolution,
            ], 'required' => []],
            execute: function (string $id, array $params, ?AbortSignal $signal, ?Closure $onUpdate, ExtensionContext $ctx) use ($pig): AgentToolResult {
                return $this->exclusive(fn () => $this->tracedGame($id, $params, $ctx, $pig->artifactsDirectory()));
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
        $this->observedGamePhases = [];
        $this->cardRetryGuards = [];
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
            $this->observedSpaces[$screen] = array_intersect_key($facts, array_flip(['app', 'viewport', 'pixel_to_point', 'resolution', 'image_path']));
        }
        $this->rememberGamePhase($screen, $facts);
    }

    private function rememberGamePhase(string $screen, array $facts): void
    {
        if (($facts['app'] ?? null) !== GameDecision::PACKAGE) { unset($this->observedGamePhases[$screen], $this->cardRetryGuards[$screen]); return; }
        $hint = GameDecision::phaseFromText($facts['ocr_lines'] ?? []);
        $phase = $facts['phase'] ?? $hint['phase'] ?? null;
        if (is_string($phase) && isset(GameDecision::PHASES[$phase]) && $phase !== 'inspect') {
            $this->observedGamePhases[$screen] = $phase;
        } else {
            unset($this->observedGamePhases[$screen]);
        }
    }

    private function assertGameDragPolicy(string $screen, string $op, array $args): void
    {
        if (GameDecision::requiresVerifiedDrag(GameDecision::profile(), $this->observedSpaces[$screen]['app'] ?? null,
            $this->observedGamePhases[$screen] ?? null, $op, $args)) {
            throw new RuntimeException('Active Pokémon card drags must use mobile_game(mode="execute") with one observed candidate and its expected visible outcome. No input was sent.');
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
        $this->assertGameDragPolicy($params['screen'] ?? 'main', $op, $args);
        $actionStarted = microtime(true);
        $result = $this->call($op, $id, $args);
        $facts = ['platform' => $device['platform'], 'device' => $device['device'], 'action_elapsed_ms' => (int) round((microtime(true) - $actionStarted) * 1000)] + self::facts($result);
        if ($op === 'launch_app' && ($facts['success'] ?? true) !== false) {
            unset($this->observedGamePhases[$params['screen'] ?? 'main'], $this->cardRetryGuards[$params['screen'] ?? 'main']);
            $identifier = $facts['package'] ?? $facts['bundle_id'] ?? null;
            if (is_string($identifier)) { $facts = $this->attachGuide($facts, $device, $identifier); }
        }
        $returned = $this->after($id, $params, $facts, self::images($result));
        $screen = $params['screen'] ?? 'main';
        $guard = $this->cardRetryGuards[$screen] ?? null;
        // Require an actual observed tap in the affected hand area, not merely a second
        // screenshot or a slightly different drag coordinate. The model still identifies the card.
        if ($guard !== null && $op === 'tap' && ($facts['success'] ?? true) !== false
            && self::images($returned) !== [] && (self::facts($returned)['observation']['viewport'] ?? null) === $guard['viewport'] && GameDecision::nearbyDrag($guard['drag'], ['from_x'=>$args['x'],'from_y'=>$args['y']], $guard['viewport'])) {
            unset($this->cardRetryGuards[$screen]);
        }
        return $returned;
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
            $observationStarted = microtime(true);
            try {
                $obs = $this->observe($id, ['mode' => $params['observe'], 'screen' => $params['screen'] ?? 'main', 'image' => self::imagePolicy($params), 'resolution' => $params['resolution'] ?? Screen\Resolution::AUTO]);
                $facts['observation'] = self::facts($obs);
                $images = self::images($obs);
            } catch (RuntimeException $error) {
                $facts['observation_error'] = $error->getMessage();
            }
            $facts['observation_elapsed_ms'] = (int) round((microtime(true) - $observationStarted) * 1000);
        }
        return self::result($facts, $images);
    }

    private function batch(string $id, array $params, bool $verifiedGameExecution = false): AgentToolResult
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
            if (!$verifiedGameExecution) { $this->assertGameDragPolicy($screen, $op, $args); }
            $prepared[] = [$op, $args];
        }
        $run = function () use ($prepared, $device, $id, $screen): array {
            $done = [];
            $facts = ['platform' => $device['platform'], 'device' => $device['device']];
            foreach ($prepared as $index => [$op, $args]) {
                $stepStarted = microtime(true);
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
                    $done[] = ['op' => $op, 'elapsed_ms' => (int) round((microtime(true) - $stepStarted) * 1000)] + $stepFacts;
                } catch (RuntimeException $error) {
                    $facts['failed_step_elapsed_ms'] = (int) round((microtime(true) - $stepStarted) * 1000);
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

    /** Keep the audit independently of whether codemode returns or filters the tool details. */
    private function tracedGame(string $id, array $params, ExtensionContext $ctx, string $artifactDirectory): AgentToolResult
    {
        $started = microtime(true);
        $record = ['tool_call_id'=>$id,'request'=>$params];
        try {
            $result = $this->game($id, $params, $ctx);
            $facts = self::facts($result);
        } catch (\Throwable $error) {
            try { $this->gameTrace->append($artifactDirectory, $record + ['error'=>$error->getMessage(),'wall_ms'=>(int)round((microtime(true)-$started)*1000)]); }
            catch (\Throwable) { /* Preserve the original error. */ }
            throw $error;
        }
        try {
            $facts['game_trace_path'] = $this->gameTrace->append($artifactDirectory, $record + ['result'=>$facts,
                'evidence'=>$result->details['game_trace']??null,'wall_ms'=>(int)round((microtime(true)-$started)*1000)]);
        } catch (\Throwable $error) {
            // A failed audit write must never cause an already executed move to be retried.
            $facts['game_trace_error'] = $error->getMessage();
        }
        return new AgentToolResult([new TextContent(self::json($facts)), ...array_slice($result->content, 1)], $result->details, $result->usage, $result->structuredContent, $result->terminate);
    }

    /** Fast game observation/choice. One capture per decision; OCR only on the final frame. */
    private function game(string $id, array $params, ExtensionContext $ctx): AgentToolResult
    {
        $device = $this->requireSelected();
        if ($device['platform'] !== 'android') { throw new RuntimeException('The game decision profile currently identifies the Android Pokémon TCG Pocket package.'); }
        $mode = $params['mode'] ?? 'phase';
        if (!in_array($mode, ['phase', 'state', 'wait', 'choose', 'execute'], true)) { throw new RuntimeException('Unknown game decision mode.'); }
        $decisionMode = in_array($mode, ['choose', 'execute'], true);
        $willExecute = $mode === 'execute' || ($mode === 'choose' && ($params['execute'] ?? false) === true);
        $screen = $params['screen'] ?? 'main';
        if (!in_array($screen, ['main', 'background'], true)) { throw new RuntimeException('Invalid game screen.'); }
        $policy = self::imagePolicy($params);
        $prior = $this->observedSpaces[$screen] ?? null;
        $requested = $params['resolution'] ?? Screen\Resolution::AUTO;
        Screen\Resolution::validate($requested);
        // Candidate coordinates belong to the preceding observation, including its resolution.
        if ($decisionMode && $requested === Screen\Resolution::AUTO && ($prior['app'] ?? null) === GameDecision::PACKAGE) {
            $requested = $prior['resolution'];
        }
        $model = GameDecision::selectModel($ctx->modelRegistry);
        if ($mode === 'state') { return $this->gameState($id, $params, $ctx, $device, $model, $screen, $requested, $policy); }
        $verificationMode = GameDecision::verificationMode($params);
        if ($model === null && $mode === 'choose') {
            return self::result(['needs_inspection' => true, 'input_sent'=>false, 'diagnosis'=>['category'=>'verification_unavailable','reason'=>'No image-capable classifier is configured.'], 'error' => 'No configured image-capable classifier; choose from the current image and use execute.']);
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
        $candidates = $decisionMode ? GameDecision::validateCandidates($params['candidates'] ?? null) : [];
        if ($mode === 'execute' && count($candidates) !== 1) { throw new RuntimeException('Execute requires exactly one already chosen observed legal candidate.'); }
        if ($willExecute) {
            foreach ($candidates as $candidate) {
                if ($candidate['expected'] === null) { throw new RuntimeException('An executed game candidate needs its expected visible outcome.'); }
            }
        }
        $allowed = $decisionMode ? [...array_keys($candidates), 'inspect'] : array_keys(GameDecision::PHASES);
        $started = microtime(true);
        $deadline = $started + (float) $seconds;
        $timings = ['capture_ms'=>0,'ocr_ms'=>0,'decision_ms'=>0,'wait_ms'=>0,'input_ms'=>0,'post_observation_ms'=>0,'verification_ms'=>0];
        $usage = new Usage();
        $attempts = 0;
        $facts = [];
        $images = [];
        $answer = null;
        $observedPhase = null;
        $knownChoicePhase = null;
        $directChoice = null;
        $constraintError = null;
        $staleAttack = null;
        $retryBlocked = false;
        $textPhase = null;
        $result = null;
        do {
            if ($ctx->signal?->aborted() || $ctx->hasPendingMessages()) { break; }
            $t = microtime(true);
            $shot = $this->observe($id, ['mode' => 'screenshot', 'screen' => $screen, 'resolution' => $requested]);
            $timings['capture_ms'] += (int) round((microtime(true) - $t) * 1000);
            $facts = self::facts($shot);
            $images = self::images($shot);
            if (($facts['app'] ?? null) !== GameDecision::PACKAGE || $images === []) {
                throw new RuntimeException('The selected screen does not currently show Pokémon TCG Pocket.');
            }
            if ($decisionMode
                && (($prior['app'] ?? null) !== GameDecision::PACKAGE || ($prior['viewport'] ?? null) !== ($facts['viewport'] ?? null)
                    || ($prior['pixel_to_point'] ?? null) !== ($facts['pixel_to_point'] ?? null))) {
                return self::result(['needs_inspection' => true, 'input_sent'=>false, 'diagnosis'=>['category'=>'coordinate_context_mismatch','reason'=>'Candidate coordinates are not associated with the current viewport.'], 'error' => 'Candidate coordinates belong to a different or unknown viewport. Observe again and rebuild the candidates.'] + $facts, $images);
            }
            $attempts++;
            if ($decisionMode) {
                $facts = $this->timedGameOcr($facts, $timings);
                $knownChoicePhase = GameDecision::phaseFromText($facts['ocr_lines'] ?? []);
                if ($knownChoicePhase !== null && !in_array($knownChoicePhase['phase'], GameDecision::ACTIONABLE_PHASES, true)) { $constraintError = 'Current visible phase does not allow a player move.'; break; }
                $candidates = array_filter($candidates, static fn ($candidate): bool => GameDecision::compatibleAction($candidate['action_type'], $knownChoicePhase));
                if ($candidates === []) { $constraintError = 'The explicit current game prompt is incompatible with the supplied action types.'; break; }
                $candidates = array_filter($candidates, static function (array $candidate) use ($prior, $facts, &$staleAttack): bool {
                    if ($candidate['action_type'] !== 'attack' || ($candidate['steps'][0]['op'] ?? null) !== 'tap') { return true; }
                    $stale = GameDecision::staleAttackTarget($prior['image_path'] ?? null, $facts['image_path'] ?? null, $candidate['steps'][0]['args']);
                    if ($stale !== null) { $staleAttack = $stale; return false; }
                    return true;
                });
                if ($candidates === []) {
                    $constraintError = 'The previously observed attack target has visibly changed. No input was sent; review the returned current board.';
                    break;
                }
                $guard = $this->cardRetryGuards[$screen] ?? null;
                $candidates = array_filter($candidates, static fn ($candidate): bool => !GameDecision::blocksCardRetry($guard, $candidate, $facts['viewport'] ?? [], $knownChoicePhase['phase'] ?? null, microtime(true)));
                if ($candidates === []) {
                    $retryBlocked = true;
                    $constraintError = 'Recent wrong-card rejection near this hand position. Inspect/select the intended card with mobile_tap(observe="ocr", image="always") or choose a different confirmed legal move. No drag was sent.';
                    break;
                }
                $allowed = [...array_keys($candidates), 'inspect'];
                if ($mode === 'execute') {
                    // The main model already chose this observed legal action. Do not classify it again.
                    $directChoice = array_key_first($candidates);
                    break;
                }
            }
            $result = null; $answer = null; $textPhase = null;
            if (!$decisionMode) {
                $facts = $this->timedGameOcr($facts, $timings);
                $textPhase = GameDecision::phaseFromText($facts['ocr_lines'] ?? []);
            }
            // Explicit visible UI labels take precedence. Classify only an ambiguous phase
            // or genuinely competing choices. No classifier is necessary to return a board.
            if ($textPhase === null && $model !== null) {
                $t = microtime(true);
                $result = $mode === 'choose'
                    ? GameDecision::choose($ctx->modelRegistry, $model, $images, $state, $candidates, $ctx->signal, $knownChoicePhase)
                    : GameDecision::phase($ctx->modelRegistry, $model, $images, $ctx->signal);
                $timings['decision_ms'] += (int) round((microtime(true) - $t) * 1000);
                if ($result->usage !== null) { $usage = $usage->plus($result->usage); }
                $answer = GameDecision::acceptedChoice($result, $allowed);
            }
            if ($mode === 'choose' && $knownChoicePhase === null && $result !== null) {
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
                $t = microtime(true);
                \Fiber::getCurrent() !== null ? \Pig\Async\Async::delay($delay) : usleep((int) ($delay * 1e6));
                $timings['wait_ms'] += (int) round((microtime(true) - $t) * 1000);
            }
        } while (microtime(true) < $deadline);
        $phaseHint = !$decisionMode && $textPhase === null && $answer === null ? GameDecision::phaseHint($result) : null;
        $choice = $directChoice ?? $textPhase['phase'] ?? $answer?->choice ?? $phaseHint?->choice ?? 'inspect';
        $needsInspection = $choice === 'inspect' || $phaseHint !== null;
        $rawAnswer = $result?->answers['decision'] ?? null;
        if (!$rawAnswer instanceof \Pig\Ai\ClassifierChoiceAnswer) { $rawAnswer = null; }
        $meta = ['mode' => $mode, $decisionMode ? 'choice' : 'phase' => $choice,
            'confidence' => $textPhase === null ? ($answer?->confidence ?? $phaseHint?->confidence) : null, 'phase_source' => $directChoice !== null ? 'observed_plan' : ($textPhase !== null ? 'ocr' : ($phaseHint !== null ? 'classifier_hint' : ($result !== null ? 'classifier' : 'unknown'))),
            'model' => $model === null ? null : $model->provider . '/' . $model->id,
            'observations' => $attempts, 'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
            'needs_inspection' => $needsInspection];
        if ($textPhase !== null) { $meta['phase_text'] = $textPhase['text']; if (isset($textPhase['target_type'])) { $meta['target_type'] = $textPhase['target_type']; } }
        if ($needsInspection || $textPhase !== null) {
            $meta['classifier_choice'] = $rawAnswer?->choice ?? null;
            $meta['classifier_confidence'] = $rawAnswer?->confidence ?? null;
        }
        if ($mode === 'wait') { $meta['matched'] = !$needsInspection && in_array($choice, $targets, true); }
        if ($decisionMode) {
            $meta['observed_phase'] = $knownChoicePhase['phase'] ?? $observedPhase?->choice;
            if ($knownChoicePhase !== null) { $meta['phase_text'] = $knownChoicePhase['text']; }
            if ($constraintError !== null) { $meta['diagnosis'] = ['category'=>$retryBlocked ? 'card_retry_blocked' : ($staleAttack !== null ? 'stale_attack_target' : 'game_rule_or_target'),'reason'=>$constraintError]; if ($staleAttack !== null) { $meta['outcome_evidence'] = $staleAttack; } }
        }
        if ($result?->errorMessage !== null) { $meta['classifier_error'] = $result->errorMessage; }
        if ($willExecute && isset($candidates[$choice]) && !$needsInspection
            && !($ctx->signal?->aborted() ?? false) && !$ctx->hasPendingMessages()) {
            $candidate = $candidates[$choice];
            $beforePath = $facts['image_path'] ?? null;
            $beforeInteraction = GameState::interactionFromText($facts['ocr_lines'] ?? []);
            $beforeRejection = GameState::rejectionFromText($facts['ocr_lines'] ?? []);
            // Keep the already captured before frame and request one after frame for verification.
            $execution = $this->executeGameCandidate($id, $candidate, $screen, $requested, $ctx);
            $executionFacts = self::facts($execution);
            $expectedSteps = count($candidate['steps']) + ($candidate['attack_label'] !== null ? 1 : 0);
            $afterImages = self::images($execution);
            $afterPath = $executionFacts['observation']['image_path'] ?? null;
            $timings['input_ms'] = array_sum(array_column($executionFacts['results'] ?? [], 'elapsed_ms'));
            $timings['post_observation_ms'] = $executionFacts['observation_elapsed_ms'] ?? 0;
            $outcome = null;
            $verification = null;
            $unchanged = null;
            $invalid = null;
            $localApplied = null;
            $postInteraction = GameState::interactionFromText($executionFacts['observation']['ocr_lines'] ?? []);
            $t = microtime(true);
            if (($executionFacts['completed'] ?? 0) === $expectedSteps && $afterImages !== []
                && !($ctx->signal?->aborted() ?? false) && !$ctx->hasPendingMessages()) {
                $postRejection = GameState::rejectionFromText($executionFacts['observation']['ocr_lines'] ?? []);
                if ($postRejection !== null && $postRejection['reason_code'] !== ($beforeRejection['reason_code'] ?? null)) { $invalid = $postRejection; }
                if ($invalid === null) { $localApplied = GameDecision::localAppliedEvidence($candidate['action_type'], $beforeInteraction, $postInteraction); }
                if ($invalid === null && $localApplied === null) { $unchanged = GameDecision::unchangedEvidence($images[0], $afterImages[0], $candidate['expect_kind']); }
                if ($invalid === null && $localApplied === null && $unchanged === null && $verificationMode === 'classifier' && $model !== null) {
                    $verification = GameDecision::verify($ctx->modelRegistry, $model, $images[0], $afterImages[0], $candidate['meaning'], $candidate['expected'], $ctx->signal, $candidate['action_type']);
                    if ($verification->usage !== null) { $usage = $usage->plus($verification->usage); }
                    $outcome = GameDecision::acceptedChoice($verification, array_keys(GameDecision::OUTCOMES), 'outcome');
                }
            }
            $timings['verification_ms'] = (int) round((microtime(true) - $t) * 1000);
            $reviewable = ($executionFacts['completed'] ?? 0) === $expectedSteps && $afterImages !== [];
            $outcomeName = $invalid !== null ? 'invalid' : ($localApplied !== null ? 'applied' : ($unchanged !== null ? 'unchanged' : ($outcome?->choice ?? ($reviewable && $verification === null ? 'observed' : 'inspect'))));
            $meta['verification_mode'] = $verificationMode;
            $meta['verification_classifier_used'] = $verification !== null;
            if ($verificationMode === 'classifier' && $model === null && $outcomeName === 'observed') { $meta['verification_error'] = 'No configured image classifier; review the returned board.'; }
            $meta['post_interaction'] = $postInteraction;
            $meta['remaining_seconds'] = GameState::remainingSeconds($executionFacts['observation']['ocr_lines'] ?? []);
            if ($localApplied !== null) { $meta['outcome_evidence'] = $localApplied; }
            $meta['game_outcome'] = $outcomeName;
            $meta['action_type'] = $candidate['action_type'];
            $meta['expected'] = $candidate['expected'];
            $meta['meaning'] = $candidate['meaning'];
            $meta['reason'] = $candidate['reason'];
            if ($invalid !== null) { $meta['outcome_evidence'] = $invalid; }
            $meta['outcome_confidence'] = $outcome?->confidence;
            // Preserve the raw answer even when confidence is below the acceptance gate.
            $rawOutcome = $verification?->answers['outcome'] ?? null;
            if ($rawOutcome instanceof \Pig\Ai\ClassifierChoiceAnswer) {
                $meta['classifier_outcome'] = $rawOutcome->choice;
                $meta['classifier_outcome_confidence'] = $rawOutcome->confidence;
            }
            if ($unchanged !== null) { $meta['outcome_evidence'] = $unchanged; }
            if ($verification?->errorMessage !== null) { $meta['verification_error'] = $verification->errorMessage; }
            $meta['needs_inspection'] = !in_array($outcomeName, ['applied', 'observed'], true);
            $meta['needs_main_model_review'] = $outcomeName === 'observed';
            $meta['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
            if ($outcomeName !== 'applied') {
                $meta['next'] = match ($outcomeName) {
                    'observed' => 'Review the returned current board against the expected outcome, then continue from it. Do not request an identical observation or assume failure.',
                    'transition' => 'Wait for the stable board; do not repeat the move.',
                    default => 'Inspect the returned current board and legal target; do not repeat the same coordinates blindly.',
                };
            }
            // The main model needs the resulting board for its next move even when a local
            // check succeeded. Never hide a changed actionable board behind a success label.
            $showImage = $policy === 'always' || ($policy === 'auto' && !(($localApplied !== null) && in_array($postInteraction['phase'] ?? null, GameDecision::WAITING_PHASES, true)));
            if (!$showImage && $outcomeName === 'observed') {
                $meta['next'] = 'Review the saved after_image_path before another move; image="auto" returns it directly.';
                $meta['after_image_path'] = $afterPath;
            }
            if (!$showImage && isset($executionFacts['observation'])) {
                unset($executionFacts['observation']['image_path']);
                $executionFacts['observation']['image_attached'] = false;
            }
            $meta['execution'] = $executionFacts;
            $meta['diagnosis'] = GameDecision::diagnose($outcomeName, $executionFacts, $expectedSteps, $verification?->errorMessage);
            if (($executionFacts['attack_resolution']['matched'] ?? null) === false) {
                $meta['diagnosis'] = ['category'=>'attack_picker_unconfirmed','reason'=>'The exact attack label was not uniquely visible on the current picker, or the game no longer permits the attack. No second tap was sent.'];
                $meta['next'] = 'Review the returned picker/board; do not tap stale attack coordinates.';
            }
            $drag = GameDecision::firstDrag($candidate['steps']);
            if ($drag !== null && GameDecision::wrongCardEvidence($candidate['action_type'], $invalid)) {
                $this->cardRetryGuards[$screen] = ['drag'=>$drag,'viewport'=>$facts['viewport'],'phase'=>$knownChoicePhase['phase']??null,'time'=>microtime(true)];
                $meta['diagnosis'] = ['category'=>'wrong_card_selection','reason'=>'The Basic placement produced a Supporter/evolution rejection. Inspect the intended hand card with a visual tap before another nearby drag.'];
                $meta['next'] = 'Use a visual tap to inspect/select the intended card or take a different confirmed legal action. Do not shift the drag origin blindly.';
            } else {
                unset($this->cardRetryGuards[$screen]);
            }
            $timings['total_ms'] = (int) round((microtime(true) - $started) * 1000);
            $meta['timings'] = $timings;
            $trace = ['mode'=>$mode,'verification_mode'=>$verificationMode,'post_interaction'=>$postInteraction,'action_type'=>$candidate['action_type'],'meaning'=>$candidate['meaning'],'reason'=>$candidate['reason'],'expected'=>$candidate['expected'],
                'before_image_path'=>$beforePath,'after_image_path'=>$afterPath,'before_interaction'=>$beforeInteraction,'outcome'=>$outcomeName,
                'outcome_confidence'=>$meta['outcome_confidence'],'classifier_outcome'=>$meta['classifier_outcome']??null,
                'classifier_outcome_confidence'=>$meta['classifier_outcome_confidence']??null,'outcome_evidence'=>$meta['outcome_evidence']??null,
                'verification_error'=>$meta['verification_error']??null,'diagnosis'=>$meta['diagnosis'],'timings'=>$timings,
                'steps'=>$candidate['steps'],'reported_state'=>$state,'input_results'=>$executionFacts['results']??[]];
            return new AgentToolResult([new TextContent(self::json($meta)), ...($showImage ? $afterImages : [])], details: ['game_trace'=>$trace], usage: $usage);
        }
        if (($params['text'] ?? true) === true) { $facts = $this->timedGameOcr($facts, $timings); }
        if ($constraintError !== null) { $meta['input_sent'] = false; }
        $timings['total_ms'] = (int) round((microtime(true) - $started) * 1000);
        $meta['timings'] = $timings;
        $meta['interaction_hint'] = GameState::interactionFromText($facts['ocr_lines'] ?? []);
        $meta['remaining_seconds'] = GameState::remainingSeconds($facts['ocr_lines'] ?? []);
        if ($decisionMode && !isset($meta['diagnosis']) && $needsInspection) { $meta['diagnosis'] = ['category'=>'decision_uncertain','reason'=>'No confident compatible candidate was approved; no game input sent.']; }
        $visualPlanning = !$decisionMode && in_array($choice, GameDecision::ACTIONABLE_PHASES, true);
        $imagePolicy = $policy === 'always' || ($policy === 'auto' && ($needsInspection || $visualPlanning)) ? 'always' : 'never';
        $this->rememberGamePhase($screen, $meta + $facts);
        $shown = $this->observationResult($device, $meta + $facts, $images, 'ocr', $imagePolicy);
        return new AgentToolResult($shown->content, details: ['game_trace'=>['mode'=>$mode,'before_image_path'=>$facts['image_path']??null,'phase'=>$meta['phase']??$meta['observed_phase']??null,'choice'=>$meta['choice']??null,'diagnosis'=>$meta['diagnosis']??null,'timings'=>$timings]], usage: $usage);
    }

    /** Open an already chosen attack and resolve the exact visible label without another model turn. */
    private function executeGameCandidate(string $id, array $candidate, string $screen, string $resolution, ExtensionContext $ctx): AgentToolResult
    {
        $params = ['screen'=>$screen,'steps'=>$candidate['steps'],'observe'=>'ocr','image'=>'always','resolution'=>$resolution];
        $first = $this->batch($id, $params, true);
        if ($candidate['attack_label'] === null) { return $first; }
        $facts = self::facts($first);
        $obs = $facts['observation'] ?? [];
        $phase = GameDecision::phaseFromText($obs['ocr_lines'] ?? []);
        $target = GameDecision::attackTarget($obs['ocr_lines'] ?? [], $candidate['attack_label']);
        if (($facts['completed'] ?? 0) !== 1 || ($obs['app'] ?? null) !== GameDecision::PACKAGE || $target === null
            || ($phase !== null && !in_array($phase['phase'], GameDecision::ACTIONABLE_PHASES, true))
            || ($ctx->signal?->aborted() ?? false) || $ctx->hasPendingMessages()) {
            $facts['attack_resolution'] = ['matched'=>false,'label'=>$candidate['attack_label']];
            return self::result($facts, self::images($first));
        }
        $last = $this->batch($id, ['steps'=>[['op'=>'tap','args'=>$target]]] + $params, true);
        $end = self::facts($last);
        $end['completed'] = ($facts['completed'] ?? 0) + ($end['completed'] ?? 0);
        $end['results'] = [...($facts['results'] ?? []), ...($end['results'] ?? [])];
        $end['observation_elapsed_ms'] = ($facts['observation_elapsed_ms'] ?? 0) + ($end['observation_elapsed_ms'] ?? 0);
        $end['attack_resolution'] = ['matched'=>true,'label'=>$candidate['attack_label'],'target'=>$target,'picker_image_path'=>$obs['image_path']??null];
        return self::result($end, self::images($last));
    }

    /** Capture and OCR once, then classify only the requested structured board facts. */
    private function gameState(string $id, array $params, ExtensionContext $ctx, array $device, ?\Pig\Ai\ClassifierModel $model, string $screen, string $resolution, string $policy): AgentToolResult
    {
        $started = microtime(true);
        $shot = $this->observe($id, ['mode'=>'screenshot','screen'=>$screen,'resolution'=>$resolution]);
        $captureMs = (int) round((microtime(true) - $started) * 1000);
        $facts = self::facts($shot);
        $images = self::images($shot);
        if (($facts['app'] ?? null) !== GameDecision::PACKAGE || $images === []) { throw new RuntimeException('The selected screen does not currently show Pokémon TCG Pocket.'); }
        $t = microtime(true);
        $facts = $this->gameOcr($facts);
        $ocrMs = (int) round((microtime(true) - $t) * 1000);
        $known = GameState::interactionFromText($facts['ocr_lines'] ?? []);
        $detail = ($params['detail'] ?? false) === true;
        $result = null; $decisionMs = 0; $usage = new Usage();
        if ($model !== null && $detail) {
            $t = microtime(true);
            $result = GameState::inspect($ctx->modelRegistry, $model, $images, $known, $detail, $ctx->signal);
            $decisionMs = (int) round((microtime(true) - $t) * 1000);
            if ($result?->usage !== null) { $usage = $usage->plus($result->usage); }
        }
        $state = GameState::summarize($facts, $known, $result);
        $meta = ['mode'=>'state', 'needs_inspection'=>($state['phase'] ?? 'inspect') === 'inspect', 'model'=>$model === null ? null : $model->provider . '/' . $model->id,
            'timings'=>['capture_ms'=>$captureMs,'ocr_ms'=>$ocrMs,'decision_ms'=>$decisionMs,'total_ms'=>(int)round((microtime(true)-$started)*1000)]] + $state;
        if ($result?->errorMessage !== null) { $meta['classifier_error'] = $result->errorMessage; }
        $this->rememberGamePhase($screen, $meta + $facts);
        $show = $policy === 'always' || ($policy === 'auto' && ($meta['needs_inspection'] || in_array($meta['phase'], GameDecision::ACTIONABLE_PHASES, true)));
        $shown = $this->observationResult($device, $meta + $facts, $images, 'ocr', $show ? 'always' : 'never');
        return new AgentToolResult($shown->content, details: ['game_trace'=>['mode'=>'state','before_image_path'=>$facts['image_path']??null,'timings'=>$meta['timings'],'phase'=>$meta['phase'],'interaction'=>$meta['interaction']]], usage: $usage);
    }

    private function timedGameOcr(array $facts, array &$timings): array
    {
        $t = microtime(true);
        $facts = $this->gameOcr($facts);
        $timings['ocr_ms'] += (int) round((microtime(true) - $t) * 1000);
        return $facts;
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
