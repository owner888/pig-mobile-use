<?php

declare(strict_types=1);

namespace PigMobileUse\Test;

use PHPUnit\Framework\TestCase;
use PigMobileUse\GameTrace;

final class GameTraceTest extends TestCase
{
    public function testTraceIsAppendOnlyAndUsesCurrentArtifactDirectory(): void
    {
        $root = sys_get_temp_dir() . '/mobile-trace-' . bin2hex(random_bytes(8));
        $trace = new GameTrace();
        try {
            $first = $trace->append($root . '/normal', ['request'=>['mode'=>'state']]);
            self::assertSame($first, $trace->append($root . '/normal', ['request'=>['mode'=>'execute'],'evidence'=>['outcome'=>'unchanged']]));
            $private = $trace->append($root . '/private', ['request'=>['mode'=>'wait']]);
            $lines = file($first, FILE_IGNORE_NEW_LINES);
            self::assertCount(2, $lines);
            $records = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
            self::assertSame([1,2], array_column($records, 'sequence'));
            self::assertSame('unchanged', $records[1]['evidence']['outcome']);
            self::assertSame($root . '/private', dirname($private));
            self::assertStringNotContainsString('execute', file_get_contents($private));
        } finally {
            foreach (glob($root . '/*/*.jsonl') ?: [] as $file) { unlink($file); }
            foreach (glob($root . '/*') ?: [] as $dir) { rmdir($dir); }
            if (is_dir($root)) { rmdir($root); }
        }
    }
}
