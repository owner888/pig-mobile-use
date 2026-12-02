<?php

declare(strict_types=1);

namespace PigMobileUse\Screen;

/** Match OCR fragments to accessibility labels only at the corresponding screen location. */
final class TreeText
{
    public static function labels(array $node): array
    {
        $labels = [];
        foreach (['text', 'desc', 'value'] as $field) {
            if (is_string($node[$field] ?? null) && trim($node[$field]) !== '') {
                $labels[] = $node[$field];
            }
        }
        return $labels;
    }

    public static function missingLines(array $lines, array $nodes): array
    {
        $known = [];
        foreach ($nodes as $node) {
            if (!is_array($node) || ($node['visible'] ?? true) === false || !isset($node['rect'])) { continue; }
            foreach (self::labels($node) as $label) {
                $known[] = ['text' => self::normalize($label), 'rect' => $node['rect']];
            }
        }
        $missing = [];
        foreach ($lines as $line) {
            $text = self::normalize((string) ($line['text'] ?? ''));
            // Vision often reports clear isolated digits and short UI labels at confidence 0.5.
            // Keep that measured useful evidence; callers still see confidence for ambiguity.
            if (($line['confidence'] ?? 0) < 0.5 || $text === '' || (mb_strlen($text) === 1 && !preg_match('/^\p{N}$/u', $text))) {
                continue;
            }
            $found = false;
            foreach ($known as $label) {
                // A fragment of a longer accessibility label can already be present. Extra
                // numbers or words in the OCR line are not suppressed: they can be new data.
                if (($label['text'] === $text || (mb_strlen($text) >= 3 && str_contains($label['text'], $text)))
                    && self::sameRegion($line['rect'] ?? [], $label['rect'])) {
                    $found = true;
                    break;
                }
            }
            if (!$found) { $missing[] = $line; }
        }
        return $missing;
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]/u', '', $text));
    }

    private static function sameRegion(array $line, array $label): bool
    {
        if (count($line) !== 4 || count($label) !== 4 || $line[2] <= 0 || $line[3] <= 0) { return false; }
        $w = max(0, min($line[0] + $line[2], $label[0] + $label[2]) - max($line[0], $label[0]));
        $h = max(0, min($line[1] + $line[3], $label[1] + $label[3]) - max($line[1], $label[1]));
        return $w * $h >= ($line[2] * $line[3]) / 2;
    }
}
