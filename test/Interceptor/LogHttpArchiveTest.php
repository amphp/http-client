<?php declare(strict_types=1);

namespace Amp\Http\Client\Interceptor;

use Amp\Http\Client\Connection\Connection;
use Amp\Http\Client\Connection\Stream;
use Amp\Http\Client\EventListener\LogHttpArchive;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Socket\InternetAddress;
use function Amp\delay;

class LogHttpArchiveTest extends InterceptorTest
{
    public function testProducesValidJson(): void
    {
        $filePath = \tempnam(\sys_get_temp_dir(), 'amphp-http-client-test-');
        $logger = new LogHttpArchive($filePath);

        $this->givenEventListener($logger);

        $this->whenRequestIsExecuted(new Request('http://example.com/foo/bar?test=1'));
        $logger->reset(); // awaits write because of the mutex

        $jsonLog = \file_get_contents($filePath);

        $this->assertJson($jsonLog);
    }

    public function testInvalidUtf8InHeaders(): void
    {
        $filePath = \tempnam(\sys_get_temp_dir(), 'amphp-http-client-test-');
        $logger = new LogHttpArchive($filePath);

        foreach (['first', "caf\xe9", 'last'] as $value) {
            $request = new Request('http://localhost/');
            $response = new Response('1.1', 200, 'OK', ['x-value' => $value], null, $request);

            $logger->requestStart($request);
            $logger->requestEnd($request, $response);
        }

        delay(0); // start writing the log
        $logger->reset(); // awaits write because of the mutex

        $log = \json_decode(\file_get_contents($filePath), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(
            ['first', "caf\u{FFFD}", 'last'],
            \array_map(static fn (array $entry) => $entry['response']['headers'][0]['value'], $log['log']['entries']),
        );
    }

    public function testTimingsAreInMilliseconds(): void
    {
        $filePath = \tempnam(\sys_get_temp_dir(), 'amphp-http-client-test-');
        $logger = new LogHttpArchive($filePath);

        $request = new Request('http://localhost/');
        $response = new Response('1.1', 200, 'OK', [], null, $request);

        $stream = $this->createMock(Stream::class);
        $stream->method('getRemoteAddress')->willReturn(new InternetAddress('127.0.0.1', 80));

        $connection = $this->createMock(Connection::class);
        $connection->method('getConnectDuration')->willReturn(0.02);

        $logger->requestStart($request);
        delay(0.03);
        $logger->connectionAcquired($request, $connection, 1);
        $logger->requestHeaderStart($request, $stream);
        delay(0.05);
        $logger->requestBodyEnd($request, $stream);
        delay(0.1);
        $logger->responseHeaderStart($request, $stream);
        delay(0.05);
        $logger->requestEnd($request, $response);

        delay(0); // start writing the log
        $logger->reset(); // awaits write because of the mutex

        $entry = \json_decode(\file_get_contents($filePath), true)['log']['entries'][0];
        $timings = $entry['timings'];

        self::assertGreaterThan(200, $entry['time']);
        self::assertGreaterThan(40, $timings['send']);
        self::assertGreaterThan(90, $timings['wait']);
        self::assertGreaterThan(40, $timings['receive']);
        self::assertSame(20, $timings['connect']);

        // Fields without a value are -1, "ssl" is included in "connect".
        self::assertEqualsWithDelta(
            $entry['time'],
            $timings['blocked'] + $timings['connect'] + $timings['send'] + $timings['wait'] + $timings['receive'],
            0.001,
        );
    }
}
