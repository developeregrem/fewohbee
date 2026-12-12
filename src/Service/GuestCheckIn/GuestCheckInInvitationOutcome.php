<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

/**
 * What came of mailing a check-in invitation by hand, for the page to report: a level as flash
 * messages use it (success, warning, danger) and the message as translation key.
 */
final readonly class GuestCheckInInvitationOutcome
{
    /** @param array<string, string> $parameters */
    private function __construct(
        public string $type,
        public string $messageKey,
        public array $parameters = [],
    ) {
    }

    public static function sent(): self
    {
        return new self('success', 'guest_checkin.invite.sent');
    }

    /** The mail server refused or could not be reached. */
    public static function failed(): self
    {
        return new self('danger', 'guest_checkin.invite.failed');
    }

    /** Nothing was sent for a reason the user can act on, e.g. no template or no address. */
    public static function notSent(string $reason): self
    {
        return new self('warning', 'guest_checkin.invite.not_sent', ['%reason%' => $reason]);
    }

    public function isSent(): bool
    {
        return 'success' === $this->type;
    }
}
