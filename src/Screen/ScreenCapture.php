<?php

declare(strict_types=1);

namespace PigMobileUse\Screen;

use Pig\CodingAgent\Config;
use Pig\Tui\Process;
use RuntimeException;

/**
 * Mobile screenshot processor: bounded resolution, JPEG compression, and exact point-to-pixel scaling.
 * 100% pure PHP without external language wrappers.
 */
final class ScreenCapture
{
    public const int MAX_SHORT_SIDE = 768;
    public const int MAX_LONG_SIDE = 1568;
    public const int JPEG_QUALITY = 80;

    /**
     * Where screenshots go: the extension's `artifactsDirectory()`, which in an incognito session is a
     * scratch directory removed with the session instead of `~/.pig/agent/artifacts`.
     *
     * @var (\Closure(): string)|null
     */
    private static ?\Closure $directory = null;

    /** @param \Closure(): string $directory asked on every screenshot, so `/incognito` takes effect at once */
    public static function useDirectory(\Closure $directory): void
    {
        self::$directory = $directory;
    }

    private static function directory(): string
    {
        $directory = self::$directory !== null ? (self::$directory)() : Config::home() . '/artifacts';
        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }

        return $directory;
    }

    /**
     * Parse PNG width and height from the IHDR chunk.
     *
     * @return array{width: int, height: int}|null
     */
    public static function pngDimensions(string $bytes): ?array
    {
        if (strlen($bytes) < 24 || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        if (substr($bytes, 12, 4) !== 'IHDR') {
            return null;
        }

        $parsed = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
        if ($parsed === false || !isset($parsed['width'], $parsed['height'])) {
            return null;
        }

        $w = (int) $parsed['width'];
        $h = (int) $parsed['height'];

        if ($w <= 0 || $h <= 0 || $w > 20000 || $h > 20000) {
            return null;
        }

        return ['width' => $w, 'height' => $h];
    }

    /**
     * Compute target bounds maintaining aspect ratio.
     *
     * @return array{width: int, height: int, scale: float}
     */
    public static function fitDimensions(
        int $width,
        int $height,
        int $maxShort = self::MAX_SHORT_SIDE,
        int $maxLong = self::MAX_LONG_SIDE
    ): array {
        if (min($width, $height, $maxShort, $maxLong) <= 0) {
            throw new RuntimeException('Screen dimensions must be positive.');
        }
        $short = min($width, $height);
        $long = max($width, $height);

        $scale = min(1.0, $maxShort / (float) $short, $maxLong / (float) $long);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        return [
            'width' => $targetWidth,
            'height' => $targetHeight,
            'scale' => $scale,
        ];
    }

    /**
     * The coordinates a screenshot of a screen this size is in, without taking one: its viewport
     * and the pixel-to-point ratio, computed as process() computes them.
     *
     * @return array{viewport: array{width: int, height: int}, pixel_to_point: array{float, float}}
     */
    public static function spaceFor(int $width, int $height, string $resolution = Resolution::DETAIL): array
    {
        $fitted = self::fitDimensions($width, $height, ...Resolution::bounds($resolution));

        return [
            'viewport' => ['width' => $fitted['width'], 'height' => $fitted['height']],
            'pixel_to_point' => [round($width / (float) $fitted['width'], 4), round($height / (float) $fitted['height'], 4)],
        ];
    }

    /**
     * Generate standard artifact output file paths.
     *
     * @return array{base: string, jpg: string, png: string}
     */
    public static function createArtifactPath(): array
    {
        $artifactsDir = self::directory();

        $timestamp = gmdate('Ymd\THis\Z');
        $hash = bin2hex(random_bytes(4));
        $baseName = "{$artifactsDir}/mobile-{$timestamp}-{$hash}";

        return [
            'base' => $baseName,
            'jpg' => "{$baseName}.jpg",
            'png' => "{$baseName}.png",
        ];
    }

    private static function jpegMatches(string $path, int $width, int $height): bool
    {
        $size = is_file($path) ? @getimagesize($path) : false;
        return $size !== false && $size[0] === $width && $size[1] === $height && ($size[2] ?? null) === IMAGETYPE_JPEG;
    }

    /**
     * Process raw screencap bytes into an optimized JPEG with exact coordinate ratios.
     *
     * @return array{
     *     path: string,
     *     mimeType: string,
     *     width: int,
     *     height: int,
     *     raw_width: int,
     *     raw_height: int,
     *     pixel_to_point: array{float, float},
     *     data: string
     * }
     */
    public static function process(string $rawPng, string $resolution = Resolution::DETAIL): array
    {
        $dims = self::pngDimensions($rawPng);
        if ($dims === null || !str_ends_with($rawPng, "\x00\x00\x00\x00IEND\xae\x42\x60\x82")) {
            throw new RuntimeException('Invalid or incomplete PNG screenshot stream received from the device.');
        }

        $rawW = $dims['width'];
        $rawH = $dims['height'];
        $fitted = self::fitDimensions($rawW, $rawH, ...Resolution::bounds($resolution));
        $targetW = $fitted['width'];
        $targetH = $fitted['height'];

        $paths = self::createArtifactPath();
        $pngPath = $paths['png'];
        $jpgPath = $paths['jpg'];

        if (file_put_contents($pngPath, $rawPng) !== strlen($rawPng)) {
            throw new RuntimeException('Could not save the complete screenshot.');
        }

        // Calculate coordinate conversion: [real_x / target_x, real_y / target_y]
        $pixelToPoint = [
            round($rawW / (float) $targetW, 4),
            round($rawH / (float) $targetH, 4),
        ];

        // 1. Try macOS native sips
        if (PHP_OS_FAMILY === 'Darwin' && file_exists('/usr/bin/sips') && is_executable('/usr/bin/sips')) {
            $cmd = [
                '/usr/bin/sips',
                '-s', 'format', 'jpeg',
                '-s', 'formatOptions', (string) self::JPEG_QUALITY,
                '-z', (string) $targetH, (string) $targetW,
                $pngPath,
                '--out', $jpgPath,
            ];
            [$exit] = Process::run($cmd, timeout: 8.0);
            if ($exit === 0 && self::jpegMatches($jpgPath, $targetW, $targetH)) {
                // Remove temporary original PNG to save disk
                unlink($pngPath);
                $jpgData = (string) file_get_contents($jpgPath);
                return [
                    'path' => $jpgPath,
                    'mimeType' => 'image/jpeg',
                    'width' => $targetW,
                    'height' => $targetH,
                    'raw_width' => $rawW,
                    'raw_height' => $rawH,
                    'pixel_to_point' => $pixelToPoint,
                    'data' => $jpgData,
                ];
            }
        }

        if (is_file($jpgPath)) { unlink($jpgPath); }
        // 2. Try PHP GD extension if available
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            set_error_handler(static fn (): bool => true);
            try {
                $src = imagecreatefromstring($rawPng);
                if ($src !== false) {
                    $dst = imagecreatetruecolor($targetW, $targetH);
                    if ($dst !== false) {
                        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $rawW, $rawH);
                        imagejpeg($dst, $jpgPath, self::JPEG_QUALITY);
                        imagedestroy($dst);
                        imagedestroy($src);
                        if (self::jpegMatches($jpgPath, $targetW, $targetH)) {
                            unlink($pngPath);
                            $jpgData = (string) file_get_contents($jpgPath);
                            return [
                                'path' => $jpgPath,
                                'mimeType' => 'image/jpeg',
                                'width' => $targetW,
                                'height' => $targetH,
                                'raw_width' => $rawW,
                                'raw_height' => $rawH,
                                'pixel_to_point' => $pixelToPoint,
                                'data' => $jpgData,
                            ];
                        }
                    }
                }
            } finally {
                restore_error_handler();
            }
        }

        if (is_file($jpgPath)) { unlink($jpgPath); }
        // Fallback: return raw PNG
        return [
            'path' => $pngPath,
            'mimeType' => 'image/png',
            'width' => $rawW,
            'height' => $rawH,
            'raw_width' => $rawW,
            'raw_height' => $rawH,
            'pixel_to_point' => [1.0, 1.0],
            'data' => $rawPng,
        ];
    }
}
