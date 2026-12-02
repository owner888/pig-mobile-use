<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Ios;

use PHPUnit\Framework\TestCase;
use PigMobileUse\Ios\Plist;
use PigMobileUse\Ios\Usbmux;
use PigMobileUse\Ios\Wda;
use PigMobileUse\Ios\Wire;

/** What goes over the wire to usbmuxd and comes back from WDA. */
final class WireFormatTest extends TestCase
{
    public function testAPropertyListComesBackAsItWent(): void
    {
        $value = ['MessageType' => 'Connect', 'DeviceID' => 7, 'Flag' => true, 'List' => ['a', 'b <&>'], 'Inner' => ['Real' => 1.5]];

        $this->assertSame($value, Plist::decode(Plist::encode($value)));
    }

    public function testUsbmuxdsDeviceListIsRead(): void
    {
        $xml = Plist::encode(['DeviceList' => [
            ['DeviceID' => 3, 'MessageType' => 'Attached', 'Properties' => ['ConnectionType' => 'Network', 'SerialNumber' => '00008110-AAAA']],
            ['DeviceID' => 9, 'MessageType' => 'Attached', 'Properties' => ['ConnectionType' => 'USB', 'SerialNumber' => '00008110-BBBB', 'ProductID' => 4776]],
        ]]);
        $decoded = Plist::decode($xml);

        $this->assertSame('00008110-BBBB', $decoded['DeviceList'][1]['Properties']['SerialNumber']);
    }

    public function testAFrameIsAHeaderOfItsOwnLengthThenThePlist(): void
    {
        $frame = Usbmux::frame(['MessageType' => 'ListDevices'], 4);
        $header = unpack('Vlength/Vversion/Vmessage/Vtag', substr($frame, 0, 16));

        $this->assertSame(strlen($frame), $header['length']);
        $this->assertSame(1, $header['version']);
        $this->assertSame(8, $header['message'], 'plist');
        $this->assertSame(4, $header['tag']);
        $this->assertSame('ListDevices', Plist::decode(substr($frame, 16))['MessageType']);
        $this->assertSame('pig-mobile-use', Plist::decode(substr($frame, 16))['ClientVersionString']);
    }

    public function testAResponseIsSplitAndAChunkedBodyJoined(): void
    {
        [$status, $body] = Wda::parseResponse("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n{\"value\":1}");
        $this->assertSame(200, $status);
        $this->assertSame('{"value":1}', $body);

        [$status, $body] = Wda::parseResponse("HTTP/1.1 404 Not Found\r\nTransfer-Encoding: chunked\r\n\r\n5\r\n{\"val\r\n6\r\nue\":2}\r\n0\r\n\r\n");
        $this->assertSame(404, $status);
        $this->assertSame('{"value":2}', $body);
    }

    public function testHttpContentLengthCompletesWithoutWaitingForSocketClose(): void
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($client, false);
        try {
            $body = '{"value":true}';
            $response = "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
            fwrite($server, $response);
            self::assertSame($response, Wire::readHttpResponse($client, 0.5));
        } finally {
            fclose($client);
            fclose($server);
        }
    }

    public function testChunkedResponseCompletesWithTrailersAndOpenConnection(): void
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($client, false);
        try {
            $response = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n0\r\nX-End: yes\r\n\r\n";
            fwrite($server, $response);
            self::assertSame($response, Wire::readHttpResponse($client, 0.5));
            self::assertSame([200, 'hello'], Wda::parseResponse($response));
        } finally {
            fclose($client);
            fclose($server);
        }
    }

    public function testTruncatedHttpResponseIsRejected(): void
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($client, false);
        fwrite($server, "HTTP/1.1 200 OK\r\nContent-Length: 20\r\n\r\nshort");
        fclose($server);
        try {
            $this->expectExceptionMessage('incomplete HTTP response');
            Wire::readHttpResponse($client, 0.5);
        } finally {
            fclose($client);
        }
    }

    public function testNoAnswerSaysSo(): void
    {
        $this->expectExceptionMessage('closed the connection without answering');
        Wda::parseResponse('');
    }
}
