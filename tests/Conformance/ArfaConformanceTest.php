<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Conformance;

use JsonException;
use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\Conflict;
use KaririCode\Contract\Exception\DeadlineExceeded;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\PermissionDenied;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\ResourceExhausted;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Unauthenticated;
use KaririCode\Contract\Exception\Validation;
use KaririCode\Exception\Category;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Diagnostics;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Executable checks of the ARFA 1.3 and Spec 4.8.1 rules the package
 * claims, so conformance is measured rather than asserted in prose.
 */
#[CoversNothing]
final class ArfaConformanceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    private const string SOURCE_NAMESPACE = 'KaririCode\\Redis\\';

    private const int ERROR_CODE_MIN = 4600;

    private const int ERROR_CODE_MAX = 4799;

    private const string GENERATED = 'Core/Catalog/Generated/';

    private const array FAMILIES = [
        Validation::class, NotFound::class, Configuration::class, Protocol::class, Conflict::class, DeadlineExceeded::class,
        ResourceExhausted::class, PermissionDenied::class, Unauthenticated::class, Runtime::class,
    ];

    /** The concrete exceptions of the package, each built by named constructors only. */
    private const array EXCEPTIONS = [
        'ArgumentRefusedException', 'ClosedByPeerException', 'ClusterDownException', 'ClusterRedirectUnexpectedException',
        'CommandNotAllowedException', 'CommandRejectedException', 'ConflictingOptionsException', 'ConnectTimedOutException',
        'ConnectionRefusedException', 'ConnectionResetException', 'CrossSlotException', 'GroupExistsException',
        'GroupNotFoundException', 'HostUnresolvedException', 'IllegalConnectionStateException', 'InvalidCommandNameException',
        'InvalidOptionException', 'InvalidPrefixException', 'KeyExistsException', 'KeysSpanSlotsException', 'KeysUnknownException', 'MalformedDsnException',
        'MalformedFrameException', 'MasterDownException', 'MaxClientsReachedException', 'NoPermissionException',
        'NoReplicaAvailableException', 'NotAuthenticatedException', 'NotEnoughReplicasException', 'OperationDeadlineExceededException',
        'PartialClusterExchangeException', 'PersistenceFailedException', 'ProtectedModeException', 'ProtocolUnsupportedException', 'ReadOnlyReplicaException',
        'ReadTimedOutException', 'RedirectLimitExceededException', 'ReplyLimitExceededException', 'Resp3UnavailableException', 'RoleMismatchException',
        'ScriptBusyException', 'ScriptNotFoundException', 'SentinelMasterUnknownException', 'SentinelUnreachableException',
        'ServerErrorException', 'ServerLoadingException', 'ServerOutOfMemoryException', 'SlotUnassignedException',
        'TlsHandshakeFailedException', 'TlsUnavailableException', 'TopologyUnavailableException', 'TransactionDiscardedException', 'TryAgainException',
        'UnexpectedReplyException', 'UnknownParameterException', 'UnsupportedSchemeException', 'WriteTimedOutException',
        'WrongCredentialsException', 'WrongTypeException',
    ];

    /**
     * Spec 4.8.1 §12: values and services keep no mutable state, except the
     * parser, which holds the unread bytes of the one connection that owns
     * it, its open aggregates (ADR-005, ADR-008), the catalog's memo of
     * specifications, built deterministically from constants (ADR-006), the
     * transports: the socket a stream transport owns, and the script and the
     * bytes written of a recorded one (ADR-003), and the connection: its
     * state, transport, parser, owner process and server, and the bytes of
     * the exchange in progress (ADR-008), and the routers: the primary and
     * the Sentinels the Sentinel router found, and the slot map of the
     * cluster router, its connection to each node, when it read the map and
     * the redirects of the attempt in progress (ADR-010, ADR-011), and, for
     * the reads from replicas (ADR-013), the replicas the Sentinels named,
     * when, its connection to each and whether they may have changed, the
     * node that answers the reads of each shard or service, the nodes that
     * failed a moment ago and whether a transaction that watches keys is
     * open. The client's configuration is set once more, on the copy that
     * `withReadPreference()` returns, before the copy has a caller.
     */
    private const array MUTABLE_STATE = [
        'KaririCode\Redis\Client::$config',
        'KaririCode\Redis\Core\Catalog\CommandCatalog::$built',
        'KaririCode\Redis\Core\Connection\Connection::$attempt',
        'KaririCode\Redis\Core\Connection\Connection::$lifecycle',
        'KaririCode\Redis\Core\Connection\Connection::$opens',
        'KaririCode\Redis\Core\Connection\Connection::$owner',
        'KaririCode\Redis\Core\Connection\Connection::$parser',
        'KaririCode\Redis\Core\Connection\Connection::$pending',
        'KaririCode\Redis\Core\Connection\Connection::$received',
        'KaririCode\Redis\Core\Connection\Connection::$reusable',
        'KaririCode\Redis\Core\Connection\Connection::$role',
        'KaririCode\Redis\Core\Connection\Connection::$server',
        'KaririCode\Redis\Core\Connection\Connection::$transport',
        'KaririCode\Redis\Core\Connection\Connection::$written',
        'KaririCode\Redis\Core\Connection\RecordedTransport::$closedByPeer',
        'KaririCode\Redis\Core\Connection\RecordedTransport::$incoming',
        'KaririCode\Redis\Core\Connection\RecordedTransport::$open',
        'KaririCode\Redis\Core\Connection\RecordedTransport::$opens',
        'KaririCode\Redis\Core\Connection\RecordedTransport::$reuseKeys',
        'KaririCode\Redis\Core\Connection\RecordedTransport::$written',
        'KaririCode\Redis\Core\Connection\ShutdownGuard::$watched',
        'KaririCode\Redis\Core\Connection\StreamTransport::$socket',
        'KaririCode\Redis\Core\Execution\WatchScope::$open',
        'KaririCode\Redis\Core\Protocol\OpenAggregate::$items',
        'KaririCode\Redis\Core\Protocol\OpenAggregate::$remaining',
        'KaririCode\Redis\Core\Protocol\OpenAggregate::$text',
        'KaririCode\Redis\Core\Protocol\Parser::$attributes',
        'KaririCode\Redis\Core\Protocol\Parser::$buffer',
        'KaririCode\Redis\Core\Protocol\Parser::$consumed',
        'KaririCode\Redis\Core\Protocol\Parser::$lineEnd',
        'KaririCode\Redis\Core\Protocol\Parser::$offset',
        'KaririCode\Redis\Core\Protocol\Parser::$stack',
        'KaririCode\Redis\Core\Routing\ClusterRouter::$connections',
        'KaririCode\Redis\Core\Routing\ClusterRouter::$endpoints',
        'KaririCode\Redis\Core\Routing\ClusterRouter::$map',
        'KaririCode\Redis\Core\Routing\ClusterRouter::$moved',
        'KaririCode\Redis\Core\Routing\ClusterRouter::$readAt',
        'KaririCode\Redis\Core\Routing\ClusterRouter::$readers',
        'KaririCode\Redis\Core\Routing\ClusterRouter::$stale',
        'KaririCode\Redis\Core\Routing\ReadOrder::$avoided',
        'KaririCode\Redis\Core\Routing\SentinelRouter::$askedAt',
        'KaririCode\Redis\Core\Routing\SentinelRouter::$nodes',
        'KaririCode\Redis\Core\Routing\SentinelRouter::$primary',
        'KaririCode\Redis\Core\Routing\SentinelRouter::$readers',
        'KaririCode\Redis\Core\Routing\SentinelRouter::$replicas',
        'KaririCode\Redis\Core\Routing\SentinelRouter::$sentinels',
        'KaririCode\Redis\Core\Routing\SentinelRouter::$stale',
    ];

    /** ARFA 1.3 E-003: each backed enum reads values from an external contract. */
    private const array BACKED_ENUMS = [
        'Enum/CommandFlag.php', 'Enum/KeyFlag.php', 'Enum/RequestPolicy.php', 'Enum/ResponsePolicy.php', 'Enum/ServerFamily.php',
        'Exception/RedisCode.php',
    ];

    /** Names a protocol imposes against the rows of §18 on names (E-089), with the reason recorded beside each. */
    private const array IMPOSED_NAMES = [
        'KaririCode\\Redis\\Client::setRange' => 'Redis\'s SETRANGE command names it, and it returns the length',
        'KaririCode\\Redis\\Contract\\StringCommands::setRange' => 'Redis\'s SETRANGE command names it, and it returns the length',
        'KaririCode\\Redis\\Core\\Command\\StringMethods::setRange' => 'Redis\'s SETRANGE command names it, and it returns the length',
    ];

    /** The enums no external contract reads. */
    private const array PURE_ENUMS = [
        'Enum/ConnectionEvent.php', 'Enum/ConnectionState.php', 'Enum/Execution.php', 'Enum/Distinct.php', 'Enum/Flush.php', 'Enum/FrameKind.php', 'Enum/Idempotent.php',
        'Enum/ExpiryOutcome.php', 'Enum/IoFault.php', 'Enum/ListEnd.php', 'Enum/NodeRole.php', 'Enum/Order.php', 'Enum/Overwrite.php', 'Enum/ParseSignal.php', 'Enum/PersistOutcome.php', 'Enum/Phase.php', 'Enum/Placement.php', 'Enum/Protocol.php', 'Enum/ReadPreference.php', 'Enum/ScoreEnd.php',
    ];

    /** Spec 4.8.1 §17: the comment criteria C2 to C5 every type documents. */
    private const array COMMENT_MARKERS = ['Preconditions:', 'Thread-safety:', 'Side effects:', 'Example', 'References:'];

    private const array STABILITY_TAGS = ['@api', '@internal', '@experimental'];

    private const array QUALITY_GATES = ['test', 'test-conformance', 'phpstan', 'psalm', 'cs-check', 'complexity', 'mutation', 'security', 'sbom', 'check'];

    /** Imports from outside the package, and the only places that may use them. */
    private const array IMPORTS = [
        'KaririCode\\Exception' => ['Exception/'],
        'KaririCode\\Contract\\Resilience' => ['Configuration/ClientConfig.php', 'Core/Execution/'],
    ];

    private const int MARKER_WIDTH = 72;

    private const array ADR_SECTIONS = ['## Status', '## Context', '## Decision', '## Consequences'];

    // ── Files ────────────────────────────────────────────────────────────

    #[Test]
    public function everySourceFileIsStrictAndDeclaresExactlyOneNamedType(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            self::assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n", $code, $relative);
            self::assertSame(1, self::namedTypeDeclarations($code), $relative);
            self::assertSame(basename($relative, '.php'), self::reflect($relative)->getShortName(), $relative);
        }
    }

    #[Test]
    public function docblocksMeetTheFiveCommentCriteria(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $doc = (string) self::reflect($relative)->getDocComment();
            $summary = trim((string) preg_replace('#^/\*\*\s*\*\s*#', '', $doc));

            self::assertNotSame('', $doc, $relative . ': C1 role');
            self::assertDoesNotMatchRegularExpression('/^(Represents|This (class|interface|enum|trait)|Class|Interface)\b/', $summary, $relative . ': C1 states a role');

            foreach (self::COMMENT_MARKERS as $marker) {
                self::assertStringContainsString($marker, $doc, $relative);
            }

            $tags = array_filter(self::STABILITY_TAGS, static fn(string $tag): bool => str_contains($doc, $tag));
            self::assertCount(1, $tags, $relative . ': one compatibility tier (§32.3)');
            self::assertDoesNotMatchRegularExpression('/@(package|author|license)\b/', $code, $relative);
        }
    }

    #[Test]
    public function sectionMarkersAreSeventyTwoColumnsWide(): void
    {
        foreach ([...self::sourceFiles(), ...self::phpFiles(self::ROOT . '/tests')] as $relative => $code) {
            foreach (explode("\n", $code) as $number => $line) {
                if (str_starts_with(ltrim($line), '// ─')) {
                    self::assertSame(self::MARKER_WIDTH, mb_strlen(ltrim($line)), sprintf('%s:%d', $relative, $number + 1));
                }
            }
        }
    }

    // ── Types ────────────────────────────────────────────────────────────

    #[Test]
    public function concreteClassesAreFinal(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            if ($type->isInterface() || $type->isEnum() || $type->isTrait() || $type->isAbstract()) {
                continue;
            }

            self::assertTrue($type->isFinal(), $relative);
        }
    }

    #[Test]
    public function valuesAreFinalReadonly(): void
    {
        $values = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            if (str_starts_with($relative, 'ValueObject/') || str_starts_with($relative, 'Configuration/')) {
                ++$values;
                $type = self::reflect($relative);
                self::assertTrue($type->isFinal() && $type->isReadOnly(), $relative);
            }
        }

        self::assertSame(38, $values);
    }

    /**
     * Spec 4.8.1 §18 (E-089): a question returns a bool, a setter returns
     * nothing or itself, a getter or a conversion returns something, and a
     * property named as a boolean holds one, unless a protocol imposes the
     * name, whose reason is written here.
     */
    #[Test]
    public function namesKeepThePromiseOfTheirDeclarationsPerErrataE089(): void
    {
        $named = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);
            $named += self::assertMethodNames($type);

            foreach ($type->getProperties() as $property) {
                if (preg_match('/^(is|has)[A-Z]/', $property->getName()) === 1) {
                    ++$named;
                    self::assertSame('bool', (string) $property->getType(), $type->getName() . '::$' . $property->getName() . ': a boolean name holds a bool');
                }
            }
        }

        self::assertGreaterThan(10, $named, 'the rule saw the names it checks');
        foreach (self::IMPOSED_NAMES as $name => $reason) {
            self::assertTrue(method_exists(...explode('::', $name)), $name . ' is still declared, ' . $reason);
        }
    }

    /** @param ReflectionClass<object> $type */
    private static function assertMethodNames(ReflectionClass $type): int
    {
        $named = 0;

        foreach ($type->getMethods() as $method) {
            $returns = (string) $method->getReturnType();
            $name = $type->getName() . '::' . $method->getName();
            if (isset(self::IMPOSED_NAMES[$name]) || $method->getDeclaringClass()->getName() !== $type->getName()) {
                continue;
            }

            if (preg_match('/^(is|has|can|should|was|needs)[A-Z]/', $method->getName()) === 1) {
                ++$named;
                self::assertSame('bool', $returns, $name . ': a question returns a bool');
            }

            if (preg_match('/^(get|to|as)[A-Z]/', $method->getName()) === 1) {
                ++$named;
                self::assertNotSame('void', $returns, $name . ': a getter or a conversion returns something');
            }

            if (preg_match('/^set[A-Z]/', $method->getName()) === 1) {
                ++$named;
                self::assertContains($returns, ['void', 'self', 'static', $type->getName()], $name . ': a setter returns nothing or itself');
            }
        }

        return $named;
    }

    #[Test]
    public function readonlyClassesDeclareNoPropertyHooksPerErrataE040(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            if (!$type->isReadOnly()) {
                continue;
            }

            foreach ($type->getProperties() as $property) {
                self::assertFalse($property->hasHooks(), $relative . '::$' . $property->getName());
            }

            self::assertSame(1, self::readonlyModifiers($code), $relative . ': readonly repeated inside a readonly class');
        }
    }

    #[Test]
    public function classConstantsAreTyped(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            foreach (self::reflect($relative)->getReflectionConstants() as $constant) {
                if ($constant->isEnumCase()) {
                    continue;
                }

                self::assertTrue($constant->hasType(), $relative . '::' . $constant->getName());
            }
        }
    }

    #[Test]
    public function inheritanceInsideThePackageIsAtMostTwoLevelsDeep(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $depth = 1;

            for ($parent = self::reflect($relative)->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                if (str_starts_with($parent->getName(), self::SOURCE_NAMESPACE)) {
                    ++$depth;
                }
            }

            self::assertLessThanOrEqual(2, $depth, $relative);
        }
    }

    #[Test]
    public function noTypeKeepsMutableStaticState(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            foreach (self::reflect($relative)->getProperties() as $property) {
                self::assertFalse($property->isStatic(), $relative . '::$' . $property->getName());
            }

            self::assertSame(0, preg_match('/^\s*static \$/m', $code), $relative . ': static variable');
        }
    }

    #[Test]
    public function servicesKeepNoMutableStateOutsideTheDocumentedExceptions(): void
    {
        $mutable = [];

        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            if ($type->isInterface() || $type->isEnum() || str_starts_with($relative, 'Exception/')) {
                continue;
            }

            foreach ($type->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $type->getName() && !$property->isReadOnly()) {
                    $mutable[] = $type->getName() . '::$' . $property->getName();
                }
            }
        }

        sort($mutable);
        self::assertSame(self::MUTABLE_STATE, $mutable);
    }

    #[Test]
    public function namesAndMethodsAvoidTheForbiddenPatterns(): void
    {
        $forbiddenMethods = ['toarray', 'fromarray', 'jsonserialize', 'tojson', '__get', '__set', '__isset', '__unset', '__call', '__callstatic'];

        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);
            self::assertDoesNotMatchRegularExpression('/(Interface|Manager|Helper|Util|Utils)\z/', $type->getShortName(), $relative);
            self::assertNotContains('JsonSerializable', $type->getInterfaceNames(), $relative);

            foreach ($type->getMethods() as $method) {
                self::assertNotContains(strtolower($method->getName()), $forbiddenMethods, $relative);
            }
        }
    }

    #[Test]
    public function publicMethodsAreNotAccessors(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            foreach ($type->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $type->getName() || self::implementsOutsideContract($method)) {
                    continue;
                }

                $where = $relative . '::' . $method->getName();
                self::assertFalse(preg_match('/\Aget[A-Z]/', $method->getName()) === 1 && $method->getNumberOfParameters() === 0, $where . ': getter');
                self::assertFalse(preg_match('/\Aset[A-Z]/', $method->getName()) === 1 && $method->getNumberOfParameters() === 1, $where . ': setter');
            }
        }
    }

    #[Test]
    public function regexesAnchorTheEndWithBackslashZ(): void
    {
        $patterns = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            foreach (PhpToken::tokenize($code) as $token) {
                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match("#\\A'/.*/[a-z]*'\\z#s", $token->text) === 1) {
                    ++$patterns;
                    self::assertDoesNotMatchRegularExpression("#\\$/[a-z]*'\\z#", $token->text, $relative);
                }
            }
        }

        self::assertGreaterThan(0, $patterns);
    }

    #[Test]
    public function callSitesWithThreeOrMoreArgumentsNameThem(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        $offenders = [];
        $checked = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            if (str_starts_with($relative, self::GENERATED)) {
                continue;
            }

            $resolver = new NodeTraverser(new NameResolver());
            foreach ($finder->findInstanceOf($resolver->traverse($parser->parse($code) ?? []), Node\Expr\CallLike::class) as $call) {
                if ($call->isFirstClassCallable() || count($call->getArgs()) < 3 || self::isExempt($call)) {
                    continue;
                }

                ++$checked;

                if (self::hasUnnamedArgument($call)) {
                    $offenders[] = sprintf('%s:%d', $relative, $call->getStartLine());
                }
            }
        }

        self::assertGreaterThan(0, $checked);
        self::assertSame([], $offenders, 'Spec 4.8.1 §30: name the arguments of every call with three or more.');
    }

    private static function hasUnnamedArgument(Node\Expr\CallLike $call): bool
    {
        foreach ($call->getArgs() as $argument) {
            if ($argument->name === null && !$argument->unpack) {
                return true;
            }
        }

        return false;
    }

    #[Test]
    public function contractsAreInterfaces(): void
    {
        $checked = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            if (str_starts_with($relative, 'Contract/')) {
                ++$checked;
                self::assertTrue(self::reflect($relative)->isInterface(), $relative);
            }
        }

        self::assertGreaterThanOrEqual(4, $checked, 'the key searches, the transport and the typed command families');
    }

    #[Test]
    public function enumsArePureUnlessAnExternalContractNeedsABackingType(): void
    {
        $checked = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            $name = self::reflect($relative)->getName();

            if (enum_exists($name)) {
                ++$checked;
                $backed = in_array(needle: $relative, haystack: self::BACKED_ENUMS, strict: true);
                self::assertSame($backed, (new \ReflectionEnum($name))->isBacked(), $relative . ': E-003');

                if ($backed) {
                    self::assertStringContainsString('E-003', $code, $relative . ': the justification is written down');
                }
            }
        }

        self::assertSame(count(self::BACKED_ENUMS) + count(self::PURE_ENUMS), $checked);
    }

    #[Test]
    public function everyDirectoryIsANamespaceSegment(): void
    {
        foreach (['src', 'tests'] as $root) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::ROOT . '/' . $root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($iterator as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isDir()) {
                    self::assertMatchesRegularExpression('/\A[A-Z][A-Za-z0-9]*\z/', $entry->getFilename(), $entry->getPathname());
                }
            }
        }
    }

    #[Test]
    public function noDuckTypingOrDebuggingCallsRemain(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            self::assertDoesNotMatchRegularExpression('/\b(method_exists|property_exists|is_callable|call_user_func|error_log|var_dump|print_r|var_export|debug_zval_refcount|eval)\s*\(/', $code, $relative);
        }
    }

    #[Test]
    public function noMethodTakesAnObjectParameter(): void
    {
        $found = [];

        foreach (self::sourceFiles() as $relative => $code) {
            foreach (self::reflect($relative)->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    if ((string) $parameter->getType() === 'object') {
                        $found[] = $method->getDeclaringClass()->getName() . '::' . $method->getName() . '($' . $parameter->getName() . ')';
                    }
                }
            }
        }

        self::assertSame([], $found);
    }

    // ── Errors ───────────────────────────────────────────────────────────

    #[Test]
    public function errorCodesAreUniqueAndInsideTheReservedBlock(): void
    {
        $codes = [];

        foreach (RedisCode::cases() as $case) {
            self::assertGreaterThanOrEqual(self::ERROR_CODE_MIN, $case->value);
            self::assertLessThanOrEqual(self::ERROR_CODE_MAX, $case->value);
            $codes[$case->value] = $case->name;
        }

        self::assertCount(count(RedisCode::cases()), $codes);
        self::assertSame('RD', RedisCode::prefix());
        self::assertSame([self::ERROR_CODE_MIN, self::ERROR_CODE_MAX], [RedisCode::block()->first, RedisCode::block()->last]);
    }

    /** SPEC-001 §9.1 lists every code with its name, in the order of the enum. */
    #[Test]
    public function theSpecificationListsEveryCode(): void
    {
        $specification = self::document('docs/spec/SPEC-001-redis-client.md');
        preg_match_all('/^\| (\d{4}) \| `([A-Za-z][A-Za-z0-9]*)` \|/m', $specification, $rows, PREG_SET_ORDER);
        $documented = array_map(static fn(array $row): array => [(int) $row[1], $row[2]], $rows);
        $declared = array_map(static fn(RedisCode $code): array => [$code->value, $code->name], RedisCode::cases());

        self::assertSame($declared, $documented);
    }

    #[Test]
    public function exceptionsAreBuiltOnlyByTheirNamedConstructors(): void
    {
        foreach (self::sourceFiles() as $relative => $code) {
            foreach (self::EXCEPTIONS as $exception) {
                if ($relative === 'Exception/' . $exception . '.php') {
                    continue;
                }

                self::assertDoesNotMatchRegularExpression('/\bnew\s+' . $exception . '\s*\(/', $code, $relative . ' builds ' . $exception . ' directly');
            }

            self::assertDoesNotMatchRegularExpression('/\bthrow\s+new\s+\\\\?[A-Za-z]*(Exception|Error)\b/', $code, $relative . ': throws an uncoded exception');
        }
    }

    /**
     * kariricode/exception SPEC-001 §4: one final class per failure, built by
     * named constructors whose text states the rule. So each class fixes one
     * code in a private constructor, and no named constructor takes the text
     * from its caller: a `$reason` or `$rule` parameter would turn it back
     * into a constructor that accepts any message.
     */
    #[Test]
    public function eachExceptionIsOneFailureWhoseNamedConstructorsStateTheRule(): void
    {
        foreach (self::EXCEPTIONS as $exception) {
            $relative = 'Exception/' . $exception . '.php';
            $code = self::sourceFiles()[$relative];
            $type = self::reflect($relative);

            preg_match_all('/RedisCode::([A-Z][A-Za-z0-9]*)/', $code, $cases);
            self::assertCount(1, array_unique($cases[1]), $relative . ': one code per class');
            self::assertTrue($type->getConstructor()?->isPrivate() === true && $type->getConstructor()->getDeclaringClass()->getName() === $type->getName(), $relative . ': a private constructor');

            foreach ($type->getMethods(\ReflectionMethod::IS_STATIC | \ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getParameters() as $parameter) {
                    self::assertDoesNotMatchRegularExpression('/\A(reason|rule|message|text|detail|requirement|description)\z/', $parameter->getName(), $relative . '::' . $method->getName() . ': the caller writes the text');
                }
            }
        }
    }

    /**
     * An exception is built where it is thrown, by a named constructor of
     * its class. A method outside the exception classes that returns one (a
     * wrapper over a named constructor) hides the code at the throw site,
     * and PHP records the line where the object is created, so every failure
     * it builds reports the wrapper's line (kariricode/exception SPEC-001
     * §2.1). Context shared by several throw sites comes from a query of the
     * thrower, such as `Parser::position()`.
     */
    #[Test]
    public function exceptionsAreBuiltAtTheThrowSite(): void
    {
        $factories = [];

        foreach (self::sourceFiles() as $relative => $code) {
            if (str_starts_with($relative, 'Exception/')) {
                continue;
            }

            foreach (self::reflect($relative)->getMethods() as $method) {
                $returns = $method->getReturnType();
                if ($returns instanceof \ReflectionNamedType && !$returns->isBuiltin() && is_a($returns->getName(), \Throwable::class, allow_string: true)) {
                    $factories[] = $relative . '::' . $method->getName();
                }
            }

            self::assertDoesNotMatchRegularExpression('/\bthrow\s+(\$this->|self::|static::)/', $code, $relative . ': throws what a method of its own built');
        }

        self::assertSame([], $factories, 'methods outside the exception classes that return an exception');
    }

    #[Test]
    public function everyConcreteExceptionBelongsToExactlyOneContractFamilyAndThePackage(): void
    {
        $checked = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            $type = self::reflect($relative);

            if (!str_starts_with($relative, 'Exception/') || $type->isAbstract() || $type->isEnum() || $type->isInterface()) {
                continue;
            }

            ++$checked;
            $families = array_filter(self::FAMILIES, static fn(string $family): bool => $type->implementsInterface($family));
            $specific = array_filter($families, static fn(string $family): bool => array_filter($families, static fn(string $other): bool => is_subclass_of($other, $family)) === []);
            self::assertCount(1, $specific, $relative);
            self::assertTrue($type->implementsInterface(RedisException::class), $relative);
            $parent = $type->getParentClass();
            self::assertNotFalse($parent, $relative);
            self::assertStringStartsWith('KaririCode\\Exception\\', $parent->getName(), $relative . ': built on a kariricode/exception base');
        }

        self::assertSame(count(self::EXCEPTIONS), $checked);
    }

    /**
     * Specification ADR-001: the family is the answer every edge gives, read
     * by kariricode/exception's `Category::of()`. To the application, Redis
     * is a dependency, so no exception of the package may read as a fault of
     * the application's caller: an edge would answer a 4xx and show the
     * message, and a circuit breaker would not count the failure (ADR-027).
     * Every named constructor is built, so a new one is checked from its
     * first line.
     */
    #[Test]
    public function noExceptionIsAFaultOfTheCaller(): void
    {
        $built = 0;

        foreach (self::EXCEPTIONS as $exception) {
            $type = self::reflect('Exception/' . $exception . '.php');

            foreach ($type->getMethods() as $method) {
                if (!$method->isStatic() || !$method->isPublic() || $method->getDeclaringClass()->getName() !== $type->getName()) {
                    continue;
                }

                $failure = $method->invokeArgs(null, array_map(self::sample(...), $method->getParameters()));
                self::assertInstanceOf(\Throwable::class, $failure);
                $category = Category::of($failure);
                self::assertFalse($category->isClientFault(), $exception . '::' . $method->getName() . ' reads as ' . $category->value);
                ++$built;
            }
        }

        self::assertGreaterThan(count(self::EXCEPTIONS), $built);
    }

    // ── Package metadata and supply chain ────────────────────────────────

    #[Test]
    public function composerDeclaresArfaAsvsAndSpecVersions(): void
    {
        $composer = self::composer();

        self::assertSame(
            ['arfa' => ['version' => '1.3', 'level' => 1], 'asvs' => ['version' => '5.0', 'level' => 2], 'spec' => '4.11.0', 'error-code-range' => 'RD 4600–4799'],
            self::at($composer, 'extra', 'kariricode'),
        );

        // Spec 4.8.1 §31: PHP and the integrator packages; the exceptions
        // are kariricode/exception's, whose families callers catch through
        // kariricode/contract. No runtime dependency beyond them (ADR-002).
        self::assertSame(['php' => '^8.4', 'kariricode/contract' => '^2.16', 'kariricode/exception' => '^3.0'], self::at($composer, 'require'));
        self::assertNull(self::at($composer, 'require-dev'), 'the toolchain comes from devkit.php');
        self::assertSame(['ext-openssl'], array_keys((array) self::at($composer, 'suggest')));
    }

    #[Test]
    public function ecosystemPackagesAreImportedOnlyWhereTheyBelong(): void
    {
        $found = [];
        $imports = 0;

        foreach (self::sourceFiles() as $relative => $code) {
            preg_match_all('/^use ([A-Za-z]+(?:\\\\[A-Za-z]+)*)\\\\[A-Za-z]+(?: as [A-Za-z]+)?;/m', $code, $matches);

            foreach ($matches[1] as $namespace) {
                if (str_starts_with($namespace . '\\', self::SOURCE_NAMESPACE) || !str_contains($namespace, '\\') && in_array(needle: $namespace, haystack: ['Closure', 'Countable', 'Generator', 'IteratorAggregate', 'Throwable'], strict: true)) {
                    continue;
                }

                ++$imports;
                $prefixes = array_filter(array_keys(self::IMPORTS), static fn(string $prefix): bool => $namespace === $prefix || str_starts_with($namespace, $prefix . '\\'));
                $places = $prefixes === [] ? [] : self::IMPORTS[array_values($prefixes)[0]];
                $allowed = array_filter($places, static fn(string $place): bool => str_starts_with($relative, $place));

                if ($allowed === []) {
                    $found[] = $relative . ': ' . $namespace;
                }
            }
        }

        self::assertGreaterThan(0, $imports);
        self::assertSame([], $found, 'the protocol, the catalog and the values depend on nothing outside the package (ADR-002)');
    }

    #[Test]
    public function composerExposesTheQualityGates(): void
    {
        $scripts = self::at(self::composer(), 'scripts');
        self::assertIsArray($scripts);

        foreach (self::QUALITY_GATES as $gate) {
            self::assertArrayHasKey($gate, $scripts, 'composer ' . $gate);
        }
    }

    #[Test]
    public function supplyChainIsPinned(): void
    {
        self::assertDoesNotMatchRegularExpression('#^/?composer\.lock$#m', self::document('.gitignore'), 'composer.lock is committed (§32)');
        self::assertFileExists(self::ROOT . '/devkit.lock');
        $workflows = self::glob('/.github/workflows/*.yml');
        self::assertNotEmpty($workflows);
        $actions = 0;

        foreach ($workflows as $workflow) {
            foreach (self::lines($workflow) as $number => $line) {
                $where = basename($workflow) . ':' . ($number + 1);

                if (preg_match('/^\s*(?:-\s*)?uses:\s*(\S+)/', $line, $match) === 1) {
                    ++$actions;
                    self::assertMatchesRegularExpression('/@[0-9a-f]{40}\z/', $match[1], $where . ': action pinned by commit SHA');
                }
            }
        }

        self::assertGreaterThan(0, $actions);
    }

    // ── Documentation ────────────────────────────────────────────────────

    #[Test]
    public function documentationFollowsTheCanonicalLayout(): void
    {
        $adrs = self::glob('/docs/adr/ADR-*.md');
        self::assertCount(28, $adrs);

        foreach ($adrs as $path) {
            $adr = (string) file_get_contents($path);

            foreach (self::ADR_SECTIONS as $section) {
                self::assertMatchesRegularExpression('/^' . preg_quote($section, '/') . '$/m', $adr, basename($path));
            }
        }

        // Spec §29.4: the record of the declared minor version, QD-V480 for 4.8.x.
        $spec = self::at(self::composer(), 'extra', 'kariricode', 'spec');
        self::assertIsString($spec);
        [$major, $minor] = explode('.', $spec);
        self::assertMatchesRegularExpression('/^- \*\*Status: (PENDING|PASS|FAIL)\*\*/m', self::document(sprintf('docs/quality/QD-V%s%s0-COMPLIANCE.md', $major, $minor)));

        foreach (['## Threat Model', '## ASVS 5.0', '## Supply Chain'] as $section) {
            self::assertStringContainsString($section, self::document('SECURITY.md'));
        }

        self::assertStringContainsString('## [Unreleased]', self::document('CHANGELOG.md'));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return list<string> */
    private static function glob(string $pattern): array
    {
        $paths = glob(self::ROOT . $pattern);

        return $paths === false ? [] : $paths;
    }

    /** @return list<string> */
    private static function lines(string $path): array
    {
        $lines = file($path);

        return $lines === false ? [] : $lines;
    }

    /** @return array<mixed> */
    private static function composer(): array
    {
        try {
            $composer = json_decode(self::document('composer.json'), associative: true, depth: 32, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            self::fail('composer.json is not valid JSON: ' . $error->getMessage());
        }

        self::assertIsArray($composer);

        return $composer;
    }

    private static function at(mixed $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }

    private static function document(string $relative): string
    {
        $path = self::ROOT . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return array<string, string> path relative to src/ => contents */
    private static function sourceFiles(): array
    {
        return self::phpFiles(self::ROOT . '/src');
    }

    /** @return array<string, string> */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $root = (string) realpath($directory);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($files);
        self::assertNotEmpty($files);

        return $files;
    }

    /** @return ReflectionClass<object> */
    private static function reflect(string $relative): ReflectionClass
    {
        $name = self::SOURCE_NAMESPACE . str_replace('/', '\\', substr($relative, 0, -4));
        self::assertTrue(class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name), $name);

        return new ReflectionClass($name);
    }

    /** An argument a named constructor accepts: its default, or a value of its declared type. */
    private static function sample(\ReflectionParameter $parameter): mixed
    {
        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        $type = $parameter->getType();
        $name = $type instanceof \ReflectionNamedType ? $type->getName() : 'mixed';

        if (enum_exists($name)) {
            return (new \ReflectionEnum($name))->getCases()[0]->getValue();
        }

        return match ($name) {
            'int' => 1,
            'string' => 'GET',
            'array' => [1, 2],
            \KaririCode\Redis\Exception\ExchangeFailure::class => \KaririCode\Redis\Exception\ConnectionRefusedException::byNode(new Diagnostics(node: '127.0.0.1:6379', phase: Phase::Connect, execution: Execution::NotSent)),
            Diagnostics::class => new Diagnostics(node: '127.0.0.1:6379', phase: Phase::Read, execution: Execution::Unknown),
            default => self::fail($parameter->getDeclaringFunction()->getName() . '(): no sample for $' . $parameter->getName()),
        };
    }

    private static function namedTypeDeclarations(string $code): int
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn(PhpToken $token): bool => !$token->isIgnorable()));
        $count = 0;

        foreach ($tokens as $index => $token) {
            $declares = $token->is([T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT]);
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if ($declares && $previous?->is([T_DOUBLE_COLON, T_NEW]) !== true && $next?->is(T_STRING) === true) {
                ++$count;
            }
        }

        return $count;
    }

    /** The printf family, whose arguments follow the format, and calls of a callable the caller supplies. */
    /**
     * Spec §30 names the arguments of a call to a function of three or more
     * parameters. A call that passes its extra arguments into a variadic
     * parameter (`sprintf()`, `array_push()`, `Command::of()`) has fewer
     * than three to name, and a call through a variable cannot be resolved.
     */
    private static function isExempt(Node\Expr\CallLike $call): bool
    {
        $callee = match (true) {
            $call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name => self::function($call->name->toString()),
            $call instanceof Node\Expr\FuncCall => null,
            $call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier => self::method($call->class->toString(), $call->name->toString()),
            default => false,
        };

        if ($callee === false) {
            return false;
        }

        return $callee === null || $callee->isVariadic() && $callee->getNumberOfParameters() - 1 < 3;
    }

    /** The function a resolved name calls, null when it cannot be found; a namespaced call may fall back to the global function. */
    private static function function(string $name): ?\ReflectionFunction
    {
        foreach ([$name, substr(string: $name, offset: (int) strrpos($name, '\\') + 1)] as $candidate) {
            if (function_exists($candidate)) {
                return new \ReflectionFunction($candidate);
            }
        }

        return null;
    }

    /** The static method a resolved class name calls, false for `self`, `static` and `parent`, which the rule checks as written. */
    private static function method(string $class, string $method): \ReflectionMethod|false
    {
        if (in_array(needle: strtolower($class), haystack: ['self', 'static', 'parent'], strict: true) || !method_exists($class, $method)) {
            return false;
        }

        return new \ReflectionMethod($class, $method);
    }

    /**
     * The `readonly` modifiers of a file. PHP tokenizes an identifier spelled
     * `ReadOnly` (an enum case such as `KeyFlag::ReadOnly`) as T_READONLY
     * too, so a token after `::`, `->`, `case`, `const` or `function` is a
     * name, not a modifier.
     */
    private static function readonlyModifiers(string $code): int
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn(PhpToken $token): bool => !$token->isIgnorable()));
        $names = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_CASE, T_CONST, T_FUNCTION];
        $count = 0;

        foreach ($tokens as $index => $token) {
            if ($token->is(T_READONLY) && ($tokens[$index - 1] ?? null)?->is($names) !== true) {
                ++$count;
            }
        }

        return $count;
    }

    /** A method an interface from outside the package declares, such as `IteratorAggregate::getIterator()`. */
    private static function implementsOutsideContract(\ReflectionMethod $method): bool
    {
        foreach ($method->getDeclaringClass()->getInterfaces() as $interface) {
            if (!str_starts_with($interface->getName(), self::SOURCE_NAMESPACE) && $interface->hasMethod($method->getName())) {
                return true;
            }
        }

        return false;
    }
}
