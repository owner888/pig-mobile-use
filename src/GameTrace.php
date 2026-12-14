<?php

declare(strict_types=1);

namespace PigMobileUse;

use RuntimeException;

/** Append-only local evidence for post-match review, even through codemode output filtering. */
final class GameTrace
{
    private ?string $name = null;
    private int $sequence = 0;

    /** The caller supplies the current session artifact directory (including incognito). */
    public function append(string $directory, array $record): string
    {
        $this->name ??= 'pokemon-game-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(6)) . '.jsonl';
        $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->name;
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create game trace directory.');
        }
        $line = json_encode(['sequence'=>++$this->sequence,'time'=>microtime(true)] + $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Could not save game trace.');
        }
        return $path;
    }
}
