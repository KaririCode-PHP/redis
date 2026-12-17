<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

/**
 * Every failure the package can raise, one code per cause, inside the block
 * RD 4500–4699: 4500–4519 configuration, 4520–4549 connections, 4550–4559
 * the protocol, 4560–4599 server error replies, 4600–4629 cluster topology,
 * 4630–4649 Sentinel, 4650–4659 credentials, 4660–4679 commands refused
 * before sending, 4680–4699 the higher-level modules. The table, the family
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
 * Example: `$error->errorCode === RedisCode::ReadTimedOut; // [RD_4525]`.
 *
 * References: ADR-007; SPEC-001 §9; kariricode/exception CODE-BLOCKS.md.
 *
 * @api
 */
enum RedisCode: int implements ErrorCode
{
    case DsnMalformed = 4500;
    case DsnSchemeUnsupported = 4501;
    case DsnParameterUnknown = 4502;
    case OptionInvalid = 4503;
    case OptionsConflict = 4504;
    case TlsUnavailable = 4505;
    case PrefixInvalid = 4506;
    case ProfileUnknown = 4507;
    case CapabilityMissing = 4508;

    case ConnectionRefused = 4520;
    case HostUnresolved = 4521;
    case ConnectTimedOut = 4522;
    case TlsHandshakeFailed = 4523;
    case WriteTimedOut = 4524;
    case ReadTimedOut = 4525;
    case ClosedByPeer = 4526;
    case ConnectionReset = 4527;
    case IllegalConnectionState = 4528;
    case OperationDeadlineExceeded = 4529;
    case ProtectedMode = 4530;
    case PoolExhausted = 4531;

    case MalformedFrame = 4550;
    case ReplyLimitExceeded = 4551;
    case UnexpectedReply = 4552;
    case Resp3Unavailable = 4553;

    case ServerError = 4560;
    case CommandRejected = 4561;
    case WrongType = 4562;
    case NotAuthenticated = 4563;
    case WrongCredentials = 4564;
    case PermissionDenied = 4565;
    case OutOfMemory = 4566;
    case MaxClientsReached = 4567;
    case ServerLoading = 4568;
    case ScriptBusy = 4569;
    case ReadOnlyReplica = 4570;
    case MasterDown = 4571;
    case ClusterDown = 4572;
    case TryAgain = 4573;
    case CrossSlot = 4574;
    case PersistenceFailed = 4575;
    case NotEnoughReplicas = 4576;
    case ScriptNotFound = 4577;
    case TransactionDiscarded = 4578;
    case GroupExists = 4579;
    case GroupNotFound = 4580;
    case KeyExists = 4581;
    case ProtocolUnsupported = 4582;

    case RedirectLimitExceeded = 4600;
    case SlotUnassigned = 4601;
    case TopologyUnavailable = 4602;
    case KeysSpanSlots = 4603;
    case KeysUnknown = 4604;
    case NoReplicaAvailable = 4605;
    case ClusterRedirectUnexpected = 4606;

    case SentinelUnreachable = 4630;
    case SentinelMasterUnknown = 4631;
    case RoleMismatch = 4632;

    case CredentialsUnavailable = 4650;
    case ReauthenticationFailed = 4651;

    case ArgumentInvalid = 4660;
    case CommandNameInvalid = 4661;
    case CommandNotAllowed = 4662;

    case SubscriptionsLost = 4680;
    case SessionLockTimedOut = 4690;

    #[\Override]
    public static function prefix(): string
    {
        return 'RD';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(4500, 4699);
    }
}
