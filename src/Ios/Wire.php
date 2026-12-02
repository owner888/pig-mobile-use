<?php

declare(strict_types=1);

namespace PigMobileUse\Ios;

use Fiber;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use RuntimeException;

/**
 * Reading and writing a non-blocking stream without holding the event loop: inside a coroutine,
 * a wait suspends it on the loop (the terminal keeps drawing, keys keep arriving); outside one, it
 * falls back to `stream_select()`. pig's own `Socket` speaks TCP only, and usbmuxd is a Unix socket.
 */
final class Wire
{
    /** @param resource $stream */
    public static function write($stream, string $data, float $timeout): void
    {
        $deadline = microtime(true) + $timeout;

        while ($data !== '') {
            $written = @fwrite($stream, $data);

            if ($written === false) {
                throw new RuntimeException('The connection to the iPhone was closed while writing.');
            }

            $data = (string) substr($data, $written);

            if ($data !== '') {
                self::wait($stream, true, $deadline);
            }
        }
    }

    /**
     * Exactly $length bytes, or fewer when the other end closes first.
     *
     * @param resource $stream
     */
    public static function readExactly($stream, int $length, float $timeout): string
    {
        $deadline = microtime(true) + $timeout;
        $out = '';

        while (strlen($out) < $length) {
            $chunk = @fread($stream, $length - strlen($out));

            if ($chunk === false || ($chunk === '' && feof($stream))) {
                break;
            }

            if ($chunk === '') {
                self::wait($stream, false, $deadline);
                continue;
            }

            $out .= $chunk;
        }

        return $out;
    }

    /**
     * Everything until the other end closes.
     *
     * @param resource $stream
     */
    public static function readAll($stream, float $timeout): string
    {
        $deadline = microtime(true) + $timeout;
        $out = '';

        while (true) {
            $chunk = @fread($stream, 65536);

            if ($chunk === false || ($chunk === '' && feof($stream))) {
                return $out;
            }

            if ($chunk === '') {
                self::wait($stream, false, $deadline);
                continue;
            }

            $out .= $chunk;
        }
    }

    /**
     * Read one framed HTTP response, not the lifetime of its connection. WDA may leave the
     * socket open even after sending Content-Length bytes. A single deadline covers the headers
     * and body, including chunked responses. Close-delimited responses still work.
     *
     * @param resource $stream
     */
    public static function readHttpResponse($stream, float $timeout): string
    {
        $deadline = microtime(true) + $timeout;
        $raw = '';
        $readMore = static function () use ($stream, $deadline, &$raw): bool {
            while (true) {
                $chunk = @fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && feof($stream))) { return false; }
                if ($chunk !== '') {
                    $raw .= $chunk;
                    if (strlen($raw) > 128 * 1024 * 1024) {
                        throw new RuntimeException('WDA HTTP response exceeds the allowed size.');
                    }
                    return true;
                }
                self::wait($stream, false, $deadline);
            }
        };
        while (($split = strpos($raw, "\r\n\r\n")) === false) {
            if (strlen($raw) > 65536) { throw new RuntimeException('WDA HTTP headers are too large.'); }
            if (!$readMore()) { return $raw; }
        }
        if ($split > 65536) { throw new RuntimeException('WDA HTTP headers are too large.'); }
        $headers = substr($raw, 0, $split);
        $bodyStart = $split + 4;
        $need = static function (int $length) use (&$raw, $readMore): void {
            while (strlen($raw) < $length) {
                if (!$readMore()) { throw new RuntimeException('WDA closed an incomplete HTTP response.'); }
            }
        };
        if (preg_match('/^transfer-encoding:[ \t]*[^\r\n]*\bchunked\b/im', $headers) === 1) {
            $offset = $bodyStart;
            while (true) {
                while (($line = strpos($raw, "\r\n", $offset)) === false) {
                    if (!$readMore()) { throw new RuntimeException('Incomplete WDA HTTP chunk header.'); }
                }
                $hex = trim(explode(';', substr($raw, $offset, $line - $offset), 2)[0]);
                if (!ctype_xdigit($hex) || strlen($hex) > 8) { throw new RuntimeException('Invalid WDA HTTP chunk length.'); }
                $size = (int) hexdec($hex);
                $offset = $line + 2;
                if ($size === 0) {
                    $need($offset + 2);
                    if (substr($raw, $offset, 2) === "\r\n") { return substr($raw, 0, $offset + 2); }
                    while (($trailers = strpos($raw, "\r\n\r\n", $offset)) === false) {
                        if (!$readMore()) { throw new RuntimeException('Incomplete WDA HTTP chunk trailers.'); }
                    }
                    return substr($raw, 0, $trailers + 4);
                }
                if ($size > 128 * 1024 * 1024) { throw new RuntimeException('WDA HTTP chunk exceeds the allowed size.'); }
                $need($offset + $size + 2);
                if (substr($raw, $offset + $size, 2) !== "\r\n") { throw new RuntimeException('Invalid WDA HTTP chunk terminator.'); }
                $offset += $size + 2;
            }
        }
        if (preg_match('/^content-length:[ \t]*(\d+)[ \t]*\r?$/im', $headers, $length) === 1) {
            $size = (int) $length[1];
            if ($size > 128 * 1024 * 1024) { throw new RuntimeException('WDA HTTP response exceeds the allowed size.'); }
            $need($bodyStart + $size);
            return substr($raw, 0, $bodyStart + $size);
        }
        while ($readMore()) { /* No framing headers: the server closes to delimit the response. */ }
        return $raw;
    }

    /** @param resource $stream */
    private static function wait($stream, bool $forWriting, float $deadline): void
    {
        $left = $deadline - microtime(true);

        if ($left <= 0) {
            throw new RuntimeException('The iPhone did not answer in time.');
        }

        if (Fiber::getCurrent() === null) {
            $read = $forWriting ? [] : [$stream];
            $write = $forWriting ? [$stream] : [];
            $except = [];
            $seconds = (int) $left;
            if (@stream_select($read, $write, $except, $seconds, (int) (($left - $seconds) * 1e6)) === 0) {
                throw new RuntimeException('The iPhone did not answer in time.');
            }

            return;
        }

        $loop = Loop::get();
        $deferred = new Deferred();
        $timer = null;
        $watcher = null;
        $settle = static function (?RuntimeException $error) use ($loop, $deferred, &$timer, &$watcher): void {
            if ($deferred->isComplete()) {
                return;
            }
            $loop->cancel((string) $watcher);
            $loop->cancel((string) $timer);
            $error === null ? $deferred->complete() : $deferred->error($error);
        };

        $watcher = $forWriting
            ? $loop->onWritable($stream, static fn () => $settle(null))
            : $loop->onReadable($stream, static fn () => $settle(null));
        $timer = $loop->delay($left, static fn () => $settle(new RuntimeException('The iPhone did not answer in time.')));

        $deferred->future->await();
    }
}
