<?php

declare(strict_types=1);

namespace App\Domain\Mail;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signs/verifies the one-click unsubscribe link in a streak-reminder mail -
 * no login required to act on it, so the link itself has to prove it
 * wasn't guessed or tampered with. hash_equals() guards the comparison
 * against a timing side-channel.
 */
final class UnsubscribeTokenGenerator
{
    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    /**
     * A purpose keeps one mail type's link from unsubscribing another. The
     * empty purpose keeps the original payload, so links in streak mails
     * already sent stay valid.
     */
    public function generate(int $userId, string $purpose = ''): string
    {
        $payload = $purpose === '' ? (string) $userId : $purpose . ':' . $userId;

        return hash_hmac('sha256', $payload, $this->secret);
    }

    public function isValid(int $userId, string $token, string $purpose = ''): bool
    {
        return hash_equals($this->generate($userId, $purpose), $token);
    }
}
