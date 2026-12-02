<?php

namespace App\Services\AiActions;

use App\Models\McpPendingAction;
use Closure;

/**
 * The change that is being made right now because a person confirmed what Claude prepared. While it runs, every audit
 * row the website's own services write (App\Auditing\LogsActivity) says so: tagged `ai_action` and described as done
 * through Claude and confirmed on the website, with the audit's user being the person who pressed the button. The
 * audit's `source` is left as the service sets it, because other code reads some of them (Agent::ADMIN_STATUS_SOURCES).
 */
final class AiAction
{
    private static ?McpPendingAction $current = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function run(McpPendingAction $action, Closure $change): mixed
    {
        $before = self::$current;
        self::$current = $action;

        try {
            return $change();
        } finally {
            self::$current = $before;
        }
    }

    /** The action being made right now, if one is. */
    public static function current(): ?McpPendingAction
    {
        return self::$current;
    }

    /** What an audit row says about it, appended to the row's own description. */
    public static function note(McpPendingAction $action): string
    {
        return 'Done through '.PendingActions::aiName($action).' and confirmed by the person on the website (action '.$action->public_id.')';
    }
}
