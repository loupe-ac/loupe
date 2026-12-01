<?php

declare(strict_types=1);

namespace App\Module\Bridge\Controller\Api;

use App\Module\Bridge\Entity\Bridge;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/** One account a bridge runs its workers under, and whether its last check passed. A missing `used` reads as true. */
final class BridgeAccountInput
{
    public const string NAME_PATTERN = '/^[a-z][a-z0-9-]{0,39}$/D';

    public const string HARNESS_PATTERN = '/^[a-z][a-z0-9-]{0,39}$/D';

    public const string STATE_READY = 'ready';

    public const string STATE_FAILING = 'failing';

    public const int MAX_REASON_LENGTH = 200;

    /** Far above the usage windows a tool reports for one account. */
    public const int MAX_READINGS = 8;

    public const int MIN_STOP_AT = 1;

    public const int MAX_STOP_AT = 100;

    /**
     * @param list<string>|null                    $kinds          the work kinds that can run on the account, null from a bridge that predates them
     * @param int|null                             $stopAt         the percentage of use at which the account takes no new work, null from a bridge that predates it
     * @param list<BridgeAccountReadingInput>|null $readings       the latest reading of each usage window, null from a bridge that predates them
     * @param list<BridgeFailedProjectInput>|null  $failedProjects the projects the account failed its check for, null from a bridge that predates them
     * @param bool|null                            $appPrompts     whether the app prompts of the bridge run on the account, null from a bridge that predates it
     * @param string|null                          $cause          why the account fails, `login` for an expired login; empty or null for any other cause
     * @param bool|null                            $temporary      true when the failed check only ran out of time, so a later one can pass
     * @param string|null                          $loginExpiresAt when the login of the account expires, as an RFC 3339 date; empty or null for no known date
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: self::NAME_PATTERN)]
        public ?string $name = null,

        #[Assert\NotBlank]
        #[Assert\Regex(pattern: self::HARNESS_PATTERN)]
        public ?string $harness = null,

        #[Assert\Choice(choices: [self::STATE_READY, self::STATE_FAILING])]
        #[Assert\NotBlank]
        public ?string $state = null,

        #[Assert\Length(max: self::MAX_REASON_LENGTH, normalizer: 'trim')]
        public ?string $reason = null,
        public ?bool $used = null,

        #[Assert\All([new Assert\Type('string'), new Assert\Regex(pattern: Bridge::WORK_KIND_PATTERN)])]
        #[Assert\Count(max: RecordBridgeHeartbeatRequest::MAX_WORK_KINDS)]
        #[Assert\Type('list')]
        public ?array $kinds = null,

        #[Assert\Range(min: self::MIN_STOP_AT, max: self::MAX_STOP_AT)]
        public ?int $stopAt = null,

        #[Assert\All([new Assert\Type(BridgeAccountReadingInput::class)])]
        #[Assert\Count(max: self::MAX_READINGS)]
        #[Assert\Type('list')]
        #[Assert\Valid]
        public ?array $readings = null,

        #[Assert\All([new Assert\Type(BridgeFailedProjectInput::class)])]
        #[Assert\Count(max: RecordBridgeHeartbeatRequest::MAX_PROJECTS)]
        #[Assert\Type('list')]
        #[Assert\Valid]
        public ?array $failedProjects = null,
        public ?bool $appPrompts = null,

        #[Assert\Choice(choices: [Bridge::ACCOUNT_CAUSE_LOGIN, ''])]
        public ?string $cause = null,
        public ?bool $temporary = null,

        #[Assert\Regex(pattern: BridgeHookInput::RFC3339)]
        public ?string $loginExpiresAt = null,
    ) {
    }

    /** The shape check passes February 31, which the date parser would roll into March. */
    #[Assert\IsTrue(message: 'bridge.heartbeat.validator.account_login_expiry_date')]
    #[Ignore]
    public function isLoginExpiresAtADate(): bool
    {
        if (null === $this->loginExpiresAt || 1 !== preg_match(BridgeHookInput::RFC3339, $this->loginExpiresAt)) {
            return true;
        }

        return checkdate((int) substr($this->loginExpiresAt, 5, 2), (int) substr($this->loginExpiresAt, 8, 2), (int) substr($this->loginExpiresAt, 0, 4));
    }

    /**
     * The date in the one form the bridge row stores: UTC, ATOM, whole seconds. The row compares its text, so another
     * form of the same moment must not read as a change. Null for no date, or for one with no four-digit year in UTC.
     */
    public function storedLoginExpiresAt(): ?string
    {
        if (null === $this->loginExpiresAt || '' === $this->loginExpiresAt) {
            return null;
        }
        // The stored form has no fraction, and the date parser refuses some of the long ones.
        $wholeSeconds = preg_replace('/\.\d+/', '', $this->loginExpiresAt) ?? throw new \LogicException('The pattern is valid.');
        $moment = new \DateTimeImmutable($wholeSeconds)->setTimezone(new \DateTimeZone('UTC'));

        return 1 === preg_match('/^\d{4}-/', $moment->format(\DATE_ATOM)) ? $moment->format(\DATE_ATOM) : null;
    }
}
