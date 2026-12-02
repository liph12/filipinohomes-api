<?php

namespace App\Services\AiActions;

/**
 * One inquiry as a decision on it needs to know it, read once (InquiryModerationReader::facts): its chat, the
 * conversation that is its latest one and the state that conversation is in, the listing it is on, who sent it (a name,
 * never a way to reach them) and the agent it is for.
 */
final class InquiryModerationFacts
{
    public function __construct(
        public readonly int $chatId,
        public readonly int $conversationId,
        public readonly string $status,
        public readonly ?string $listingName,
        public readonly ?string $listingSlug,
        public readonly ?string $client,
        public readonly ?string $agent,
        public readonly bool $hasAgent,
    ) {}

    /** Whether it waits for an admin to accept or reject it (the website's own check: the conversation is `pending`). */
    public function waiting(): bool
    {
        return $this->status === 'pending';
    }
}
