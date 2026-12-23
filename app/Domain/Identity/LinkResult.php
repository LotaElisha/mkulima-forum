<?php

namespace App\Domain\Identity;

use App\Models\ChannelIdentity;

final readonly class LinkResult
{
    public const LINKED = 'linked';

    /** The number is on an account. Its owner has to confirm before anything is shared. */
    public const CONFIRMATION_REQUIRED = 'confirmation_required';

    public const CODE_SENT = 'code_sent';

    public const INVALID_CODE = 'invalid_code';

    public const RATE_LIMITED = 'rate_limited';

    public const NOT_CONFIGURED = 'not_configured';

    public const ACCOUNT_UNAVAILABLE = 'account_unavailable';

    /** Already joined to a different, established account. Accounts are never merged. */
    public const CONFLICT = 'conflict';

    public function __construct(public string $status, public ChannelIdentity $identity) {}

    public function linked(): bool
    {
        return $this->status === self::LINKED;
    }
}
