<?php

declare(strict_types=1);

namespace PigMobileUse\Screen;

use Pig\Tui\Process;
use RuntimeException;

/**
 * Text on a screenshot, read by Apple's Vision framework through `osascript -l JavaScript`
 * (`resources/vision-ocr.js`): nothing to install, Chinese and English, macOS only.
 *
 * Elsewhere there is no OCR: `available()` says so and the caller sends the screenshot to the
 * model instead, saying why.
 */
final class VisionOcr
{
    private const string OSASCRIPT = '/usr/bin/osascript';

    public static function available(): bool
    {
        return PHP_OS_FAMILY === 'Darwin' && is_executable(self::OSASCRIPT);
    }

    /**
     * The lines of text on an image, in its own pixels.
     *
     * @return list<array{text: string, confidence: float, rect: array{int, int, int, int}}> rect is
     *         x, y, width, height from the top left — the coordinates `android_tap` takes for that screenshot
     */
    public static function recognize(string $imagePath, int $width, int $height): array
    {
        if (!self::available()) {
            throw new RuntimeException('Vision OCR runs on macOS only.');
        }

        [$exit, $stdout, $stderr] = Process::run(
            [self::OSASCRIPT, '-l', 'JavaScript', dirname(__DIR__, 2) . '/resources/vision-ocr.js', $imagePath],
            timeout: 20.0,
        );

        if ($exit !== 0) {
            throw new RuntimeException("Vision OCR failed (exit {$exit}): " . trim($stderr));
        }

        $decoded = json_decode(trim($stdout), true);

        if (!is_array($decoded)) {
            throw new RuntimeException('Vision OCR did not return JSON: ' . mb_substr(trim($stdout), 0, 200));
        }

        return self::toLines($decoded, $width, $height);
    }

    /**
     * Vision's observations to lines: its boxes are fractions of the image with the origin at the
     * bottom left; these are pixels from the top left.
     *
     * @param array<mixed> $observations each {text, confidence, x, y, w, h}
     * @return list<array{text: string, confidence: float, rect: array{int, int, int, int}}>
     */
    public static function toLines(array $observations, int $width, int $height): array
    {
        $lines = [];

        foreach ($observations as $o) {
            if (!is_array($o) || !is_string($o['text'] ?? null) || trim($o['text']) === '') {
                continue;
            }

            if (!isset($o['x'], $o['y'], $o['w'], $o['h']) || !is_numeric($o['x']) || !is_numeric($o['y']) || !is_numeric($o['w']) || !is_numeric($o['h'])) { continue; }
            $x = (float) $o['x']; $y = (float) $o['y']; $w = (float) $o['w']; $h = (float) $o['h'];
            if (!is_finite($x) || !is_finite($y) || !is_finite($w) || !is_finite($h) || $w <= 0 || $h <= 0) { continue; }
            $left = max(0, (int) round($x * $width));
            $top = max(0, (int) round((1.0 - $y - $h) * $height));
            $right = min($width, (int) round(($x + $w) * $width));
            $bottom = min($height, (int) round((1.0 - $y) * $height));
            if ($right <= $left || $bottom <= $top) { continue; }
            $lines[] = [
                'text' => trim($o['text']),
                'confidence' => round((float) ($o['confidence'] ?? 0), 2),
                'rect' => [$left, $top, $right - $left, $bottom - $top],
            ];
        }

        return $lines;
    }
}
