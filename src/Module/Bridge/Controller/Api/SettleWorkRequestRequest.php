<?php

declare(strict_types=1);

namespace App\Module\Bridge\Controller\Api;

use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\ValueObject\LoginHandBack;
use App\Module\Bridge\ValueObject\NetworkHandBack;
use App\Module\Bridge\ValueObject\UsageLimitHandBack;
use App\Module\Bridge\ValueObject\WorkRequestState;
use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;

/**
 * The result of a bridge for one claimed work request. The fields carry no
 * constraints and accept any JSON value, because a validation failure answers
 * without the error code that the bridge reads. The methods check them instead.
 *
 * A bridge gives a request back with the state open, a cause, the account, the
 * session and whether the run did any work. The cause usage-limit adds the
 * reading that showed the limit. The causes network and login-expired send no
 * reading.
 */
#[OA\Schema(required: ['claimToken', 'state'])]
final class SettleWorkRequestRequest
{
    public const string CAUSE_USAGE_LIMIT = 'usage-limit';

    public const string CAUSE_NETWORK = 'network';

    public const string CAUSE_LOGIN_EXPIRED = 'login-expired';

    /** @var list<string> */
    private const array CAUSES = [self::CAUSE_USAGE_LIMIT, self::CAUSE_NETWORK, self::CAUSE_LOGIN_EXPIRED];

    public function __construct(
        #[OA\Property(type: 'string', format: 'uuid')]
        public mixed $claimToken = null,

        #[OA\Property(type: 'string', enum: ['done', 'refused', 'open'])]
        public mixed $state = null,

        #[OA\Property(description: 'A code that starts with a letter, at most 64 characters.', type: 'string', pattern: '^[a-z][a-z0-9-]{0,63}$', nullable: true)]
        public mixed $reason = null,

        #[OA\Property(description: 'Why the bridge gives the request back.', type: 'string', nullable: true, enum: ['usage-limit', 'network', 'login-expired'])]
        public mixed $cause = null,

        #[OA\Property(description: 'The account of a request that the bridge gives back.', type: 'string', nullable: true)]
        public mixed $account = null,

        #[OA\Property(
            description: 'The reading that showed the usage limit.',
            required: ['window', 'limited', 'source', 'resetsAt'],
            properties: [
                new OA\Property(property: 'window', type: 'string'),
                new OA\Property(property: 'usedPercent', type: 'number', nullable: true, maximum: 200, minimum: 0),
                new OA\Property(property: 'resetsAt', type: 'string', format: 'date-time'),
                new OA\Property(property: 'limited', type: 'boolean'),
                new OA\Property(property: 'source', type: 'string'),
            ],
            type: 'object',
            nullable: true,
        )]
        public mixed $reading = null,

        #[OA\Property(type: 'string', format: 'uuid', nullable: true)]
        public mixed $sessionId = null,

        #[OA\Property(description: 'Whether the run did any work.', type: 'boolean', nullable: true)]
        public mixed $hasAssistantTurn = null,
    ) {
    }

    /** Null unless the state is done, refused or open. */
    public function state(): ?WorkRequestState
    {
        $state = \is_string($this->state) ? WorkRequestState::tryFrom($this->state) : null;

        return \in_array($state, [WorkRequestState::Done, WorkRequestState::Refused, WorkRequestState::Open], true) ? $state : null;
    }

    public function claimToken(): ?Uuid
    {
        return \is_string($this->claimToken) && Uuid::isValid($this->claimToken) ? Uuid::fromString($this->claimToken) : null;
    }

    #[Ignore]
    public function hasValidReason(): bool
    {
        $reason = $this->reason();

        return (null === $this->reason || \is_string($this->reason))
            && (null === $reason || 1 === preg_match(WorkRequest::REASON_PATTERN, $reason));
    }

    /** Trimmed, and null when blank. */
    public function reason(): ?string
    {
        $reason = \is_string($this->reason) ? trim($this->reason) : '';

        return '' === $reason ? null : $reason;
    }

    /** Whether the cause is one that a bridge gives. */
    #[Ignore]
    public function hasValidCause(): bool
    {
        return \is_string($this->cause) && \in_array($this->cause, self::CAUSES, true);
    }

    /** Null unless every field of the hand-back is well formed. */
    public function handBack(): UsageLimitHandBack|NetworkHandBack|LoginHandBack|null
    {
        if (!\is_string($this->account) || 1 !== preg_match(BridgeAccountInput::NAME_PATTERN, $this->account)
            || !\is_bool($this->hasAssistantTurn)) {
            return null;
        }

        if (self::CAUSE_USAGE_LIMIT === $this->cause) {
            return $this->usageLimitHandBack($this->account, $this->hasAssistantTurn);
        }

        $session = $this->session();

        return match (true) {
            false === $session => null,
            self::CAUSE_NETWORK === $this->cause => new NetworkHandBack($this->account, $session, $this->hasAssistantTurn),
            self::CAUSE_LOGIN_EXPIRED === $this->cause => new LoginHandBack($this->account, $session, $this->hasAssistantTurn),
            default => null,
        };
    }

    /** The session as a uuid, null when the bridge sends none, and false for a value that is not a uuid. */
    private function session(): Uuid|false|null
    {
        if (null === $this->sessionId) {
            return null;
        }

        return \is_string($this->sessionId) && Uuid::isValid($this->sessionId) ? Uuid::fromString($this->sessionId) : false;
    }

    private function usageLimitHandBack(string $account, bool $hasAssistantTurn): ?UsageLimitHandBack
    {
        $reading = $this->reading;
        if (!\is_array($reading) || \is_array($this->sessionId)) {
            return null;
        }

        $window = $reading['window'] ?? null;
        $used = $reading['usedPercent'] ?? null;
        $resetsAt = $reading['resetsAt'] ?? null;
        $limited = $reading['limited'] ?? null;
        $source = $reading['source'] ?? null;
        $session = $this->sessionId;
        if (!\is_string($window) || 1 !== preg_match(BridgeAccountReadingInput::WINDOW_PATTERN, $window)
            || (null !== $used && (!\is_int($used) && !\is_float($used) || $used < 0 || $used > 200))
            || !\is_bool($limited)
            || !\is_string($source) || '' === trim($source) || mb_strlen(trim($source)) > BridgeAccountReadingInput::MAX_SOURCE_LENGTH
            || (null !== $session && (!\is_string($session) || !Uuid::isValid($session)))) {
            return null;
        }

        $reset = self::time($resetsAt);
        if (null === $reset || $reset > new \DateTimeImmutable(BridgeAccountReadingInput::MAX_RESET_LEAD, new \DateTimeZone('UTC'))) {
            return null;
        }

        return new UsageLimitHandBack(
            account: $account,
            window: $window,
            usedPercent: null === $used ? null : (float) $used,
            resetsAt: $reset,
            limited: $limited,
            source: trim($source),
            sessionId: null === $session ? null : Uuid::fromString($session),
            hasAssistantTurn: $hasAssistantTurn,
        );
    }

    /** An ISO 8601 date and time, in UTC. Null for anything else, so a relative phrase never parses. */
    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
