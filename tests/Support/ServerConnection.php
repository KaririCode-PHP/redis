<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Frame;
use RuntimeException;

/**
 * A blocking connection for the integration suite, built only from the
 * encoder and the parser under test: it writes commands and reads frames,
 * nothing more. The client of milestone M2 replaces it.
 */
final class ServerConnection
{
    private const float TIMEOUT_SECONDS = 5.0;

    private readonly Encoder $encoder;

    private readonly Parser $parser;

    /** @var list<Frame> */
    private array $pushes = [];

    /** @param resource $stream */
    private function __construct(private $stream)
    {
        $this->encoder = new Encoder();
        $this->parser = new Parser();
    }

    /** Opens `tcp://host:port` or `unix:///path`, as REDIS_ENDPOINT and VALKEY_ENDPOINT name them. */
    public static function open(string $endpoint): self
    {
        $stream = @stream_socket_client($endpoint, $code, $message, self::TIMEOUT_SECONDS);
        if ($stream === false) {
            throw new RuntimeException(sprintf('Cannot reach %s: %s (%d).', $endpoint, $message, $code));
        }

        stream_set_timeout($stream, (int) self::TIMEOUT_SECONDS);

        return new self($stream);
    }

    /** Sends one command and returns the value of its reply; pushes before it are kept for `pushes()`. */
    public function call(string|int|float ...$words): mixed
    {
        $this->send(...$words);

        return $this->reply()->value;
    }

    /** Sends one command without reading its reply. */
    public function send(string|int|float ...$words): void
    {
        $name = array_shift($words);
        $bytes = $this->encoder->encode(Command::of((string) $name, ...$words));
        if (fwrite($this->stream, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('The command was not written whole.');
        }
    }

    /** The next reply frame, after any push frames, which are kept. */
    public function reply(): Frame
    {
        while (true) {
            $frame = $this->frame();
            if (!$frame->isPush()) {
                return $frame;
            }
            $this->pushes[] = $frame;
        }
    }

    /** The next frame of either kind. */
    public function frame(): Frame
    {
        while (true) {
            $frame = $this->parser->next();
            if ($frame !== null) {
                return $frame;
            }

            $bytes = fread($this->stream, 65_536);
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('The server closed the connection or did not answer in time.');
            }
            $this->parser->feed($bytes);
        }
    }

    /** @return list<Frame> the push frames read so far, then forgotten */
    public function pushes(): array
    {
        $pushes = $this->pushes;
        $this->pushes = [];

        return $pushes;
    }

    public function close(): void
    {
        fclose($this->stream);
    }
}
