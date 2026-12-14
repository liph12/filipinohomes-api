<?php

namespace App\Services\AiActions;

/** The kinds of change Claude can prepare, by name. A kind is added here when its tool is built. */
final class ActionKinds
{
    /** @var list<class-string<ActionKind>> */
    private const KINDS = [
        Kinds\AgentStatusAction::class,
        Kinds\EventChangeAction::class,
        Kinds\EventCoverAction::class,
        Kinds\EventCreateAction::class,
        Kinds\InquiryReplyAction::class,
        Kinds\MessageReplyAction::class,
        Kinds\InquiryModerationAction::class,
        Kinds\ReactivationDecisionAction::class,
        Kinds\ListingChangeAction::class,
    ];

    /** @var list<class-string<ActionKind>> kinds added by a test */
    private static array $extra = [];

    public static function for(string $key): ?ActionKind
    {
        foreach ([...self::KINDS, ...self::$extra] as $class) {
            if ($class::key() === $key) {
                return app($class);
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_map(fn (string $class): string => $class::key(), [...self::KINDS, ...self::$extra]);
    }

    /**
     * @param  class-string<ActionKind>  $class
     */
    public static function register(string $class): void
    {
        self::$extra[] = $class;
    }

    public static function flush(): void
    {
        self::$extra = [];
    }
}
