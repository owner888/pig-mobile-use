<?php

declare(strict_types=1);

namespace PigMobileUse\Ios;

use PigMobileUse\Screen\TreeQuality as ScreenQuality;
use PigMobileUse\Screen\TreeText;

/** XCUI evidence uses the same assessment and OCR matching as Android. */
final class TreeQuality
{
    public static function ofNodes(array $nodes, array $viewport): array
    {
        return ScreenQuality::ofNodes($nodes, $viewport);
    }

    public static function missingLines(array $lines, array $nodes): array
    {
        return TreeText::missingLines($lines, $nodes);
    }
}
