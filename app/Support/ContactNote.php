<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * The "Contacted client" note: a message an agent (or a team leader or admin) leaves in an inquiry's chat to say they reached
 * the client another way. It is a normal message from our side, so everything that asks "has someone on our side replied?"
 * (the unanswered and stale lists, the assistant's chasing, the agent's response time) counts it without being changed, and
 * the client sees it in their own chat.
 *
 * The wording is fixed and speaks of reaching out, not of a conversation: it stays true when the client did not pick up, and
 * it reads sensibly in a chat-list preview and in the e-mail and Claude readers that print message bodies.
 */
final class ContactNote
{
    /** method => the sentence stored as the message body. */
    public const METHODS = [
        'call' => 'Reached out by phone.',
        'whatsapp' => 'Reached out on WhatsApp.',
        'sms' => 'Reached out by text message.',
        'email' => 'Reached out by email.',
        'in_person' => 'Met in person.',
    ];

    /** One note per conversation in this many minutes, and this many per person per hour: the abuse to stop is clearing a list in bulk. */
    public const CONVERSATION_COOLDOWN_MINUTES = 10;

    public const PER_PERSON_PER_HOUR = 10;

    /** @return list<string> */
    public static function methods(): array
    {
        return array_keys(self::METHODS);
    }

    public static function bodyFor(string $method): string
    {
        return self::METHODS[$method] ?? self::METHODS['call'];
    }

    /**
     * Whether the database has the column yet. It arrives with a migration that is run by hand after the code is live; until
     * then notes cannot be saved, and nothing that only READS them may fail (a missing attribute reads as null).
     */
    public static function columnExists(): bool
    {
        return Schema::hasColumn('messages', 'contact_method');
    }
}
