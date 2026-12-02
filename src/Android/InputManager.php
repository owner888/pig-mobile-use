<?php

declare(strict_types=1);

namespace PigMobileUse\Android;

use RuntimeException;

/**
 * Android touch, gesture, hardware buttons and Unicode typing manager.
 * 100% pure PHP using native ADB commands.
 */
final class InputManager
{
    public const array BUTTON_KEYCODES = [
        'home' => 3,
        'back' => 4,
        'menu' => 82,
        'power' => 26,
        'volumeup' => 24,
        'volumedown' => 25,
        'enter' => 66,
        'app_switch' => 187,
        'recent' => 187,
    ];

    /** Coordinates are valid only inside the last observed viewport. */
    public static function assertPointInViewport(float $x, float $y, array $viewport): void
    {
        if (!is_finite($x) || !is_finite($y) || $x < 0 || $y < 0 || $x >= ($viewport['width'] ?? 0) || $y >= ($viewport['height'] ?? 0)) {
            throw new RuntimeException('Coordinates are outside the observed Android display. Observe again before acting.');
        }
    }

    /**
     * Tap coordinate with automatic resolution conversion.
     *
     * @param array{float, float} $pixelToPoint
     * @return array{real_x: int, real_y: int}
     */
    public static function tap(
        AdbClient $adb,
        float $x,
        float $y,
        array $pixelToPoint = [1.0, 1.0],
        ?string $serial = null,
        ?int $display = null
    ): array {
        $scaleX = $pixelToPoint[0] ?? 1.0;
        $scaleY = $pixelToPoint[1] ?? 1.0;

        $realX = max(0, (int) round($x * $scaleX));
        $realY = max(0, (int) round($y * $scaleY));

        self::checkedShell($adb, self::input($display) . " tap {$realX} {$realY}", $serial);

        return ['real_x' => $realX, 'real_y' => $realY];
    }

    /**
     * Drag/swipe from (x1, y1) to (x2, y2).
     *
     * @param array{float, float} $pixelToPoint
     * @return array{from_x: int, from_y: int, to_x: int, to_y: int, duration_ms: int}
     */
    public static function swipe(
        AdbClient $adb,
        float $fromX,
        float $fromY,
        float $toX,
        float $toY,
        int $durationMs = 300,
        array $pixelToPoint = [1.0, 1.0],
        ?string $serial = null,
        ?int $display = null
    ): array {
        $scaleX = $pixelToPoint[0] ?? 1.0;
        $scaleY = $pixelToPoint[1] ?? 1.0;

        $x1 = max(0, (int) round($fromX * $scaleX));
        $y1 = max(0, (int) round($fromY * $scaleY));
        $x2 = max(0, (int) round($toX * $scaleX));
        $y2 = max(0, (int) round($toY * $scaleY));
        $duration = max(50, $durationMs);

        self::checkedShell($adb, self::input($display) . " swipe {$x1} {$y1} {$x2} {$y2} {$duration}", $serial);

        return [
            'from_x' => $x1,
            'from_y' => $y1,
            'to_x' => $x2,
            'to_y' => $y2,
            'duration_ms' => $duration,
        ];
    }

    /**
     * Swipe in a cardinal direction relative to the screen size.
     *
     * @param array{width: int, height: int} $screenSize
     * @return array{direction: string, from_x: int, from_y: int, to_x: int, to_y: int}
     */
    public static function swipeDirection(
        AdbClient $adb,
        string $direction,
        array $screenSize,
        int $durationMs = 300,
        ?string $serial = null,
        ?int $display = null
    ): array {
        $w = $screenSize['width'];
        $h = $screenSize['height'];
        $midX = (int) round($w / 2.0);
        $midY = (int) round($h / 2.0);
        $distX = (int) round($w * 0.35);
        $distY = (int) round($h * 0.35);

        [$fromX, $fromY, $toX, $toY] = match (strtolower($direction)) {
            'up' => [$midX, $midY + $distY, $midX, $midY - $distY],
            'down' => [$midX, $midY - $distY, $midX, $midY + $distY],
            'left' => [$midX + $distX, $midY, $midX - $distX, $midY],
            'right' => [$midX - $distX, $midY, $midX + $distX, $midY],
            default => throw new RuntimeException("Invalid swipe direction '{$direction}'. Use up, down, left, or right."),
        };

        self::swipe($adb, (float) $fromX, (float) $fromY, (float) $toX, (float) $toY, $durationMs, [1.0, 1.0], $serial, $display);

        return [
            'direction' => $direction,
            'from_x' => $fromX,
            'from_y' => $fromY,
            'to_x' => $toX,
            'to_y' => $toY,
        ];
    }

    /**
     * Types text into the focused field.
     *
     * Prefer the helper's insertion and readback for both ASCII and Unicode. Where the helper
     * is unavailable, ASCII can still use key events. Clipboard fallback is main-screen only;
     * it must not overwrite the user's clipboard for a background field that cannot read it.
     *
     * @return array{method: string, verified: bool|null, field?: string, text?: string, note?: string}
     */
    public static function typeText(AdbClient $adb, string $text, ?string $serial = null, ?int $display = null, ?Helper $helper = null): array
    {
        if ($text === '') {
            return ['method' => 'none', 'verified' => true];
        }

        $why = 'the helper is not available';
        if ($helper !== null) {
            try {
                $reply = $helper->type($serial, $display ?? Helper::MAIN_DISPLAY, $text);
                if ($reply['typed'] ?? false) {
                    $result = ['method' => 'set_text', 'verified' => $reply['verified'] ?? null];
                    foreach (['field', 'text'] as $key) {
                        if (isset($reply[$key])) {
                            $result[$key] = $reply[$key];
                        }
                    }
                    if ($result['verified'] === false) {
                        $result['note'] = 'The field took the text but does not show it: the app may have changed or limited it. Look before going on.';
                    }

                    return $result;
                }
                $why = (string) ($reply['reason'] ?? 'the field did not take it');
                if ($why === 'secure_field') {
                    return ['method' => 'none', 'verified' => false, 'note' => 'A secure input field needs the person to enter the text themselves.'];
                }
            } catch (\Throwable $e) {
                // A known unsupported OS is a preflight failure, not an uncertain input attempt.
                if (str_starts_with($e->getMessage(), 'The background screen needs Android 12')) {
                    $why = $e->getMessage();
                } else {
                    return ['method' => 'set_text', 'verified' => false, 'note' => 'Could not confirm helper input; inspect the field before retrying. ' . $e->getMessage()];
                }
            }
        }

        if (preg_match('/^[a-zA-Z0-9._\-]+$/', $text) === 1) {
            self::checkedShell($adb, self::input($display) . " text '" . addcslashes($text, "'\\") . "'", $serial);
            return ['method' => 'keys', 'verified' => null];
        }
        if ($display !== null && $display !== Helper::MAIN_DISPLAY) {
            return ['method' => 'none', 'verified' => false, 'note' => "Background input unavailable ({$why}); clipboard was not changed. Observe the field before continuing."];
        }
        // Last resort on the main screen: the clipboard, and a paste.
        self::checkedShell($adb, 'cmd clipboard set text ' . escapeshellarg($text), $serial);
        self::checkedShell($adb, self::input($display) . ' keyevent 279', $serial);

        return [
            'method' => 'paste',
            'verified' => false,
            'note' => "Pasted, unchecked ({$why}). Inspect the field with mobile_tree before continuing.",
        ];
    }

    /**
     * Press a hardware or navigation button.
     */
    public static function pressButton(AdbClient $adb, string $button, ?string $serial = null, ?int $display = null): void
    {
        $normalized = strtolower(trim($button));
        $keycode = self::BUTTON_KEYCODES[$normalized] ?? null;

        if ($keycode === null) {
            $known = implode(', ', array_keys(self::BUTTON_KEYCODES));
            throw new RuntimeException("Unknown button '{$button}'. Available buttons: {$known}");
        }

        self::checkedShell($adb, self::input($display) . " keyevent {$keycode}", $serial);
    }

    private static function checkedShell(AdbClient $adb, string $command, ?string $serial): void
    {
        $result = $adb->executeShell($command, $serial);
        if ($result['exit'] !== 0) {
            throw new RuntimeException('ADB input failed; inspect before retrying. ' . trim($result['stderr']));
        }
    }

    /**
     * Execute known steps sequentially; stop on a failed or unverified step.
     *
     * @param list<array{op: string, args?: array<string, mixed>}> $steps
     * @param array{float, float} $pixelToPoint
     * @return array{completed: int, results: list<array<string, mixed>>}
     */
    /** `input`, or `input -d N` for a display other than the main screen. */
    public static function input(?int $display): string
    {
        return $display === null ? 'input' : "input -d {$display}";
    }

    public static function batch(
        AdbClient $adb,
        array $steps,
        array $pixelToPoint = [1.0, 1.0],
        ?string $serial = null,
        ?int $display = null,
        ?Helper $helper = null
    ): array {
        $results = [];
        $completed = 0;

        foreach ($steps as $index => $step) {
            if (!is_array($step) || !is_string($step['op'] ?? null) || !is_array($step['args'] ?? [])) {
                return ['completed' => $completed, 'results' => $results, 'stopped_at' => $index, 'error' => 'Invalid batch step.'];
            }
            $op = $step['op'];
            $args = $step['args'] ?? [];
            try {
                switch ($op) {
                case 'tap':
                    if (!isset($args['x'], $args['y']) || !is_numeric($args['x']) || !is_numeric($args['y']) || $args['x'] < 0 || $args['y'] < 0) {
                        throw new RuntimeException('Tap requires explicit nonnegative coordinates.');
                    }
                    $x = (float) $args['x'];
                    $y = (float) $args['y'];
                    $res = self::tap($adb, $x, $y, $pixelToPoint, $serial, display: $display);
                    $results[] = ['op' => 'tap', 'ok' => true, 'tapped' => $res];
                    break;

                case 'swipe':
                    if (isset($args['from_x'], $args['from_y'], $args['to_x'], $args['to_y'])) {
                        $res = self::swipe(
                            $adb,
                            (float) $args['from_x'],
                            (float) $args['from_y'],
                            (float) $args['to_x'],
                            (float) $args['to_y'],
                            (int) ($args['duration_ms'] ?? 300),
                            $pixelToPoint,
                            $serial,
                            $display
                        );
                        $results[] = ['op' => 'swipe', 'ok' => true, 'gesture' => $res];
                    } elseif (!empty($args['direction'])) {
                        $screen = $adb->displaySize($display ?? Helper::MAIN_DISPLAY, $serial) ?? throw new RuntimeException('Could not read selected display dimensions.');
                        $res = self::swipeDirection($adb, (string) $args['direction'], $screen, (int) ($args['duration_ms'] ?? 300), $serial, $display);
                        $results[] = ['op' => 'swipe', 'ok' => true, 'gesture' => $res];
                    } else {
                        throw new RuntimeException('Swipe requires a direction or four coordinates.');
                    }
                    break;

                case 'type_text':
                    if (!is_string($args['text'] ?? null)) { throw new RuntimeException('Text is required.'); }
                    $text = $args['text'];
                    $typed = self::typeText($adb, $text, $serial, $display, $helper);
                    if (($typed['verified'] ?? null) !== true) {
                        return ['completed' => $completed, 'results' => $results, 'stopped_at' => $index, 'error' => 'Input was not verified; inspect before continuing.', 'failed_step' => $typed];
                    }
                    $results[] = ['op' => 'type_text', 'ok' => true, 'length' => mb_strlen($text)] + $typed;
                    break;

                case 'press_button':
                    $btn = (string) ($args['name'] ?? throw new RuntimeException('Button name is required.'));
                    self::pressButton($adb, $btn, $serial, $display);
                    $results[] = ['op' => 'press_button', 'ok' => true, 'button' => $btn];
                    break;

                case 'wait':
                    $sec = max(0.1, min(10.0, (float) ($args['seconds'] ?? 1.0)));
                    usleep((int) round($sec * 1000000));
                    $results[] = ['op' => 'wait', 'ok' => true, 'seconds' => $sec];
                    break;

                default:
                    throw new RuntimeException("Unsupported batch operation '{$op}'.");
                }
            } catch (RuntimeException $error) {
                return ['completed' => $completed, 'results' => $results, 'stopped_at' => $index, 'error' => $error->getMessage()];
            }
            $completed++;
        }

        return ['completed' => $completed, 'results' => $results];
    }
}
