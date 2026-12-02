<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpSystem\SystemStatusReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * How the website is doing, for an admin, in one call: the maintenance switches, whether outgoing messages are going
 * out and if not why, the automatic inquiry approver and the Filipinohomes Assistant (their settings and last runs),
 * whether the queue is being worked, and what the AI is allowed to do. It takes no arguments: the same question has the
 * same answer for every admin.
 *
 * The reading is SystemStatusReader's (queries, which do not belong under app/Mcp). This is the tool around it:
 * admins only, like the company-wide numbers, and only while the "More answers" switch (System Settings > AI access)
 * lets it be listed. It gives no address, no phone number and no server reply, and it changes nothing: the switches
 * are moved on the System Settings page, which the answer links to.
 */
#[Name('fh_system_status')]
#[Title('Filipino Homes: system status')]
#[Description('How the website is doing, in one call: whether the website or the mobile app is in maintenance (and a forced app update), whether outgoing messages are going out (status, the reason when they are not, each sending account\'s state), the automatic inquiry approver and the Filipinohomes Assistant (on or off, their rules, the last run, what is pending and what was sent today), whether the queue is being worked (how long the oldest waiting job has waited; message and review notifications ride on it), and what the AI may do (the sign-in switches, the capability switches, open connections, how the last day\'s calls went). No addresses, phone numbers or server replies. Read-only: the switches are moved on the System Settings page, which the answer links to.')]
final class FhSystemStatus extends ReportTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }

    /** An admin tool, listed only while the switch allows it for the person's role. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::More, $role);
    }

    /** What a person may use depends on who they are, so a client that has not signed in is shown none of it. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function rules(): array
    {
        return [];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        return app(SystemStatusReader::class)->status();
    }
}
