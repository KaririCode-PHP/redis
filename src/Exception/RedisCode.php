<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

/**
 * Every failure the package can raise, one code per cause, inside the block
 * RD 4600–4799: 4600–4619 configuration, 4620–4649 connections, 4650–4659
 * the protocol, 4660–4699 server error replies, 4700–4729 cluster topology,
 * 4730–4749 Sentinel, 4750–4759 credentials, 4760–4779 commands refused
 * before sending, 4780–4799 the higher-level modules. The table, the family
 * of each code and its cause are in SPEC-001 §9.1.
 *
 * Preconditions: none; the cases are constants. Codes are stable API: a
 * retired case is never reused. Backed by the number (ARFA 1.3 E-003):
 * kariricode/exception's `ErrorCode` contract reads it.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\RedisCode;
 *
 * assert(RedisCode::ReadTimedOut->value === 4625);
 * assert(RedisCode::prefix() === 'RD');
 * assert(RedisCode::from(4662) === RedisCode::WrongType);
 * ```
 *
 * References: ADR-007; SPEC-001 §9; kariricode/exception CODE-BLOCKS.md.
 *
 * @api
 */
enum RedisCode: int implements ErrorCode
{
    case DsnMalformed = 4600;
    case DsnSchemeUnsupported = 4601;
    case DsnParameterUnknown = 4602;
    case OptionInvalid = 4603;
    case OptionsConflict = 4604;
    case TlsUnavailable = 4605;
    case PrefixInvalid = 4606;
    case ProfileUnknown = 4607;
    case CapabilityMissing = 4608;

    case ConnectionRefused = 4620;
    case HostUnresolved = 4621;
    case ConnectTimedOut = 4622;
    case TlsHandshakeFailed = 4623;
    case WriteTimedOut = 4624;
    case ReadTimedOut = 4625;
    case ClosedByPeer = 4626;
    case ConnectionReset = 4627;
    case IllegalConnectionState = 4628;
    case OperationDeadlineExceeded = 4629;
    case ProtectedMode = 4630;
    case PoolExhausted = 4631;

    case MalformedFrame = 4650;
    case ReplyLimitExceeded = 4651;
    case UnexpectedReply = 4652;
    case Resp3Unavailable = 4653;

    case ServerError = 4660;
    case CommandRejected = 4661;
    case WrongType = 4662;
    case NotAuthenticated = 4663;
    case WrongCredentials = 4664;
    case PermissionDenied = 4665;
    case OutOfMemory = 4666;
    case MaxClientsReached = 4667;
    case ServerLoading = 4668;
    case ScriptBusy = 4669;
    case ReadOnlyReplica = 4670;
    case MasterDown = 4671;
    case ClusterDown = 4672;
    case TryAgain = 4673;
    case CrossSlot = 4674;
    case PersistenceFailed = 4675;
    case NotEnoughReplicas = 4676;
    case ScriptNotFound = 4677;
    case TransactionDiscarded = 4678;
    case GroupExists = 4679;
    case GroupNotFound = 4680;
    case KeyExists = 4681;
    case ProtocolUnsupported = 4682;

    case RedirectLimitExceeded = 4700;
    case SlotUnassigned = 4701;
    case TopologyUnavailable = 4702;
    case KeysSpanSlots = 4703;
    case KeysUnknown = 4704;
    case NoReplicaAvailable = 4705;
    case ClusterRedirectUnexpected = 4706;
    case PartialClusterExchange = 4707;

    case SentinelUnreachable = 4730;
    case SentinelMasterUnknown = 4731;
    case RoleMismatch = 4732;

    case CredentialsUnavailable = 4750;
    case ReauthenticationFailed = 4751;

    case ArgumentInvalid = 4760;
    case CommandNameInvalid = 4761;
    case CommandNotAllowed = 4762;

    case SubscriptionsLost = 4780;
    case SessionLockTimedOut = 4790;

    #[\Override]
    public static function prefix(): string
    {
        return 'RD';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(4600, 4799);
    }
}
