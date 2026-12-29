<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Exception;

use Closure;
use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Exception\DeadlineExceededException as DeadlineFailure;
use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Enum\ConnectionEvent;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ClusterRedirectUnexpectedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\CommandRejectedException;
use KaririCode\Redis\Exception\ConflictingOptionsException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\ConnectTimedOutException;
use KaririCode\Redis\Exception\CrossSlotException;
use KaririCode\Redis\Exception\GroupExistsException;
use KaririCode\Redis\Exception\GroupNotFoundException;
use KaririCode\Redis\Exception\HostUnresolvedException;
use KaririCode\Redis\Exception\IllegalConnectionStateException;
use KaririCode\Redis\Exception\InvalidCommandNameException;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\InvalidPrefixException;
use KaririCode\Redis\Exception\KeyExistsException;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\Exception\MalformedDsnException;
use KaririCode\Redis\Exception\MalformedFrameException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\MaxClientsReachedException;
use KaririCode\Redis\Exception\NoPermissionException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\NotAuthenticatedException;
use KaririCode\Redis\Exception\NotEnoughReplicasException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\PersistenceFailedException;
use KaririCode\Redis\Exception\ProtectedModeException;
use KaririCode\Redis\Exception\ProtocolUnsupportedException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\ReadTimedOutException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\Exception\ReplyLimitExceededException;
use KaririCode\Redis\Exception\Resp3UnavailableException;
use KaririCode\Redis\Exception\KeysSpanSlotsException;
use KaririCode\Redis\Exception\RedirectLimitExceededException;
use KaririCode\Redis\Exception\RoleMismatchException;
use KaririCode\Redis\Exception\SlotUnassignedException;
use KaririCode\Redis\Exception\TopologyUnavailableException;
use KaririCode\Redis\Exception\ScriptBusyException;
use KaririCode\Redis\Exception\SentinelMasterUnknownException;
use KaririCode\Redis\Exception\SentinelUnreachableException;
use KaririCode\Redis\Exception\ScriptNotFoundException;
use KaririCode\Redis\Exception\ServerErrorException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\ServerOutOfMemoryException;
use KaririCode\Redis\Exception\TlsHandshakeFailedException;
use KaririCode\Redis\Exception\TlsUnavailableException;
use KaririCode\Redis\Exception\TransactionDiscardedException;
use KaririCode\Redis\Exception\TryAgainException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\Exception\UnknownParameterException;
use KaririCode\Redis\Exception\UnsupportedSchemeException;
use KaririCode\Redis\Exception\WriteTimedOutException;
use KaririCode\Redis\Exception\WrongCredentialsException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\ValueObject\Diagnostics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * One final class per failure, as kariricode/exception sets: each named
 * constructor fixes its code and states the rule, never the rejected value
 * (E-047), keeps the failure's data in typed properties, and is reported at
 * the line that called it, in the family of whoever must act (ADR-027,
 * SPEC-001 §9).
 */
#[CoversClass(MalformedFrameException::class)]
#[CoversClass(ReplyLimitExceededException::class)]
#[CoversClass(InvalidCommandNameException::class)]
#[CoversClass(ArgumentRefusedException::class)]
#[CoversClass(CommandNotAllowedException::class)]
#[CoversClass(InvalidOptionException::class)]
#[CoversClass(MalformedDsnException::class)]
#[CoversClass(UnsupportedSchemeException::class)]
#[CoversClass(UnknownParameterException::class)]
#[CoversClass(SentinelUnreachableException::class)]
#[CoversClass(SentinelMasterUnknownException::class)]
#[CoversClass(RoleMismatchException::class)]
#[CoversClass(RedirectLimitExceededException::class)]
#[CoversClass(SlotUnassignedException::class)]
#[CoversClass(TopologyUnavailableException::class)]
#[CoversClass(KeysSpanSlotsException::class)]
#[CoversClass(ConflictingOptionsException::class)]
#[CoversClass(TlsUnavailableException::class)]
#[CoversClass(InvalidPrefixException::class)]
#[CoversClass(IllegalConnectionStateException::class)]
#[CoversClass(ClosedByPeerException::class)]
#[CoversClass(KeysUnknownException::class)]
#[CoversClass(UnexpectedReplyException::class)]
#[CoversClass(ConnectTimedOutException::class)]
#[CoversClass(ConnectionRefusedException::class)]
#[CoversClass(ConnectionResetException::class)]
#[CoversClass(HostUnresolvedException::class)]
#[CoversClass(OperationDeadlineExceededException::class)]
#[CoversClass(ReadTimedOutException::class)]
#[CoversClass(TlsHandshakeFailedException::class)]
#[CoversClass(WriteTimedOutException::class)]
#[CoversClass(ServerErrorException::class)]
#[CoversClass(CommandRejectedException::class)]
#[CoversClass(WrongTypeException::class)]
#[CoversClass(NoReplicaAvailableException::class)]
#[CoversClass(NotAuthenticatedException::class)]
#[CoversClass(WrongCredentialsException::class)]
#[CoversClass(NoPermissionException::class)]
#[CoversClass(ServerOutOfMemoryException::class)]
#[CoversClass(MaxClientsReachedException::class)]
#[CoversClass(ServerLoadingException::class)]
#[CoversClass(ScriptBusyException::class)]
#[CoversClass(ReadOnlyReplicaException::class)]
#[CoversClass(MasterDownException::class)]
#[CoversClass(ClusterDownException::class)]
#[CoversClass(TryAgainException::class)]
#[CoversClass(CrossSlotException::class)]
#[CoversClass(PersistenceFailedException::class)]
#[CoversClass(NotEnoughReplicasException::class)]
#[CoversClass(ScriptNotFoundException::class)]
#[CoversClass(TransactionDiscardedException::class)]
#[CoversClass(GroupExistsException::class)]
#[CoversClass(GroupNotFoundException::class)]
#[CoversClass(KeyExistsException::class)]
#[CoversClass(ProtocolUnsupportedException::class)]
#[CoversClass(ProtectedModeException::class)]
#[CoversClass(Resp3UnavailableException::class)]
#[CoversClass(ClusterRedirectUnexpectedException::class)]
#[CoversClass(RedisCode::class)]
#[CoversClass(ParserLimits::class)]
#[CoversClass(ServerFamily::class)]
final class ExceptionsTest extends TestCase
{
    private const string DISCARDED = ' The connection is discarded; report the server or proxy if it repeats.';

    private const string GRAMMAR = ' SPEC-001 §10.2 gives the grammar.';

    /**
     * Every named constructor, built inside the test so coverage and mutation testing attribute it there.
     *
     * @return iterable<string, array{Closure(): Throwable, RedisCode, class-string<Throwable>, string}>
     */
    public static function exceptions(): iterable
    {
        $frames = [
            'unknownType' => [static fn(): Throwable => MalformedFrameException::unknownType(3), 'The server sent a frame whose first byte is not a RESP type.'],
            'payloadWithoutCrlf' => [static fn(): Throwable => MalformedFrameException::payloadWithoutCrlf(3), 'The server sent a payload that CRLF does not end.'],
            'pushInsideAggregate' => [static fn(): Throwable => MalformedFrameException::pushInsideAggregate(3), 'The server sent a push inside an aggregate; pushes come only at the top level.'],
            'streamedTypeNotAllowed' => [static fn(): Throwable => MalformedFrameException::streamedTypeNotAllowed(3), 'The server streamed a type that RESP3 does not stream; only arrays, sets and maps are streamed.'],
            'chunkWithoutSemicolon' => [static fn(): Throwable => MalformedFrameException::chunkWithoutSemicolon(3), 'The server sent a streamed string chunk that does not start with ";".'],
            'endOutsideStream' => [static fn(): Throwable => MalformedFrameException::endOutsideStream(3), 'The server sent the "." end marker outside a streamed aggregate.'],
            'oddMap' => [static fn(): Throwable => MalformedFrameException::oddMap(3), 'The server sent a map with an odd number of elements.'],
            'pushWithoutKind' => [static fn(): Throwable => MalformedFrameException::pushWithoutKind(3), 'The server sent a push whose first element is not its kind as a string.'],
            'negativeLength' => [static fn(): Throwable => MalformedFrameException::negativeLength(3), 'The server announced a negative length other than the RESP2 null.'],
            'integerOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::integerOutsideGrammar(3), 'The server sent an integer that is not a canonical decimal of at most 64 bits.'],
            'doubleOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::doubleOutsideGrammar(3), 'The server sent a double outside the RESP3 grammar.'],
            'booleanOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::booleanOutsideGrammar(3), 'The server sent a boolean other than "t" or "f".'],
            'bigNumberOutsideGrammar' => [static fn(): Throwable => MalformedFrameException::bigNumberOutsideGrammar(3), 'The server sent a big number with characters other than a sign and decimal digits.'],
            'nullWithContent' => [static fn(): Throwable => MalformedFrameException::nullWithContent(3), 'The server sent a null that carries content.'],
            'verbatimWithoutFormat' => [static fn(): Throwable => MalformedFrameException::verbatimWithoutFormat(3), 'The server sent a verbatim string without its three-byte format and ":".'],
        ];
        foreach ($frames as $name => [$build, $text]) {
            yield 'malformed frame: ' . $name => [$build, RedisCode::MalformedFrame, RuntimeFailure::class, '[RD_4650] ' . $text . self::DISCARDED];
        }

        $limits = [
            'lineTooLong' => [static fn(): Throwable => ReplyLimitExceededException::lineTooLong(8), 'A reply line is longer than the 8 bytes of ParserLimits::$lineBytes.'],
            'aggregateTooLarge' => [static fn(): Throwable => ReplyLimitExceededException::aggregateTooLarge(8), 'An aggregate announced more than the 8 elements of ParserLimits::$aggregateElements.'],
            'nestedTooDeep' => [static fn(): Throwable => ReplyLimitExceededException::nestedTooDeep(8), 'Aggregates are nested deeper than the 8 levels of ParserLimits::$depth.'],
            'bulkTooLarge' => [static fn(): Throwable => ReplyLimitExceededException::bulkTooLarge(8), 'A string announced more than the 8 bytes of ParserLimits::$bulkBytes.'],
        ];
        foreach ($limits as $name => [$build, $text]) {
            yield 'limit: ' . $name => [$build, RedisCode::ReplyLimitExceeded, RuntimeFailure::class, '[RD_4651] ' . $text . ' Raise the limit if the reply is expected.'];
        }

        yield 'command name' => [
            static fn(): Throwable => InvalidCommandNameException::notAName(),
            RedisCode::CommandNameInvalid,
            ConfigurationFailure::class,
            '[RD_4761] A command name starts with a letter and holds only letters, digits, dots, underscores and hyphens.',
        ];
        yield 'argument' => [
            static fn(): Throwable => ArgumentRefusedException::notANumber('INCRBYFLOAT'),
            RedisCode::ArgumentInvalid,
            ConfigurationFailure::class,
            '[RD_4760] "INCRBYFLOAT" was not sent: one of its arguments is NaN, which Redis does not take as a number.',
        ];
        yield 'block without a deadline' => [
            static fn(): Throwable => ArgumentRefusedException::blocksWithoutDeadline('BLPOP'),
            RedisCode::ArgumentInvalid,
            ConfigurationFailure::class,
            '[RD_4760] "BLPOP" was not sent: a block time of 0 waits without end, which needs Deadline::none() as the deadline of the call (ADR-009).',
        ];
        yield 'Pub/Sub through execute()' => [
            static fn(): Throwable => CommandNotAllowedException::subscribesOutsideTheSubscriber('SUBSCRIBE'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "SUBSCRIBE" was not sent: Pub/Sub holds a connection of its own, the subscriber\'s (ADR-018), and execute() shares one.',
        ];
        $arguments = [
            'expiry not positive' => [static fn(): Throwable => ArgumentRefusedException::expiryNotPositive(), 'An expiry is a positive number of seconds or milliseconds, or a Unix time after 1970.'],
            'expiry of another command' => [static fn(): Throwable => ArgumentRefusedException::expiryOfAnotherCommand('SET'), '"SET" was not sent: the expiry belongs to other commands: KEEPTTL to SET and HSETEX, PERSIST to GETEX and HGETEX.'],
            'not finite' => [static fn(): Throwable => ArgumentRefusedException::notFinite('INCRBYFLOAT'), '"INCRBYFLOAT" was not sent: a number is infinite, which the server refuses there.'],
            'nothing to write' => [static fn(): Throwable => ArgumentRefusedException::nothingToWrite('MSET'), '"MSET" was not sent: it takes at least one key and value.'],
            'negative offset' => [static fn(): Throwable => ArgumentRefusedException::negativeOffset('SETRANGE'), '"SETRANGE" was not sent: an offset into a string is 0 or more.'],
            'no parameter to write' => [static fn(): Throwable => ArgumentRefusedException::noParameterToWrite('CONFIG SET'), '"CONFIG SET" was not sent: it takes at least one parameter and value.'],
            'score is NaN' => [static fn(): Throwable => ArgumentRefusedException::scoreIsNaN(), 'A score is a number or an infinity; NaN is not one.'],
            'no member to write' => [static fn(): Throwable => ArgumentRefusedException::noMemberToWrite('ZADD'), '"ZADD" was not sent: it takes at least one member and score.'],
            'block not positive' => [static fn(): Throwable => ArgumentRefusedException::blockNotPositive(), 'A block time is more than 0 seconds and finite; Block::forever() waits without end.'],
            'no key' => [static fn(): Throwable => ArgumentRefusedException::noKey('LMPOP'), '"LMPOP" was not sent: it takes at least one key.'],
            'rank zero' => [static fn(): Throwable => ArgumentRefusedException::rankZero('LPOS'), '"LPOS" was not sent: a rank is not 0; 1 is the first match and -1 the last.'],
            'no field' => [static fn(): Throwable => ArgumentRefusedException::noField('HTTL'), '"HTTL" was not sent: it takes at least one field.'],
            'no field to write' => [static fn(): Throwable => ArgumentRefusedException::noFieldToWrite('HSET'), '"HSET" was not sent: it takes at least one field and value.'],
            'count below one' => [static fn(): Throwable => ArgumentRefusedException::countBelowOne('SCAN'), '"SCAN" was not sent: a count is 1 or more.'],
            'database below zero' => [static fn(): Throwable => ArgumentRefusedException::databaseBelowZero('COPY'), '"COPY" was not sent: a database number is 0 or more.'],
        ];
        foreach ($arguments as $name => [$build, $text]) {
            yield 'argument: ' . $name => [$build, RedisCode::ArgumentInvalid, ConfigurationFailure::class, '[RD_4760] ' . $text];
        }
        yield 'a command that changes the connection' => [
            static fn(): Throwable => CommandNotAllowedException::changesTheConnection('SELECT'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "SELECT" was not sent: it changes what the client keeps for its connection (the database, the user, the protocol); set that in ClientConfig.',
        ];
        yield 'a command that chooses the node' => [
            static fn(): Throwable => CommandNotAllowedException::choosesTheNode('READONLY'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "READONLY" was not sent: it changes which commands a cluster node takes on the connection, and the client sends it itself, to read from a replica or to follow a redirect.',
        ];
        yield 'a command that changes the replies' => [
            static fn(): Throwable => CommandNotAllowedException::changesTheReplies('MONITOR'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "MONITOR" was not sent: it changes how many replies the server sends, and the connection reads one reply per command.',
        ];
        yield 'a blocking command in a batch' => [
            static fn(): Throwable => CommandNotAllowedException::blocksInABatch('BLPOP'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "BLPOP" was not sent: a blocking command holds every reply after it in a pipeline or a transaction (ADR-009); blockingPipeline() takes one.',
        ];
        yield 'a command of the transaction' => [
            static fn(): Throwable => CommandNotAllowedException::belongsToTheTransaction('MULTI'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "MULTI" was not sent: transaction() sends WATCH, MULTI and EXEC itself, around the commands it queues.',
        ];
        yield 'a command that is no read, on its way to a replica' => [
            static fn(): Throwable => CommandNotAllowedException::reachesAReplica('SET'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "SET" was not sent to a replica: it is not one of the commands the catalog knows as reads, and a replica would refuse the write or lose it.',
        ];
        yield 'a command beyond the prefix' => [
            static fn(): Throwable => CommandNotAllowedException::reachesBeyondThePrefix('FLUSHDB'),
            RedisCode::CommandNotAllowed,
            ConfigurationFailure::class,
            '[RD_4762] "FLUSHDB" was not sent: it reaches every key of the database, beyond the key prefix (ADR-015).',
        ];
        yield 'keys the client cannot find' => [
            static fn(): Throwable => KeysUnknownException::withoutMarks('JSON.GET'),
            RedisCode::KeysUnknown,
            ConfigurationFailure::class,
            '[RD_4704] "JSON.GET" was not sent: the catalog does not know its keys and no argument is marked as one; mark them with Key, so the key prefix reaches them.',
        ];
        yield 'option' => [
            static fn(): Throwable => InvalidOptionException::limitBelowOne('depth'),
            RedisCode::OptionInvalid,
            ConfigurationFailure::class,
            '[RD_4603] The parser limit "depth" must be at least 1.',
        ];
        $configuration = [
            'DSN without a scheme' => [static fn(): Throwable => MalformedDsnException::withoutScheme(), RedisCode::DsnMalformed, 'A DSN starts with a scheme followed by "://" and has no fragment.' . self::GRAMMAR],
            'db parameter on a node' => [static fn(): Throwable => MalformedDsnException::databaseParameterOnNode(), RedisCode::DsnMalformed, 'A node or Sentinel DSN takes the database from its path, not from the "db" parameter.' . self::GRAMMAR],
            'node address' => [static fn(): Throwable => MalformedDsnException::nodeAddress(), RedisCode::DsnMalformed, 'A node DSN names one host, an optional port and an optional database number as its path.' . self::GRAMMAR],
            'cluster address' => [static fn(): Throwable => MalformedDsnException::clusterAddress(), RedisCode::DsnMalformed, 'A cluster DSN names its seeds, separated by commas, and no path: a cluster serves database 0.' . self::GRAMMAR],
            'Sentinel address' => [static fn(): Throwable => MalformedDsnException::sentinelAddress(), RedisCode::DsnMalformed, 'A Sentinel DSN names its Sentinels, separated by commas, then the service and an optional database number as its path.' . self::GRAMMAR],
            'Sentinel credentials outside Sentinel' => [static fn(): Throwable => MalformedDsnException::sentinelCredentialsOutsideSentinel(), RedisCode::DsnMalformed, 'The "sentinel_username" and "sentinel_password" parameters belong to a Sentinel DSN.' . self::GRAMMAR],
            'db parameter not a number' => [static fn(): Throwable => MalformedDsnException::databaseNotANumber(), RedisCode::DsnMalformed, 'The "db" parameter of a unix DSN is a database number.' . self::GRAMMAR],
            'parameter repeated or empty' => [static fn(): Throwable => MalformedDsnException::parameterRepeatedOrEmpty(), RedisCode::DsnMalformed, 'Each DSN parameter appears once and has a value.' . self::GRAMMAR],
            'no Sentinel knows the service' => [static fn(): Throwable => SentinelMasterUnknownException::byEverySentinel(), RedisCode::SentinelMasterUnknown, 'Every Sentinel that answered knows no primary of the configured service.'],
            'scheme' => [static fn(): Throwable => UnsupportedSchemeException::notSupported(), RedisCode::DsnSchemeUnsupported, 'A DSN scheme is "redis", "rediss", "redis+sentinel", "rediss+sentinel", "redis+cluster", "rediss+cluster" or "unix".'],
            'parameter outside the list' => [static fn(): Throwable => UnknownParameterException::notInGrammar(), RedisCode::DsnParameterUnknown, 'A DSN parameter is not in the closed list of SPEC-001 §10.3.'],
            'parameter of a later milestone' => [static fn(): Throwable => UnknownParameterException::notYetSupported(), RedisCode::DsnParameterUnknown, 'A DSN parameter belongs to a feature of a later milestone (SPEC-001 §18), which this version does not have yet.'],
            'time budget' => [static fn(): Throwable => InvalidOptionException::budgetOutOfRange('connectMs'), RedisCode::OptionInvalid, 'The time budget "connectMs" is a whole number of milliseconds from 1 to 86400000.'],
            'deadline' => [static fn(): Throwable => InvalidOptionException::deadlineOutOfRange(), RedisCode::OptionInvalid, 'A deadline is a whole number of milliseconds from 0 to 1000000000000; Deadline::none() waits without one.'],
            'milliseconds parameter' => [static fn(): Throwable => InvalidOptionException::notMilliseconds('read_timeout'), RedisCode::OptionInvalid, 'The DSN parameter "read_timeout" is a whole number of milliseconds from 1 to 86400000.'],
            'choice parameter' => [static fn(): Throwable => InvalidOptionException::notAChoice('protocol'), RedisCode::OptionInvalid, 'The DSN parameter "protocol" takes one of the values SPEC-001 §10.3 lists for it.'],
            'database' => [static fn(): Throwable => InvalidOptionException::databaseBelowZero(), RedisCode::OptionInvalid, 'A database number is at least 0.'],
            'client name' => [static fn(): Throwable => InvalidOptionException::clientNameNotPrintable(), RedisCode::OptionInvalid, 'A client name has 1 to 128 printable ASCII characters and no space.'],
            'TLS verification' => [static fn(): Throwable => InvalidOptionException::tlsVerificationRequired(), RedisCode::OptionInvalid, 'TLS peer and host name verification cannot be disabled.'],
            'TLS version' => [static fn(): Throwable => InvalidOptionException::tlsVersionUnknown(), RedisCode::OptionInvalid, 'The minimum TLS version is "1.2" or "1.3".'],
            'user name' => [static fn(): Throwable => InvalidOptionException::usernameEmpty(), RedisCode::OptionInvalid, 'Credentials need a user name that is not empty; the server\'s own is "default".'],
            'host' => [static fn(): Throwable => InvalidOptionException::hostInvalid(), RedisCode::OptionInvalid, 'An endpoint host is an IP address or a host name.'],
            'port' => [static fn(): Throwable => InvalidOptionException::portOutOfRange(), RedisCode::OptionInvalid, 'An endpoint port is from 1 to 65535.'],
            'socket path' => [static fn(): Throwable => InvalidOptionException::socketPathInvalid(), RedisCode::OptionInvalid, 'A Unix socket path is absolute and holds no control character.'],
            'service name' => [static fn(): Throwable => InvalidOptionException::serviceNameInvalid(), RedisCode::OptionInvalid, 'A Sentinel service name is not empty and holds no control character.'],
            'no Sentinel' => [static fn(): Throwable => InvalidOptionException::noSentinel(), RedisCode::OptionInvalid, 'A Sentinel service names at least one Sentinel to ask for its primary.'],
            'no seed' => [static fn(): Throwable => InvalidOptionException::noSeed(), RedisCode::OptionInvalid, 'A cluster is named by at least one of its nodes, a seed.'],
            'keys in several slots' => [static fn(): Throwable => KeysSpanSlotsException::inOneCommand('MSET', [1, 2]), RedisCode::KeysSpanSlots, '"MSET" was not sent: its keys hash to different slots of the cluster; give them one hash tag, such as {cart:42}.'],
            'a transaction in several slots' => [static fn(): Throwable => KeysSpanSlotsException::inATransaction([1, 2]), RedisCode::KeysSpanSlots, 'The transaction was not sent: its keys hash to different slots of the cluster; give them one hash tag, such as {cart:42}.'],
            'zone' => [static fn(): Throwable => InvalidOptionException::zoneInvalid(), RedisCode::OptionInvalid, 'An availability zone holds no control character.'],
            'node zone' => [static fn(): Throwable => InvalidOptionException::nodeZoneInvalid(), RedisCode::OptionInvalid, 'The zones of the nodes are a list from a node\'s "host:port" to its zone, which is not empty and holds no control character.'],
            'endpoint not a node' => [static fn(): Throwable => InvalidOptionException::endpointNotANode(), RedisCode::OptionInvalid, 'A connection reaches one node: the client asks the Sentinels for the node of a Sentinel service before it connects.'],
            'retry attempts' => [static fn(): Throwable => InvalidOptionException::attemptsOutOfRange(), RedisCode::OptionInvalid, 'A retry policy makes from 1 to 100 attempts, the first one included.'],
            'back-off' => [static fn(): Throwable => InvalidOptionException::backOffOutOfRange(), RedisCode::OptionInvalid, 'A back-off delay is a whole number of milliseconds from 0 to 86400000, and the first delay is not longer than the longest.'],
            'TLS over a socket' => [static fn(): Throwable => ConflictingOptionsException::tlsOverUnixSocket(), RedisCode::OptionsConflict, 'A Unix socket does not use TLS: turn TLS off or connect over TCP.'],
            'preference without a zone' => [static fn(): Throwable => ConflictingOptionsException::preferenceWithoutZone(), RedisCode::OptionsConflict, 'A read preference by zone compares each node\'s zone with the client\'s: set the option zone too.'],
            'replicas of one node' => [static fn(): Throwable => ConflictingOptionsException::replicasOfOneNode(), RedisCode::OptionsConflict, 'A client of one node has no replicas to find: name a Sentinel service or a cluster, or prefer replicas instead of requiring them.'],
            'key without certificate' => [static fn(): Throwable => ConflictingOptionsException::keyWithoutCertificate(), RedisCode::OptionsConflict, 'A TLS client key needs the certificate it belongs to: set the certificate file too.'],
            'TLS files while off' => [static fn(): Throwable => ConflictingOptionsException::tlsFilesWhileOff(), RedisCode::OptionsConflict, 'TLS files or a server name are set while TLS is off: enable TLS or remove them.'],
            'TLS without openssl' => [static fn(): Throwable => TlsUnavailableException::opensslMissing(), RedisCode::TlsUnavailable, 'TLS was asked for (rediss or the TLS options) and the openssl extension is not loaded. Enable ext-openssl or connect without TLS.'],
            'prefix too long' => [static fn(): Throwable => InvalidPrefixException::tooLong(), RedisCode::PrefixInvalid, 'A key prefix has at most 256 bytes.'],
            'prefix not printable' => [static fn(): Throwable => InvalidPrefixException::notPrintable(), RedisCode::PrefixInvalid, 'A key prefix holds no whitespace and no control character.'],
            'illegal transition' => [
                static fn(): Throwable => IllegalConnectionStateException::forbidden(ConnectionState::Poisoned, ConnectionEvent::Sent),
                RedisCode::IllegalConnectionState,
                'A connection in the state "Poisoned" cannot take the event "Sent" (SPEC-001 §6.1). This is a defect of the client: please report it with the stack trace.',
            ],
        ];
        foreach ($configuration as $name => [$build, $code, $text]) {
            yield 'configuration: ' . $name => [$build, $code, ConfigurationFailure::class, '[RD_' . $code->value . '] ' . $text];
        }

        $diagnostics = self::diagnostics();
        $exchange = [
            'refused' => [static fn(): Throwable => ConnectionRefusedException::byNode($diagnostics), RedisCode::ConnectionRefused, RuntimeFailure::class, 'The node refused the connection, or no socket exists at its path; nothing was sent.'],
            'unresolved' => [static fn(): Throwable => HostUnresolvedException::byResolver($diagnostics), RedisCode::HostUnresolved, RuntimeFailure::class, 'The node\'s host name did not resolve to an address; nothing was sent.'],
            'connect timed out' => [static fn(): Throwable => ConnectTimedOutException::withinBudget($diagnostics), RedisCode::ConnectTimedOut, DeadlineFailure::class, 'The connection was not established within the connect budget; nothing was sent.'],
            'TLS handshake' => [static fn(): Throwable => TlsHandshakeFailedException::withNode($diagnostics), RedisCode::TlsHandshakeFailed, RuntimeFailure::class, 'The TLS handshake with the node failed: its certificate, its name or the protocol version was refused; nothing was sent.'],
            'redirect limit' => [static fn(): Throwable => RedirectLimitExceededException::afterFive($diagnostics), RedisCode::RedirectLimitExceeded, RuntimeFailure::class, 'The cluster redirected one operation more than 5 times: its slots are still moving.'],
            'no replica' => [static fn(): Throwable => NoReplicaAvailableException::ofThePrimary($diagnostics), RedisCode::NoReplicaAvailable, RuntimeFailure::class, 'The read preference Replica has no replica that is available: none is healthy, or none answered.'],
            'no node in the zone' => [static fn(): Throwable => NoReplicaAvailableException::inTheZone($diagnostics), RedisCode::NoReplicaAvailable, RuntimeFailure::class, "The read preference SameZoneOnly has no node available in the client's zone: none is healthy there, or none answered."],
            'slot unassigned' => [static fn(): Throwable => SlotUnassignedException::afterRefresh($diagnostics), RedisCode::SlotUnassigned, RuntimeFailure::class, 'No node serves the slot of the keys, even after the slot map was read again: the cluster is missing slots.'],
            'topology unavailable' => [static fn(): Throwable => TopologyUnavailableException::noNodeAnswered($diagnostics), RedisCode::TopologyUnavailable, RuntimeFailure::class, 'No seed or known node of the cluster answered: the client has no slot map.'],
            'no Sentinel answered' => [static fn(): Throwable => SentinelUnreachableException::noneAnswered($diagnostics), RedisCode::SentinelUnreachable, RuntimeFailure::class, 'No Sentinel answered: Redis Sentinel is unreachable.'],
            'role of the node' => [static fn(): Throwable => RoleMismatchException::notPrimary($diagnostics), RedisCode::RoleMismatch, RuntimeFailure::class, 'The node the Sentinels named did not answer ROLE as a primary before the deadline.'],
            'role of a replica' => [static fn(): Throwable => RoleMismatchException::notReplica($diagnostics), RedisCode::RoleMismatch, RuntimeFailure::class, 'The node the Sentinels named as a replica did not answer ROLE as one that holds a whole copy of its primary\'s data.'],
            'write timed out' => [static fn(): Throwable => WriteTimedOutException::withinBudget($diagnostics), RedisCode::WriteTimedOut, DeadlineFailure::class, 'The node did not take the commands\' bytes within the read budget; the connection is discarded.'],
            'read timed out' => [static fn(): Throwable => ReadTimedOutException::withinBudget($diagnostics), RedisCode::ReadTimedOut, DeadlineFailure::class, 'No complete reply arrived within the read budget; the connection is discarded.'],
            'closed by peer' => [static fn(): Throwable => ClosedByPeerException::whileReplyDue($diagnostics), RedisCode::ClosedByPeer, RuntimeFailure::class, 'The node closed the connection while a reply was due; the connection is discarded.'],
            'reset' => [static fn(): Throwable => ConnectionResetException::whileExchanging($diagnostics), RedisCode::ConnectionReset, RuntimeFailure::class, 'The connection was reset or broken during the exchange; the connection is discarded.'],
            'operation deadline' => [static fn(): Throwable => OperationDeadlineExceededException::beforeItEnded($diagnostics), RedisCode::OperationDeadlineExceeded, DeadlineFailure::class, 'The operation did not finish within its deadline; the connection is discarded.'],
            'stale reply to RESET' => [static fn(): Throwable => UnexpectedReplyException::toReset($diagnostics), RedisCode::UnexpectedReply, RuntimeFailure::class, 'A reused connection answered RESET with another reply: it still held bytes of an earlier exchange, so it is discarded unread.'],
            'HELLO out of step' => [static fn(): Throwable => UnexpectedReplyException::toHello($diagnostics), RedisCode::UnexpectedReply, RuntimeFailure::class, 'The server answered HELLO 3 with neither its map nor an error: the connection is out of step with its replies, so it is discarded unread.'],
            'key outside the prefix' => [static fn(): Throwable => UnexpectedReplyException::keyOutsideThePrefix($diagnostics), RedisCode::UnexpectedReply, RuntimeFailure::class, 'A key in the reply lacks the key prefix: the reply names a key the client never asked about.'],
            'another shape' => [static fn(): Throwable => UnexpectedReplyException::ofAnotherShape($diagnostics), RedisCode::UnexpectedReply, RuntimeFailure::class, 'The reply has another shape than the command documents, which the typed method cannot read.'],
        ];
        foreach ($exchange as $name => [$build, $code, $family, $text]) {
            yield 'exchange: ' . $name => [$build, $code, $family, '[RD_' . $code->value . '] ' . $text];
        }

        $server = [
            'ServerError' => [static fn(): Throwable => ServerErrorException::byServer($diagnostics), RedisCode::ServerError, RuntimeFailure::class, 'The server answered with an error that SPEC-001 §9.2 does not map; its words are in the diagnostics.'],
            'CommandRejected' => [static fn(): Throwable => CommandRejectedException::byServer($diagnostics), RedisCode::CommandRejected, ConfigurationFailure::class, 'The server would not run the command as written: unknown, with the wrong number of arguments, a syntax error, or a value out of its range.'],
            'WrongType' => [static fn(): Throwable => WrongTypeException::byServer($diagnostics), RedisCode::WrongType, ConfigurationFailure::class, 'The key holds a value of another type than the command works on.'],
            'NotAuthenticated' => [static fn(): Throwable => NotAuthenticatedException::byServer($diagnostics), RedisCode::NotAuthenticated, ConfigurationFailure::class, 'The server requires authentication before this command: configure the credentials.'],
            'WrongCredentials' => [static fn(): Throwable => WrongCredentialsException::byServer($diagnostics), RedisCode::WrongCredentials, ConfigurationFailure::class, 'The server refused the user name and password, or the user is disabled.'],
            'PermissionDenied' => [static fn(): Throwable => NoPermissionException::byServer($diagnostics), RedisCode::PermissionDenied, ConfigurationFailure::class, 'The user may not run this command or touch these keys or channels (ACL).'],
            'OutOfMemory' => [static fn(): Throwable => ServerOutOfMemoryException::byServer($diagnostics), RedisCode::OutOfMemory, RuntimeFailure::class, 'The server is out of memory under its maxmemory policy and refused a write.'],
            'MaxClientsReached' => [static fn(): Throwable => MaxClientsReachedException::byServer($diagnostics), RedisCode::MaxClientsReached, RuntimeFailure::class, 'The server has as many clients as its maxclients setting allows.'],
            'ServerLoading' => [static fn(): Throwable => ServerLoadingException::byServer($diagnostics), RedisCode::ServerLoading, RuntimeFailure::class, 'The server is still loading its dataset into memory.'],
            'ScriptBusy' => [static fn(): Throwable => ScriptBusyException::byServer($diagnostics), RedisCode::ScriptBusy, RuntimeFailure::class, 'The server is busy running a script or a function and answers no other command.'],
            'ReadOnlyReplica' => [static fn(): Throwable => ReadOnlyReplicaException::byServer($diagnostics), RedisCode::ReadOnlyReplica, RuntimeFailure::class, 'The node is a read-only replica and refused a write.'],
            'MasterDown' => [static fn(): Throwable => MasterDownException::byServer($diagnostics), RedisCode::MasterDown, RuntimeFailure::class, 'The replica lost its link with the primary and does not serve stale data.'],
            'ClusterDown' => [static fn(): Throwable => ClusterDownException::byServer($diagnostics), RedisCode::ClusterDown, RuntimeFailure::class, 'The cluster is down: not every hash slot is served.'],
            'TryAgain' => [static fn(): Throwable => TryAgainException::byServer($diagnostics), RedisCode::TryAgain, RuntimeFailure::class, 'A multi-key command met keys in the middle of a resharding; try again.'],
            'CrossSlot' => [static fn(): Throwable => CrossSlotException::byServer($diagnostics), RedisCode::CrossSlot, ConfigurationFailure::class, 'The keys of the command hash to different slots, which a cluster does not allow in one command.'],
            'PersistenceFailed' => [static fn(): Throwable => PersistenceFailedException::byServer($diagnostics), RedisCode::PersistenceFailed, RuntimeFailure::class, 'The server refuses writes because it could not save its snapshot to disk.'],
            'NotEnoughReplicas' => [static fn(): Throwable => NotEnoughReplicasException::byServer($diagnostics), RedisCode::NotEnoughReplicas, RuntimeFailure::class, 'The server refuses writes: fewer replicas acknowledge than min-replicas-to-write asks.'],
            'ScriptNotFound' => [static fn(): Throwable => ScriptNotFoundException::byServer($diagnostics), RedisCode::ScriptNotFound, ConfigurationFailure::class, 'The server has no script with this SHA1; run it through Script, which loads it.'],
            'TransactionDiscarded' => [static fn(): Throwable => TransactionDiscardedException::byServer($diagnostics), RedisCode::TransactionDiscarded, ConfigurationFailure::class, 'The server discarded the transaction because a queued command was refused.'],
            'GroupExists' => [static fn(): Throwable => GroupExistsException::byServer($diagnostics), RedisCode::GroupExists, ConfigurationFailure::class, 'A consumer group of this name already exists on the stream.'],
            'GroupNotFound' => [static fn(): Throwable => GroupNotFoundException::byServer($diagnostics), RedisCode::GroupNotFound, ConfigurationFailure::class, 'The stream or its consumer group does not exist.'],
            'KeyExists' => [static fn(): Throwable => KeyExistsException::byServer($diagnostics), RedisCode::KeyExists, ConfigurationFailure::class, 'The target key already exists and the command does not replace it.'],
            'ProtocolUnsupported' => [static fn(): Throwable => ProtocolUnsupportedException::byServer($diagnostics), RedisCode::ProtocolUnsupported, ConfigurationFailure::class, 'The server does not speak the protocol version asked for.'],
            'ProtectedMode' => [static fn(): Throwable => ProtectedModeException::byServer($diagnostics), RedisCode::ProtectedMode, ConfigurationFailure::class, 'The server is in protected mode: it takes connections only from its loopback interface until the default user has a password. Set a password, or open the server to this client\'s network on purpose.'],
            'Resp3Unavailable' => [static fn(): Throwable => Resp3UnavailableException::byServer($diagnostics), RedisCode::Resp3Unavailable, ConfigurationFailure::class, 'RESP3 is required, and the server cannot switch to it.'],
            'ClusterRedirectUnexpected' => [static fn(): Throwable => ClusterRedirectUnexpectedException::byServer($diagnostics), RedisCode::ClusterRedirectUnexpected, ConfigurationFailure::class, 'The server redirected the command to another cluster node, and this client is not configured for a cluster.'],
        ];
        foreach ($server as $name => [$build, $code, $family, $text]) {
            yield 'server: ' . $name => [$build, $code, $family, '[RD_' . $code->value . '] ' . $text];
        }
    }

    #[Test]
    public function everyFailureOfAnExchangeCarriesItsDiagnostics(): void
    {
        $diagnostics = self::diagnostics();
        $failures = [
            ConnectionRefusedException::byNode($diagnostics)->diagnostics,
            HostUnresolvedException::byResolver($diagnostics)->diagnostics,
            ConnectTimedOutException::withinBudget($diagnostics)->diagnostics,
            TlsHandshakeFailedException::withNode($diagnostics)->diagnostics,
            SentinelUnreachableException::noneAnswered($diagnostics)->diagnostics,
            RedirectLimitExceededException::afterFive($diagnostics)->diagnostics,
            NoReplicaAvailableException::ofThePrimary($diagnostics)->diagnostics,
            NoReplicaAvailableException::inTheZone($diagnostics)->diagnostics,
            SlotUnassignedException::afterRefresh($diagnostics)->diagnostics,
            TopologyUnavailableException::noNodeAnswered($diagnostics)->diagnostics,
            RoleMismatchException::notPrimary($diagnostics)->diagnostics,
            RoleMismatchException::notReplica($diagnostics)->diagnostics,
            WriteTimedOutException::withinBudget($diagnostics)->diagnostics,
            ReadTimedOutException::withinBudget($diagnostics)->diagnostics,
            ClosedByPeerException::whileReplyDue($diagnostics)->diagnostics,
            ConnectionResetException::whileExchanging($diagnostics)->diagnostics,
            OperationDeadlineExceededException::beforeItEnded($diagnostics)->diagnostics,
            UnexpectedReplyException::toReset($diagnostics)->diagnostics,
            UnexpectedReplyException::toHello($diagnostics)->diagnostics,
            UnexpectedReplyException::keyOutsideThePrefix($diagnostics)->diagnostics,
            UnexpectedReplyException::ofAnotherShape($diagnostics)->diagnostics,
            ServerErrorException::byServer($diagnostics)->diagnostics,
            CommandRejectedException::byServer($diagnostics)->diagnostics,
            WrongTypeException::byServer($diagnostics)->diagnostics,
            NotAuthenticatedException::byServer($diagnostics)->diagnostics,
            WrongCredentialsException::byServer($diagnostics)->diagnostics,
            NoPermissionException::byServer($diagnostics)->diagnostics,
            ServerOutOfMemoryException::byServer($diagnostics)->diagnostics,
            MaxClientsReachedException::byServer($diagnostics)->diagnostics,
            ServerLoadingException::byServer($diagnostics)->diagnostics,
            ScriptBusyException::byServer($diagnostics)->diagnostics,
            ReadOnlyReplicaException::byServer($diagnostics)->diagnostics,
            MasterDownException::byServer($diagnostics)->diagnostics,
            ClusterDownException::byServer($diagnostics)->diagnostics,
            TryAgainException::byServer($diagnostics)->diagnostics,
            CrossSlotException::byServer($diagnostics)->diagnostics,
            PersistenceFailedException::byServer($diagnostics)->diagnostics,
            NotEnoughReplicasException::byServer($diagnostics)->diagnostics,
            ScriptNotFoundException::byServer($diagnostics)->diagnostics,
            TransactionDiscardedException::byServer($diagnostics)->diagnostics,
            GroupExistsException::byServer($diagnostics)->diagnostics,
            GroupNotFoundException::byServer($diagnostics)->diagnostics,
            KeyExistsException::byServer($diagnostics)->diagnostics,
            ProtocolUnsupportedException::byServer($diagnostics)->diagnostics,
            ProtectedModeException::byServer($diagnostics)->diagnostics,
            Resp3UnavailableException::byServer($diagnostics)->diagnostics,
            ClusterRedirectUnexpectedException::byServer($diagnostics)->diagnostics,
        ];

        foreach ($failures as $carried) {
            self::assertSame($diagnostics, $carried);
        }
    }

    private static function diagnostics(): Diagnostics
    {
        return new Diagnostics(node: '127.0.0.1:6379', phase: Phase::Read, execution: Execution::Unknown, command: 'GET');
    }

    /**
     * @param Closure(): Throwable $build
     * @param class-string<Throwable> $family
     */
    #[Test]
    #[DataProvider('exceptions')]
    public function carriesItsCodeFamilyAndMessage(Closure $build, RedisCode $code, string $family, string $message): void
    {
        $exception = $build();

        self::assertInstanceOf(RedisException::class, $exception);
        self::assertInstanceOf($family, $exception);
        self::assertSame($code, $exception->errorCode);
        self::assertSame($message, $exception->getMessage());
        self::assertSame(__FILE__, $exception->getFile(), 'the line that called the named constructor');
    }

    #[Test]
    public function carriesTheDataOfTheFailureInTypedProperties(): void
    {
        self::assertSame(42, MalformedFrameException::nullWithContent(42)->offset);
        self::assertSame(1024, ReplyLimitExceededException::bulkTooLarge(1024)->maximum);

        $illegal = IllegalConnectionStateException::forbidden(ConnectionState::Ready, ConnectionEvent::Replied);
        self::assertSame([ConnectionState::Ready, ConnectionEvent::Replied], [$illegal->state, $illegal->event]);
    }

    #[Test]
    #[TestWith(['bulkBytes'])]
    #[TestWith(['lineBytes'])]
    #[TestWith(['aggregateElements'])]
    #[TestWith(['depth'])]
    public function refusesALimitBelowOne(string $limit): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage("[RD_4603] The parser limit \"{$limit}\" must be at least 1.");

        new ParserLimits(...[$limit => 0]);
    }

    #[Test]
    public function keepsTheDocumentedDefaultLimits(): void
    {
        $limits = new ParserLimits();
        $smallest = new ParserLimits(bulkBytes: 1, lineBytes: 1, aggregateElements: 1, depth: 1);

        self::assertSame([536_870_912, 65_536, 16_777_216, 64], [$limits->bulkBytes, $limits->lineBytes, $limits->aggregateElements, $limits->depth]);
        self::assertSame([1, 1, 1, 1], [$smallest->bulkBytes, $smallest->lineBytes, $smallest->aggregateElements, $smallest->depth]);
    }

    #[Test]
    public function numbersEveryCodeInsideTheBlock(): void
    {
        self::assertSame('RD', RedisCode::prefix());
        self::assertSame([4600, 4799], [RedisCode::block()->first, RedisCode::block()->last]);
        foreach (RedisCode::cases() as $code) {
            self::assertGreaterThanOrEqual(4600, $code->value, $code->name);
            self::assertLessThanOrEqual(4799, $code->value, $code->name);
        }
    }

    #[Test]
    #[TestWith(['redis', ServerFamily::Redis])]
    #[TestWith(['valkey', ServerFamily::Valkey])]
    #[TestWith(['Valkey', ServerFamily::Valkey])]
    #[TestWith(['VALKEY', ServerFamily::Valkey])]
    #[TestWith(['keydb', ServerFamily::Redis])]
    #[TestWith(['', ServerFamily::Redis])]
    public function readsTheFamilyFromTheHelloReply(string $server, ServerFamily $family): void
    {
        self::assertSame($family, ServerFamily::fromHello($server));
    }
}
