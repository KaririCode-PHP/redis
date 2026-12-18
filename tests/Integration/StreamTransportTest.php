<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Configuration\TlsOptions;
use KaririCode\Redis\Core\Connection\StreamTransport;
use KaririCode\Redis\Enum\IoFault;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Tests\Support\LocalServer;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\IoFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The blocking transport against the real servers, their TLS port, and a
 * local listener for what a server will not do on demand (ADR-003,
 * SPEC-001 §6.3): every wait ends by its deadline, and every failure comes
 * back as an IoFailure with the system's words, never as a PHP warning.
 */
#[CoversClass(StreamTransport::class)]
#[CoversClass(IoFailure::class)]
final class StreamTransportTest extends ServerTestCase
{
    private const string PING = "*1\r\n$4\r\nPING\r\n";

    /** `DEBUG SLEEP 0.1`: the server answers after 100 ms (the test servers allow DEBUG from 127.0.0.1). */
    private const string SLEEP = "*3\r\n$5\r\nDEBUG\r\n$5\r\nSLEEP\r\n$3\r\n0.1\r\n";

    private StreamTransport $transport;

    #[\Override]
    protected function setUp(): void
    {
        $this->transport = new StreamTransport();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->transport->close();
        parent::tearDown();
    }

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function exchangesACommandWithEachServer(ServerFamily $family): void
    {
        self::assertNull($this->transport->open(self::endpoint($family), new TlsOptions(), Deadline::in(1_000)));
        self::assertSame("+PONG\r\n", $this->exchange(self::PING, Deadline::in(2_000)));

        $this->transport->close();
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $this->transport->receive(Deadline::in(100)));
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $this->transport->send(self::PING, Deadline::in(100)));
    }

    #[Test]
    public function waitsForTheReplyWithoutEndWhenThereIsNoDeadline(): void
    {
        self::assertNull($this->transport->open(self::endpoint(ServerFamily::Redis), new TlsOptions(), Deadline::none()));
        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $this->transport->receive(Deadline::in(10)), 'a short wait first');

        self::assertSame("+OK\r\n", $this->exchange(self::SLEEP, Deadline::none()), 'then a reply that takes 100 ms');
    }

    #[Test]
    public function negotiatesTlsAndVerifiesTheServer(): void
    {
        [$endpoint, $authority] = self::tlsEndpoint();

        self::assertNull($this->transport->open($endpoint, new TlsOptions(enabled: true, caFile: $authority), Deadline::in(2_000)));
        self::assertSame("+PONG\r\n", $this->exchange(self::PING, Deadline::in(2_000)));
        self::assertSame("+OK\r\n", $this->exchange(self::SLEEP, Deadline::in(2_000)), 'reads wait once the handshake is done');

        $named = new StreamTransport();
        self::assertNull($named->open($endpoint, new TlsOptions(enabled: true, caFile: $authority, serverName: 'localhost', minimumVersion: '1.3'), Deadline::in(2_000)));
        $named->close();
    }

    #[Test]
    public function refusesAServerItCannotVerify(): void
    {
        [$endpoint] = self::tlsEndpoint();

        $failure = $this->transport->open($endpoint, new TlsOptions(enabled: true), Deadline::in(2_000));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertSame(IoFault::TlsFailed, $failure->fault);
        self::assertStringContainsString('certificate verify failed', $failure->detail);
        self::assertStringNotContainsString('stream_socket_enable_crypto():', $failure->detail);
        self::assertStringNotContainsString("\n", $failure->detail, 'one line');
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $this->transport->receive(Deadline::in(100)), 'nothing stays open');
    }

    #[Test]
    public function refusesACertificateForAnotherName(): void
    {
        [$endpoint, $authority] = self::tlsEndpoint();

        $failure = $this->transport->open($endpoint, new TlsOptions(enabled: true, caFile: $authority, serverName: 'cache.example'), Deadline::in(2_000));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertSame(IoFault::TlsFailed, $failure->fault);
        self::assertStringContainsString('cache.example', $failure->detail);
    }

    #[Test]
    public function acceptsAnyCertificateWhenVerificationIsOff(): void
    {
        [$endpoint] = self::tlsEndpoint();

        self::assertNull($this->transport->open($endpoint, new TlsOptions(enabled: true, verify: false), Deadline::in(2_000)));
        self::assertSame("+PONG\r\n", $this->exchange(self::PING, Deadline::in(2_000)));
    }

    #[Test]
    public function boundsATlsHandshakeThatGetsNoAnswerByTheConnectBudget(): void
    {
        $server = LocalServer::listen();
        $start = hrtime(true);

        $failure = $this->transport->open($server->endpoint, new TlsOptions(enabled: true), Deadline::in(150));

        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $failure);
        self::assertElapsedBetween(150, 1_000, $start);
        $server->close();
    }

    #[Test]
    public function reportsARefusedConnectionInTheSystemsWords(): void
    {
        error_clear_last();

        $failure = $this->transport->open(LocalServer::closedPort(), new TlsOptions(), Deadline::in(1_000));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertSame(IoFault::Refused, $failure->fault);
        self::assertStringContainsString('Connection refused', $failure->detail);
        self::assertStringNotContainsString('stream_socket_client():', $failure->detail);
        self::assertNull(error_get_last(), 'the warning stays inside the transport');
    }

    #[Test]
    public function leavesNothingOpenWhenOpeningAgainFails(): void
    {
        self::assertNull($this->transport->open(self::endpoint(ServerFamily::Redis), new TlsOptions(), Deadline::in(1_000)));

        $failure = $this->transport->open(LocalServer::closedPort(), new TlsOptions(), Deadline::in(1_000));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $this->transport->send(self::PING, Deadline::in(1_000)), 'the first connection was closed');
    }

    #[Test]
    public function turnsNaglesAlgorithmOff(): void
    {
        if (!extension_loaded('sockets')) {
            self::markTestSkipped('ext-sockets reads the socket option.');
        }

        self::assertNull($this->transport->open(self::endpoint(ServerFamily::Redis), new TlsOptions(), Deadline::in(1_000)));
        $stream = (new \ReflectionProperty(StreamTransport::class, 'socket'))->getValue($this->transport);
        self::assertIsResource($stream);
        $socket = socket_import_stream($stream);
        self::assertNotFalse($socket);

        self::assertSame(1, socket_get_option($socket, SOL_TCP, TCP_NODELAY), 'small commands leave at once (TCP_NODELAY)');
    }

    #[Test]
    public function reportsAMissingSocketPathAsRefused(): void
    {
        $failure = $this->transport->open(Endpoint::unix('/tmp/kariricode-redis-' . bin2hex(random_bytes(6)) . '.sock'), new TlsOptions(), Deadline::in(1_000));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertSame(IoFault::Refused, $failure->fault);
        self::assertStringContainsString('No such file or directory', $failure->detail);
    }

    #[Test]
    public function reportsANameThatDoesNotResolve(): void
    {
        $failure = $this->transport->open(Endpoint::tcp('kariricode-redis.invalid'), new TlsOptions(), Deadline::in(5_000));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertSame(IoFault::Unresolved, $failure->fault);
        self::assertStringContainsString('kariricode-redis.invalid', $failure->detail);
    }

    #[Test]
    public function timesOutAConnectThatGetsNoAnswer(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('A full accept queue drops new handshakes on Linux; other systems may refuse them.');
        }

        $server = LocalServer::listen(backlog: 0);
        $queued = $server->queue();
        $start = hrtime(true);

        $failure = $this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(200));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertSame(IoFault::TimedOut, $failure->fault);
        self::assertStringContainsString('Connection timed out', $failure->detail);
        self::assertElapsedBetween(200, 1_000, $start);
        fclose($queued);
        $server->close();
    }

    #[Test]
    public function answersAPassedDeadlineWithoutWaiting(): void
    {
        $passed = Deadline::startingAt(start: 0, milliseconds: 0);

        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $this->transport->open(self::endpoint(ServerFamily::Redis), new TlsOptions(), $passed));
        self::assertNull($this->transport->open(self::endpoint(ServerFamily::Redis), new TlsOptions(), Deadline::in(1_000)));
        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $this->transport->send(self::PING, $passed));
        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $this->transport->receive($passed));
    }

    #[Test]
    public function timesOutAReadThatGetsNoReply(): void
    {
        $server = LocalServer::listen();
        self::assertNull($this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(1_000)));
        $peer = $server->accept();
        $start = hrtime(true);

        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $this->transport->receive(Deadline::in(150)));
        self::assertElapsedBetween(150, 1_000, $start);
        fclose($peer);
        $server->close();
    }

    #[Test]
    public function readsAReplyCutShortAndThenTheEnd(): void
    {
        $server = LocalServer::listen();
        self::assertNull($this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(1_000)));
        $peer = $server->accept();
        fwrite($peer, "$10\r\nabc");
        fclose($peer);

        self::assertSame("$10\r\nabc", $this->transport->receive(Deadline::in(1_000)));
        self::assertEquals(new IoFailure(fault: IoFault::Closed), $this->transport->receive(Deadline::in(1_000)));
        $server->close();
    }

    #[Test]
    public function readsAResetAsTheEnd(): void
    {
        if (!extension_loaded('sockets')) {
            self::markTestSkipped('ext-sockets sets SO_LINGER to make the reset.');
        }

        $server = LocalServer::listen();
        self::assertNull($this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(1_000)));
        LocalServer::reset($server->accept());

        $failure = $this->transport->receive(Deadline::in(1_000));

        self::assertInstanceOf(IoFailure::class, $failure);
        self::assertSame(IoFault::Closed, $failure->fault);
        $server->close();
    }

    #[Test]
    public function reportsABrokenPipeInTheSystemsWords(): void
    {
        $server = LocalServer::listen();
        self::assertNull($this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(1_000)));
        fclose($server->accept());
        error_clear_last();

        $failure = null;
        for ($attempt = 0; $attempt < 20 && !$failure instanceof IoFailure; ++$attempt) {
            usleep(10_000);
            $failure = $this->transport->send(self::PING, Deadline::in(1_000));
        }

        self::assertInstanceOf(IoFailure::class, $failure, 'a write after the peer closed fails within 20 tries');
        self::assertSame(IoFault::Reset, $failure->fault);
        self::assertMatchesRegularExpression('/Broken pipe|Connection reset by peer/', $failure->detail);
        self::assertStringNotContainsString('fwrite():', $failure->detail);
        self::assertNull(error_get_last(), 'the notice stays inside the transport');
        $server->close();
    }

    #[Test]
    public function timesOutAWriteThatThePeerDoesNotRead(): void
    {
        $server = LocalServer::listen();
        self::assertNull($this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(1_000)));
        $peer = $server->accept();
        $payload = str_repeat('x', 32 * 1024 * 1024);
        $deadline = Deadline::in(150);
        $start = hrtime(true);

        $written = 0;
        $outcome = 0;
        while (is_int($outcome) && $written < strlen($payload)) {
            $outcome = $this->transport->send(substr($payload, $written), $deadline);
            $written += is_int($outcome) ? $outcome : 0;
        }

        self::assertEquals(new IoFailure(fault: IoFault::TimedOut), $outcome);
        self::assertGreaterThan(0, $written, 'the socket took what its buffers hold');
        self::assertLessThan(strlen($payload), $written);
        self::assertElapsedBetween(150, 1_500, $start);
        fclose($peer);
        $server->close();
    }

    #[Test]
    public function closesTheConnectionItHadWhenItOpensAgain(): void
    {
        $server = LocalServer::listen();
        self::assertNull($this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(1_000)));
        $first = $server->accept();

        self::assertNull($this->transport->open($server->endpoint, new TlsOptions(), Deadline::in(1_000)));
        stream_set_timeout($first, 1);

        self::assertContains(fread($first, 10), ['', false], 'the first connection was closed');
        self::assertTrue(feof($first));
        $this->transport->close();
        $this->transport->close();
        fclose($first);
        $server->close();
    }

    /** Sends $bytes and reads until a complete line arrives. */
    private function exchange(string $bytes, Deadline $deadline): string
    {
        self::assertSame(strlen($bytes), $this->transport->send($bytes, $deadline));
        $reply = '';
        while (!str_ends_with($reply, "\r\n")) {
            $chunk = $this->transport->receive($deadline);
            self::assertIsString($chunk);
            $reply .= $chunk;
        }

        return $reply;
    }

    /** A wait that timed out lasted at least its budget: the transport rounds PHP's millisecond waits up. */
    private static function assertElapsedBetween(int $least, int $most, int $start): void
    {
        $elapsed = intdiv(hrtime(true) - $start, 1_000_000);
        self::assertGreaterThanOrEqual($least, $elapsed);
        self::assertLessThan($most, $elapsed);
    }
}
