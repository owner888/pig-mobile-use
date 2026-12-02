<?php

declare(strict_types=1);

namespace PigMobileUse\Android;

/**
 * Android Accessibility XML tree parser.
 * Compresses raw hierarchy XML (often 200KB+) into a lightweight, token-saving compact JSON tree.
 * 100% pure PHP without external dependencies.
 */
final class TreeParser
{
    /**
     * Parse raw uiautomator XML string into compact nodes.
     *
     * @param array{float, float} $pixelToPoint
     * @return list<array{
     *     type: string,
     *     tap: array{int, int},
     *     text?: string,
     *     desc?: string,
     *     id?: string,
     *     clickable?: bool,
     *     rect: array{int, int, int, int}
     * }>
     *
     * @param int|null $total set to how many useful nodes the tree has, those past $maxNodes included
     */
    public static function parse(string $xmlContent, array $pixelToPoint = [1.0, 1.0], int $maxNodes = 60, ?int &$total = null, ?array &$evidence = null, ?array $viewport = null): array
    {
        $total = 0;
        if ($evidence !== null) { $evidence = []; }

        if (trim($xmlContent) === '') {
            return [];
        }

        set_error_handler(static fn (): bool => true);
        try {
            $xml = simplexml_load_string($xmlContent, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            restore_error_handler();
        }

        if ($xml === false) {
            return [];
        }

        $nodes = [];
        $scaleX = $pixelToPoint[0] > 0 ? (1.0 / $pixelToPoint[0]) : 1.0;
        $scaleY = $pixelToPoint[1] > 0 ? (1.0 / $pixelToPoint[1]) : 1.0;

        self::walk($xml, $nodes, $scaleX, $scaleY, $maxNodes, $total, $evidence, $viewport);

        return $nodes;
    }

    /**
     * Recursively walk XML nodes and extract meaningful interactive or textual elements.
     *
     * Every useful node is counted in $total; only the first $maxNodes are kept. The walk goes on
     * past the limit to count the rest, so the caller can say how many were left out.
     *
     * @param list<array<string, mixed>> $nodes
     */
    private static function walk(
        \SimpleXMLElement $element,
        array &$nodes,
        float $scaleX,
        float $scaleY,
        int $maxNodes,
        int &$total,
        ?array &$evidence,
        ?array $viewport
    ): void {

        $attrs = $element->attributes();
        if ($attrs !== null && isset($attrs['bounds'])) {
            $boundsStr = (string) $attrs['bounds'];
            $rect = self::parseBounds($boundsStr, $scaleX, $scaleY);
            if ($rect !== null && $viewport !== null) {
                $rect[2] = max(0, min($rect[2], $viewport['width'] - $rect[0]));
                $rect[3] = max(0, min($rect[3], $viewport['height'] - $rect[1]));
            }
            $secure = (string) ($attrs['password'] ?? 'false') === 'true';
            $text = $secure ? '' : trim((string) ($attrs['text'] ?? ''));
            $desc = $secure ? '' : trim((string) ($attrs['content-desc'] ?? ''));
            $resId = trim((string) ($attrs['resource-id'] ?? ''));
            $class = (string) ($attrs['class'] ?? '');
            $clickable = ((string) ($attrs['clickable'] ?? 'false')) === 'true';
            $visible = (string) ($attrs['visible-to-user'] ?? 'true') !== 'false';
            $type = $class !== '' ? basename(str_replace('.', '/', $class)) : 'View';
            $hasArea = $rect !== null && $rect[2] > 0 && $rect[3] > 0;
            if ($evidence !== null && $visible && $hasArea) {
                $evidence[] = ['type' => $type, 'rect' => $rect, 'text' => $text, 'desc' => $desc,
                    'clickable' => $clickable, 'enabled' => (string) ($attrs['enabled'] ?? 'true') !== 'false',
                    'visual' => $type === 'View' && $text === '' && $desc === '' && count($element->children()) === 0];
            }

            // Keep the compact tool result separate from quality-assessment evidence.
            $isInteresting = ($text !== '' || $desc !== '' || $clickable || $secure);

            if ($visible && $hasArea && $isInteresting) {

                // Where to tap it, worked out here: a model left to compute x + w / 2 from the rect
                // guesses instead — and divides the screen by the number of tabs.
                $item = [
                    'type' => $type,
                    'tap' => [$rect[0] + intdiv($rect[2], 2), $rect[1] + intdiv($rect[3], 2)],
                    'rect' => $rect,
                ];

                if ($text !== '') {
                    $item['text'] = mb_substr($text, 0, 80);
                }
                if ($desc !== '') {
                    $item['desc'] = mb_substr($desc, 0, 80);
                }
                if ($resId !== '') {
                    // Shorten resource-id: "com.tencent.mm:id/title" -> "id/title"
                    $shortId = str_contains($resId, ':') ? substr($resId, strpos($resId, ':') + 1) : $resId;
                    $item['id'] = $shortId;
                }
                if ($clickable) {
                    $item['clickable'] = true;
                }
                if ($secure) {
                    $item['secure'] = true;
                }

                $total++;
                if (count($nodes) < $maxNodes) {
                    $nodes[] = $item;
                }
            }
        }

        foreach ($element->children() as $child) {
            self::walk($child, $nodes, $scaleX, $scaleY, $maxNodes, $total, $evidence, $viewport);
        }
    }

    /**
     * Parse bounds string like "[0,120][1080,2400]" into [x, y, width, height].
     *
     * @return array{int, int, int, int}|null
     */
    public static function parseBounds(string $bounds, float $scaleX = 1.0, float $scaleY = 1.0): ?array
    {
        if (preg_match('/\A\[(-?\d+),(-?\d+)\]\[(-?\d+),(-?\d+)\]\z/', $bounds, $m)) {
            $x1 = (int) $m[1];
            $y1 = (int) $m[2];
            $x2 = (int) $m[3];
            $y2 = (int) $m[4];

            $x1 = max(0, $x1);
            $y1 = max(0, $y1);
            $x = (int) round($x1 * $scaleX);
            $y = (int) round($y1 * $scaleY);
            $w = (int) round(($x2 - $x1) * $scaleX);
            $h = (int) round(($y2 - $y1) * $scaleY);

            return [$x, $y, max(0, $w), max(0, $h)];
        }

        return null;
    }
}
