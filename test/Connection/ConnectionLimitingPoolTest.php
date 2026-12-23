<?php declare(strict_types=1);

namespace Amp\Http\Client\Connection;

use Amp\ByteStream\ReadableBuffer;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Http\Client\SocketException;
use Amp\Http\Client\Support\LocalHttpBin;
use Amp\Http\Client\Trailers;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Socket\InternetAddress;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\MockObject\MockObject;
use Revolt\EventLoop;
use function Amp\async;
use function Amp\delay;

class ConnectionLimitingPoolTest extends AsyncTestCase
{
    public function testCancellationWhileWaitingForConnectionOfAnotherRequest(): void
    {
        $this->setTimeout(1);

        $deferred = new DeferredFuture();

        $factory = new class($deferred) implements ConnectionFactory {
            public function __construct(private readonly DeferredFuture $deferred)
            {
            }

            public function create(Request $request, Cancellation $cancellation): Connection
            {
                return $this->deferred->getFuture()->await();
            }
        };

        $pool = ConnectionLimitingPool::byAuthority(\PHP_INT_MAX, $factory);

        $first = async($pool->getStream(...), new Request('https://example.com/'), new NullCancellation());
        $first->ignore();

        delay(0);

        $keepLoopAlive = EventLoop::delay(0.5, static fn () => null);

        try {
            $this->expectException(CancelledException::class);

            $pool->getStream(new Request('https://example.com/'), new TimeoutCancellation(0.05));
        } finally {
            EventLoop::cancel($keepLoopAlive);
            $deferred->error(new SocketException('Connection failed'));
        }
    }

    public function testCancelledWaiterDoesNotReceiveReleasedConnection(): void
    {
        $this->setTimeout(1);

        $busy = false;
        $stream = $this->createMock(Stream::class);

        $connection = $this->createMock(Connection::class);
        $connection->method('getProtocolVersions')
            ->willReturn(['1.1', '1.0']);
        $connection->method('getStream')
            ->willReturnCallback(static function () use (&$busy, $stream): ?Stream {
                if ($busy) {
                    return null;
                }

                $busy = true;
                return $stream;
            });

        $factory = $this->createMock(ConnectionFactory::class);
        $factory->expects(self::once())
            ->method('create')
            ->willReturn($connection);

        $pool = ConnectionLimitingPool::byAuthority(1, $factory);

        $first = $pool->getStream(new Request('http://localhost'), new NullCancellation());

        // TimeoutCancellation does not keep the event loop running on its own.
        $keepLoopAlive = EventLoop::delay(0.5, static fn () => null);

        try {
            $pool->getStream(new Request('http://localhost'), new TimeoutCancellation(0.05));
            self::fail('Expected the request to be cancelled while waiting for a connection');
        } catch (CancelledException) {
            // Expected.
        } finally {
            EventLoop::cancel($keepLoopAlive);
        }

        $third = async($pool->getStream(...), new Request('http://localhost'), new NullCancellation());

        delay(0); // Enter async call above so a future is waiting for the stream to be released.

        $busy = false;
        unset($first); // Releases the connection back to the pool.

        self::assertInstanceOf(Stream::class, $third->await());
    }

    public function testEstablishedConnectionIsCountedAsOpen(): void
    {
        $request = new Request('http://localhost');

        $factory = $this->createMock(ConnectionFactory::class);
        $factory->expects(self::once())
            ->method('create')
            ->willReturn($this->createMockConnection($request));

        $pool = ConnectionLimitingPool::byAuthority(1, $factory);

        $pool->getStream($request, new NullCancellation());

        delay(0);

        self::assertSame(1, $pool->getTotalConnectionAttempts());
        self::assertSame(1, $pool->getOpenConnectionCount());
    }

    public function testSingleConnection(): void
    {
        $httpBin = LocalHttpBin::startInsecureServer();
        $client = (new HttpClientBuilder)
            ->usingPool(ConnectionLimitingPool::byAuthority(1))
            ->build();

        $this->setMinimumRuntime(2);

        try {
            Future\await([
                async(function () use ($client, $httpBin) {
                    $response = $client->request(new Request($httpBin->getServerUri('/delay/1')));
                    $response->getBody()->buffer();
                    return $response;
                }),
                async(function () use ($client, $httpBin) {
                    $response = $client->request(new Request($httpBin->getServerUri('/delay/1')));
                    $response->getBody()->buffer();
                    return $response;
                }),
            ]);
        } finally {
            $httpBin->stopServer();
        }
    }

    public function testSingleConnectionDoNotUseBody(): void
    {
        $httpBin = LocalHttpBin::startSecureServer();
        $client = (new HttpClientBuilder)
            ->usingPool(ConnectionLimitingPool::byAuthority(1, LocalHttpBin::untrustedConnectionFactory()))
            ->build();

        $this->setMinimumRuntime(2);

        $r1 = new Request($httpBin->getServerUri('/delay/1'));
        $r1->setProtocolVersions(['1.1']);
        $r2 = new Request($httpBin->getServerUri('/delay/1'));
        $r2->setProtocolVersions(['1.1']);

        try {
            Future\await([
                async($client->request(...), $r1),
                async($client->request(...), $r2),
            ]);
        } finally {
            $httpBin->stopServer();
        }
    }

    public function testSingleConnectionDoNotUseBodyHttp2(): void
    {
        $httpBin = LocalHttpBin::startSecureServer();
        $client = (new HttpClientBuilder)
            ->usingPool(ConnectionLimitingPool::byAuthority(1, LocalHttpBin::untrustedConnectionFactory()))
            ->build();

        $this->setMinimumRuntime(1);

        $r1 = new Request($httpBin->getServerUri('/delay/1'));
        $r1->setProtocolVersions(['2']);
        $r2 = new Request($httpBin->getServerUri('/delay/1'));
        $r2->setProtocolVersions(['2']);

        try {
            Future\await([
                async($client->request(...), $r1),
                async($client->request(...), $r2),
            ]);
        } finally {
            $httpBin->stopServer();
        }
    }

    public function testTwoConnections(): void
    {
        $httpBin = LocalHttpBin::startInsecureServer();
        $client = (new HttpClientBuilder)
            ->usingPool(ConnectionLimitingPool::byAuthority(2))
            ->build();

        $this->setTimeout(6);
        $this->setMinimumRuntime(2);

        try {
            Future\await([
                async(fn () => $client->request(new Request($httpBin->getServerUri('/delay/2')))),
                async(fn () => $client->request(new Request($httpBin->getServerUri('/delay/2')))),
            ]);
        } finally {
            $httpBin->stopServer();
        }
    }

    public function testWaitForConnectionToBecomeAvailable(): void
    {
        $request = new Request('http://localhost');

        $connection = $this->createMockConnection($request);

        $factory = $this->createMock(ConnectionFactory::class);
        $factory->expects(self::exactly(1))
            ->method('create')
            ->willReturn($connection);

        $pool = ConnectionLimitingPool::byAuthority(1, $factory);

        $client = (new HttpClientBuilder)
            ->usingPool($pool)
            ->build();

        $this->setTimeout(0.5);

        Future\await([
            async(fn () => $client->request(new Request('http://localhost'))),
            async(fn () => $client->request(new Request('http://localhost'))),
        ]);
    }

    public function testConnectionBecomingAvailableWhileConnecting(): void
    {
        $request = new Request('http://localhost');

        $connection = $this->createMockConnection($request);

        $factory = $this->createMock(ConnectionFactory::class);
        $factory->expects(self::exactly(2))
            ->method('create')
            ->willReturnCallback(function () use ($connection): Connection {
                static $count = 0;
                if (!$count++) {
                    return $connection;
                }

                delay(0.25);
                $connection = $this->createMockConnection(new Request('http://localhost'));
                $connection->expects(self::never())
                    ->method('getStream');

                return $connection;
            });

        $connection->expects(self::exactly(2))
            ->method('getStream');

        $pool = ConnectionLimitingPool::byAuthority(2, $factory);

        $client = (new HttpClientBuilder)
            ->usingPool($pool)
            ->build();

        $this->setTimeout(0.5);

        Future\await([
            async(fn () => $client->request(new Request('http://localhost'))),
            async(fn () => $client->request(new Request('http://localhost'))),
        ]);
    }

    public function testConnectionNotClosedWhileInUse(): void
    {
        $this->setTimeout(10);

        $request = new Request('http://localhost');

        $factory = $this->createMock(ConnectionFactory::class);
        $factory->method('create')
            ->willReturnCallback(function () use ($request): Connection {
                return $this->createMockClosableConnection($request);
            });

        $client = (new HttpClientBuilder)
            ->usingPool(new UnlimitedConnectionPool($factory))
            ->build();

        // perform some number of requests. because of the delay in creating the connection and the delay in executing
        // the request, the pool will have to open a new connection for each request.
        $numRequests = 66;
        $futures = [];
        for ($i = 0; $i < $numRequests; $i++) {
            $futures[] = async(fn () => $client->request(new Request('http://localhost')));
        }
        Future\await($futures);

        // all requests have completed and all connections are now idle. run through the connections again.
        $futures = [];
        for ($i = 0; $i < $numRequests; $i++) {
            $futures[] = async(fn () => $client->request(new Request('http://localhost')));
        }
        $responses = Future\await($futures);
        foreach ($responses as $response) {
            $data = $response->getBody()->buffer();
            // if $data === 'closed', the connection was closed before the request completed
            self::assertNotSame('closed', $data);
        }
    }

    public function testWaitingRequestRemovedIfConnectionAttemptFails(): void
    {
        $factory = $this->createMock(ConnectionFactory::class);
        $factory->expects(self::once())
            ->method('create')
            ->willThrowException(new SocketException('Connection failed'));

        $pool = ConnectionLimitingPool::byAuthority(1, $factory);

        $client = (new HttpClientBuilder)
            ->retry(0)
            ->usingPool($pool)
            ->build();

        try {
            $client->request(new Request('http://localhost'));
            self::fail('Connection attempt should have failed');
        } catch (SocketException) {
            // Expected.
        }

        delay(0);

        $property = new \ReflectionProperty($pool, 'waiting');

        self::assertSame([], $property->getValue($pool));
    }

    /**
     * @dataProvider provideSchemes
     */
    public function testWaitingRequestsContinueIfConnectionAttemptFails(string $scheme): void
    {
        $this->setTimeout(1);

        $attempts = 0;

        $factory = $this->createMock(ConnectionFactory::class);
        $factory->method('create')
            ->willReturnCallback(static function () use (&$attempts): Connection {
                ++$attempts;
                delay(0.05);
                throw new SocketException('Connection failed');
            });

        $pool = ConnectionLimitingPool::byAuthority(1, $factory);

        $futures = [];
        for ($i = 0; $i < 3; $i++) {
            $futures[] = async($pool->getStream(...), new Request($scheme . '://localhost'), new NullCancellation());
        }

        [$exceptions] = Future\awaitAll($futures);

        self::assertCount(3, $exceptions);
        self::assertContainsOnlyInstancesOf(SocketException::class, $exceptions);
        self::assertSame(3, $attempts);
    }

    public function provideSchemes(): array
    {
        return [['http'], ['https']];
    }

    private function createMockConnection(Request $request): Connection&MockObject
    {
        $response = new Response('1.1', 200, null, [], new ReadableBuffer, $request, Future::complete(new Trailers([])));

        $stream = $this->createMock(Stream::class);
        $stream->method('request')
            ->willReturnCallback(function () use ($response): Response {
                delay(0.1);
                return $response;
            });
        $stream->method('getLocalAddress')
            ->willReturn(new InternetAddress('127.0.0.1', 80));
        $stream->method('getRemoteAddress')
            ->willReturn(new InternetAddress('127.0.0.1', 80));

        $connection = $this->createMock(Connection::class);
        $connection->method('getStream')
            ->willReturn($stream);
        $connection->method('getProtocolVersions')
            ->willReturn(['1.1', '1.0']);

        return $connection;
    }

    private function createMockClosableConnection(Request $request): Connection
    {
        $content = 'open';
        $busy = false;
        $closeHandlers = [];

        $stream = $this->createMock(Stream::class);
        $stream->method('request')
            ->willReturnCallback(static function () use (&$content, $request, &$busy): Response {
                // simulate a request taking some time
                delay(0.5);
                $busy = false;
                // we can't pass this as the value to Delayed because we need to capture $content after the delay completes
                return new Response(
                    '1.1',
                    200,
                    null,
                    [],
                    new ReadableBuffer($content),
                    $request,
                    Future::complete(new Trailers([]))
                );
            });
        $stream->method('getLocalAddress')
            ->willReturn(new InternetAddress('127.0.0.1', 80));
        $stream->method('getRemoteAddress')
            ->willReturn(new InternetAddress('127.0.0.1', 80));

        $connection = $this->createMock(Connection::class);
        $connection->method('getStream')
            ->willReturnCallback(static function () use (&$content, $stream, &$busy): ?Stream {
                delay(0.01);
                $result = $busy ? null : $stream;
                $busy = true;
                return $result;
            });
        $connection->method('getProtocolVersions')
            ->willReturn(['1.1', '1.0']);
        $connection->expects(self::atMost(1))
            ->method('close')
            ->willReturnCallback(static function () use (&$content, &$closeHandlers, $connection): void {
                $content = 'closed';
                foreach ($closeHandlers as $closeHandler) {
                    EventLoop::queue($closeHandler, $connection);
                }
            });
        $connection->method('onClose')
            ->willReturnCallback(static function (callable $callback) use (&$closeHandlers): void {
                $closeHandlers[] = $callback;
            });

        delay(0);

        return $connection;
    }
}
