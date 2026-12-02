<?php

namespace App\Services\McpCapabilities;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpRole;
use App\Models\McpConnection;
use App\Models\Setting;
use App\Models\User;
use App\Services\McpOAuth\OAuthClients;

/**
 * Whether the AI may do one of the things beyond reading numbers (Capability), and for whom. Kept in the database
 * (System Settings > AI access) so it is a switch, not a deploy:
 *
 *  - off:    the tools it opens are not listed and not callable.
 *  - admins: only admins.
 *  - on:     every admin, team leader and agent who may use the server at all.
 *
 * It does not look at how the person is signed in (apart from Claude-only capabilities, below): the sign-in switch (OAuthSwitch) gates every connection on its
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

    /**
     * Read from the database, once for a request: every tool waits on a switch when the server decides which tools to
     * show, so without this a call would read the same setting once for each of them. A request is short, and a switch
     * that is moved takes effect on the next one (on every server, as the setting is the database's, not a cache).
     */
    public static function mode(Capability $capability): string
    {
        // Only while the MCP server is answering: anywhere else (a command, a test, the admin's own page) it is read afresh.
        $remember = request()->is('mcp/*');
        $attributes = request()->attributes;
        $remembered = $remember ? $attributes->get('mcp.switch.'.$capability->value) : null;

        if (is_string($remembered)) {
            return $remembered;
        }

        $mode = (string) Setting::get($capability->key(), config('fhmcp.capabilities.'.$capability->value, self::OFF));
        $mode = in_array($mode, self::MODES, true) ? $mode : self::OFF;

        if ($remember) {
            $attributes->set('mcp.switch.'.$capability->value, $mode);
        }

        return $mode;
    }

    /** Sets the switch (anything that is not a mode is off) and puts the change on record. */
    public static function set(Capability $capability, string $mode, ?User $by = null): void
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : self::OFF;
        $from = self::mode($capability);

        Setting::set($capability->key(), $mode);
        request()->attributes->remove('mcp.switch.'.$capability->value);

        if ($from !== $mode) {
            McpSwitchAudit::record($by, $capability->title(), $capability->key(), $from, $mode);
        }
    }

    /**
     * Whether this role may use what the capability opens right now. A capability that is Claude's alone
     * (Capability::claudeOnly) is closed to a person who signed in through another AI.
     */
    public static function allows(Capability $capability, McpRole $role): bool
    {
        if ($capability->claudeOnly() && ! self::askedByClaude()) {
            return false;
        }

        return match (self::mode($capability)) {
            self::ON => true,
            self::ADMINS => $role === McpRole::Admin,
            default => false,
        };
    }

    /** The connection is the one AuthenticateMcpKey put on this request, if there is one (a key is not an AI's sign-in). */
    private static function askedByClaude(): bool
    {
        $connection = request()->attributes->get('mcp.connection');

        return ! $connection instanceof McpConnection || OAuthClients::providerOf($connection->client_id) === OAuthClients::PROVIDER_CLAUDE;
    }
}
