<?php

declare(strict_types=1);

namespace PigMobileUse\Android;

use PigMobileUse\Screen\TreeQuality as ScreenQuality;
use PigMobileUse\Screen\TreeText;

/** Android XML adapter for the common screen assessment. */
final class TreeQuality
{
    public const string ADEQUATE = ScreenQuality::ADEQUATE;
    public const string PARTIAL = ScreenQuality::PARTIAL;
    public const string UNUSABLE = ScreenQuality::UNUSABLE;

    public static function ofTree(string $xml, ?array $viewport = null): array
    {
        $evidence = [];
        TreeParser::parse($xml, maxNodes: 0, evidence: $evidence, viewport: $viewport);
        if ($evidence === []) {
            return ['quality' => self::UNUSABLE, 'reason' => 'no_accessibility_nodes'];
        }
        if ($viewport === null) {
            $width = $height = 0;
            foreach ($evidence as $node) {
                [$x, $y, $w, $h] = $node['rect'];
                $width = max($width, $x + $w);
                $height = max($height, $y + $h);
            }
            $viewport = ['width' => $width, 'height' => $height];
        }
        return ScreenQuality::ofNodes($evidence, $viewport);
    }

    public static function missingLines(array $lines, string $xml, array $pixelToPoint = [1.0, 1.0]): array
    {
        $evidence = [];
        TreeParser::parse($xml, $pixelToPoint, 0, evidence: $evidence);
        return TreeText::missingLines($lines, $evidence);
    }
}
