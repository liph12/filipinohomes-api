<?php

namespace App\Services\ListingDrafts;

use App\Mcp\Support\McpRole;
use App\Models\Setting;

/**
 * Whether Claude may prepare listings, and for whom. Kept in the database (System Settings > Claude
 * access) so it is a switch, not a deploy, and apart from the sign-in switch: being able to connect
 * Claude to read your numbers does not make it able to write anything.
 *
 *  - off:    the two tools are not listed and not callable.
 *  - admins: only admins.
 *  - on:     every agent and team leader (and admin) who has an agent row.
 *
 * Turning it off does not take a prepared listing away from its owner: it stays on their list until
 * they finish it, drop it, or it expires.
 */
final class DraftSwitch
{
    public const KEY = 'fhmcp.drafts';

    public const OFF = 'off';

    public const ADMINS = 'admins';

    public const ON = 'on';

    public const MODES = [self::OFF, self::ADMINS, self::ON];

    public static function mode(): string
    {
        $mode = (string) Setting::get(self::KEY, config('fhmcp.drafts_mode', self::OFF));

        return in_array($mode, self::MODES, true) ? $mode : self::OFF;
    }

    public static function set(string $mode): void
    {
        Setting::set(self::KEY, in_array($mode, self::MODES, true) ? $mode : self::OFF);
    }

    /** Whether this role may prepare listings right now. */
    public static function allows(McpRole $role): bool
    {
        return match (self::mode()) {
            self::ON => true,
            self::ADMINS => $role === McpRole::Admin,
            default => false,
        };
    }
}
