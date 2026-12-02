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
use App\Services\McpToday\TodayService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * The admin's morning check in one call: what is waiting today, each with how many, what it means and a link to
 * the page where it is handled. It takes no arguments: what counts as waiting, and how far back and ahead to
 * look, is fixed (TodayService), so that the same question has the same answer for every admin.
 *
 * The queries are TodayService's, and the numbers are the ones the admin's own pages and the AI Report show.
 * This is the tool around it: admins only, like the company-wide numbers, and only while the "More answers"
 * switch (System Settings > AI access) lets it be listed. It names no client and gives no contact detail: the
 * Contact Inbox is a count, and the leads are counts.
 */
#[Name('fh_today')]
#[Title('Filipino Homes: today')]
#[Description('The admin\'s morning check: what is waiting today, each with a count, a line on what it means and a link to the page that handles it. Inquiries waiting for approval and for a reply, the admin\'s own unread Contact Inbox messages (a count only), new buyer and seller leads of the last 3 days (with how many buyers are hot or warm), agents asking to be reactivated, listings not yet audited, sent back for re-review or flagged, Authority to Sell ending, expired or past its date, and company events in the next 14 days. The numbers are the AI Report\'s and the admin pages\' own. No names or contact details. Read-only.')]
final class FhToday extends ReportTool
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
        return app(TodayService::class)->forAdmin($actor->user->id);
    }
}
