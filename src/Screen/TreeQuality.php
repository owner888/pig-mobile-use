<?php

declare(strict_types=1);

namespace PigMobileUse\Screen;

/**
 * Accessibility evidence is not a picture. Assess both platforms using screen regions and
 * reachable, labelled controls. A sparse dialog can be valid, but still needs an image to locate
 * unlabeled controls. OCR never upgrades a weak accessibility tree to a complete one.
 */
final class TreeQuality
{
    public const string ADEQUATE = 'adequate';
    public const string PARTIAL = 'partial';
    public const string UNUSABLE = 'unusable';

    private const int GRID = 4;
    private const array CONTROLS = ['Button', 'ImageButton', 'Cell', 'Link', 'Switch', 'Toggle', 'Slider', 'TextField', 'EditText', 'SecureTextField', 'SearchField', 'TextView', 'Tab', 'SegmentedControl', 'PickerWheel', 'Stepper', 'MenuItem', 'CheckBox', 'RadioButton', 'Spinner', 'SeekBar'];

    /** @return array{quality: string, reason: ?string} */
    public static function ofNodes(array $nodes, array $viewport): array
    {
        $width = (float) ($viewport['width'] ?? 0);
        $height = (float) ($viewport['height'] ?? 0);
        if ($width <= 0 || $height <= 0) {
            return ['quality' => self::UNUSABLE, 'reason' => 'invalid_viewport'];
        }

        $labels = [];
        $controls = [];
        $surfaces = [];
        foreach ($nodes as $index => $node) {
            $rect = self::clip($node['rect'] ?? [], $width, $height);
            if ($rect === null || ($node['visible'] ?? true) === false) {
                continue;
            }
            $type = (string) ($node['type'] ?? '');
            if (in_array($type, ['Application', 'Window', 'StatusBar', 'Keyboard', 'Key'], true)) {
                continue;
            }
            $hasLabel = TreeText::labels($node) !== [];
            $center = [$rect[0] + $rect[2] / 2, $rect[1] + $rect[3] / 2];
            if ($hasLabel) {
                $labels[$index] = ['center' => $center, 'cell' => self::cell($center, $width, $height)];
            }
            if (($node['enabled'] ?? true) !== false && (($node['clickable'] ?? false) || in_array($type, self::CONTROLS, true))) {
                $controls[$index] = $rect;
            }
            if (($node['visual'] ?? false) || in_array($type, ['SurfaceView', 'TextureView', 'Image', 'ImageView'], true)) {
                $surfaces[$index] = ['rect' => $rect, 'drawn' => in_array($type, ['SurfaceView', 'TextureView'], true)];
            }
        }
        if ($labels === []) {
            return ['quality' => self::UNUSABLE, 'reason' => 'no_accessible_labels'];
        }

        // Count screen-cell centres occupied by visual surfaces with no meaningful inner labels.
        // A single caption naming a large image is not a description of the controls inside it.
        $obscured = [];
        foreach ($surfaces as $index => $surface) {
            $rect = $surface['rect'];
            $covered = [];
            for ($row = 0; $row < self::GRID; $row++) {
                for ($column = 0; $column < self::GRID; $column++) {
                    $point = [($column + 0.5) * $width / self::GRID, ($row + 0.5) * $height / self::GRID];
                    if (self::contains($rect, $point)) {
                        $covered[$row * self::GRID + $column] = true;
                    }
                }
            }
            if ($covered === []) { continue; }
            // Explicit drawing surfaces remain visual even when a few overlays have labels.
            if (!$surface['drawn']) {
                $inside = [];
                foreach ($labels as $other => $label) {
                    if ($other !== $index && self::contains($rect, $label['center'])) {
                        $inside[$label['cell']] = true;
                        if (count($inside) >= 2) { break; }
                    }
                }
                if (count($inside) >= 2) { continue; }
            }
            $obscured += $covered;
        }
        if (count($obscured) >= 10) {
            return ['quality' => self::UNUSABLE, 'reason' => 'visual_surface_dominates'];
        }
        if (count($obscured) >= self::GRID) {
            return ['quality' => self::PARTIAL, 'reason' => 'unrepresented_visual_region'];
        }

        $cells = array_unique(array_column($labels, 'cell'));
        $unlabelled = 0;
        $unlabelledCells = [];
        foreach ($controls as $index => $rect) {
            if (isset($labels[$index])) { continue; }
            $hasChildLabel = false;
            foreach ($labels as $label) {
                if (self::contains($rect, $label['center'])) {
                    $hasChildLabel = true;
                    break;
                }
            }
            if (!$hasChildLabel) {
                $unlabelled++;
                $center = [$rect[0] + $rect[2] / 2, $rect[1] + $rect[3] / 2];
                $unlabelledCells[self::cell($center, $width, $height)] = true;
            }
        }
        // A dense native list often has a few adjacent icon-only controls. Those alone do
        // not justify OCR on every observation. A label-poor screen or a separate area of
        // unresolved controls does require visual evidence.
        $unrepresented = array_diff(array_keys($unlabelledCells), $cells);
        if ($unlabelled > 0 && ($unlabelled >= count($controls) / 2 || count($unrepresented) >= 2)) {
            return ['quality' => self::PARTIAL, 'reason' => 'unlabelled_targets'];
        }

        // Distribution matters more than the count: a toolbar with many labels at one edge
        // cannot describe an otherwise unknown screen. Short modal pages conservatively get an image.
        $rows = array_unique(array_map(static fn (int $cell): int => intdiv($cell, self::GRID), $cells));
        if (count($labels) < 3 || count($cells) < 2 || count($rows) < 2) {
            return ['quality' => self::PARTIAL, 'reason' => 'limited_screen_evidence'];
        }
        return ['quality' => self::ADEQUATE, 'reason' => null];
    }

    private static function clip(array $rect, float $width, float $height): ?array
    {
        if (count($rect) !== 4) { return null; }
        [$x, $y, $w, $h] = $rect;
        $left = max(0, $x);
        $top = max(0, $y);
        $right = min($width, $x + $w);
        $bottom = min($height, $y + $h);
        return $right > $left && $bottom > $top ? [$left, $top, $right - $left, $bottom - $top] : null;
    }

    private static function cell(array $point, float $width, float $height): int
    {
        $column = min(self::GRID - 1, (int) floor($point[0] * self::GRID / $width));
        $row = min(self::GRID - 1, (int) floor($point[1] * self::GRID / $height));
        return $row * self::GRID + $column;
    }

    private static function contains(array $rect, array $point): bool
    {
        return $point[0] >= $rect[0] && $point[0] < $rect[0] + $rect[2] && $point[1] >= $rect[1] && $point[1] < $rect[1] + $rect[3];
    }
}
