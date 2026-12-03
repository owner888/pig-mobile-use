<?php

declare(strict_types=1);

namespace PigMobileUse\Screen;

use RuntimeException;

/** Resolution caps, never fixed dimensions: preserve the current display's aspect ratio. */
final class Resolution
{
    public const string AUTO = 'auto';
    public const string FAST = 'fast';
    public const string NORMAL = 'normal';
    public const string DETAIL = 'detail';

    public static function parameter(): array
    {
        return ['type' => 'string', 'enum' => [self::AUTO, self::FAST, self::NORMAL, self::DETAIL],
            'description' => 'Screenshot resolution for this observation only: auto (known games normal; other apps detail), fast (480×1080 caps), normal (540×1200), detail (768×1568). Aspect ratio is preserved. Use coordinates only from the latest observation.'];
    }

    public static function validate(string $requested): void
    {
        if (!in_array($requested, [self::AUTO, self::FAST, self::NORMAL, self::DETAIL], true)) {
            throw new RuntimeException('Invalid screenshot resolution. Use auto, fast, normal or detail.');
        }
    }

    public static function resolve(string $requested, ?string $appType): string
    {
        self::validate($requested);
        return $requested === self::AUTO ? ($appType === 'game' ? self::NORMAL : self::DETAIL) : $requested;
    }

    /** @return array{int, int} maximum short and long sides */
    public static function bounds(string $profile): array
    {
        return match ($profile) {
            self::FAST => [480, 1080],
            self::NORMAL => [540, 1200],
            self::DETAIL => [ScreenCapture::MAX_SHORT_SIDE, ScreenCapture::MAX_LONG_SIDE],
            default => throw new RuntimeException('Screenshot resolution must be resolved before capture.'),
        };
    }
}
