<?php

namespace App\Services\McpCapabilities;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpRole;
use App\Models\Setting;
use App\Models\User;

/**
 * Whether the AI may do one of the things beyond reading numbers (Capability), and for whom. Kept in the database
 * (System Settings > AI access) so it is a switch, not a deploy:
 *
 *  - off:    the tools it opens are not listed and not callable.
 *  - admins: only admins.
 *  - on:     every admin, team leader and agent who may use the server at all.
 *
 * It does not look at how the person is signed in: the sign-in switch (OAuthSwitch) gates every connection on its
 * own, so a person who may not connect never gets as far as asking what the AI may do for them. A key is its
 * person's, and works as far as the person's role and this switch allow.
 *
 * Every change is on record (McpSwitchAudit).
 */
final class CapabilitySwitch
{
    public const OFF = 'off';

    public const ADMINS = 'admins';

    public const ON = 'on';

    public const MODES = [self::OFF, self::ADMINS, self::ON];

    public static function mode(Capability $capability): string
    {
        $mode = (string) Setting::get($capability->key(), config('fhmcp.capabilities.'.$capability->value, self::OFF));

        return in_array($mode, self::MODES, true) ? $mode : self::OFF;
    }

    /** Sets the switch (anything that is not a mode is off) and puts the change on record. */
    public static function set(Capability $capability, string $mode, ?User $by = null): void
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : self::OFF;
        $from = self::mode($capability);

        Setting::set($capability->key(), $mode);

        if ($from !== $mode) {
            McpSwitchAudit::record($by, $capability->title(), $capability->key(), $from, $mode);
        }
    }

    /** Whether this role may use what the capability opens right now. */
    public static function allows(Capability $capability, McpRole $role): bool
    {
        return match (self::mode($capability)) {
            self::ON => true,
            self::ADMINS => $role === McpRole::Admin,
            default => false,
        };
    }
}
