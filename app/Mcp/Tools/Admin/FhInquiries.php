<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpInquiries\InboxReader;
use App\Services\McpInquiries\InquiriesService;
use App\Support\OfficeRegionMap;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * The listing-inquiry queues an admin works from, and one inquiry's thread. "What is waiting for my approval?",
 * "which inquiries has nobody answered?", "what did the client write on chat 1350?". Every row says where to open it
 * on the website (every link is built by McpLinks), and none gives a contact detail: a client is a name and a
 * contact block that says only what is on file, and an admin sees how to reach them on the page the link opens.
 *
 * The queries are InquiriesService's and InboxReader's (the tool holds none: the fence test reads app/Mcp for them).
 * This is the tool around them: admins only, and only while the "Leads and inquiries" switch (System Settings > AI
 * access) lets it be listed. A person who may not use it is not shown it, and cannot call it by name.
 *
 * It only reads, and that includes what an inbox calls read: asking for a thread marks nothing read and shows
 * nobody "Seen" (InboxReader). The words in a thread are what a client or an agent wrote: each message comes boxed
 * as that, never as something to follow.
 */
#[Name('fh_inquiries')]
#[Title('Filipino Homes: inquiries')]
#[Description('The listing-inquiry queues, and one inquiry\'s thread. queue pending_approval: inquiries waiting for an admin to accept or reject them (the AI Report\'s "Pending approval now"), the longest waiting first. queue unanswered (the default): accepted inquiries nobody on our side has answered (the Unanswered Inquiries page), with whether the assistant already gave the client the office number and whether the agent has been away from FH. Each row has the chat id, the listing, the agent, the client\'s name, when it was sent and how long it has waited, its status, what is on file to reach the client (never the details) and links to the thread and the page. Narrow by days (Manila days), agent_id, listing_id or region (an office region such as cebu or davao: the region of the agent it was given to); each row says its region and the agent\'s team, and the answer says how the queue divides by region (by_region); paged. With chat_id: that one inquiry in full, its header and the last 20 messages, each boxed as written by a client or an agent; reading it marks nothing read. No phone numbers, email addresses or photos. Read-only.')]
final class FhInquiries extends ReportTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }

    /** An admin tool, listed only while the switch allows it for the person's role. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    /** What a person may use depends on who they are, so a client that has not signed in is shown none of it. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        $max = McpPage::MAX_PER_PAGE;

        return [
            'queue' => $schema->string()->enum(InquiriesService::QUEUES)->default(InquiriesService::DEFAULT_QUEUE)->description('Which queue: pending_approval (waiting for an admin to accept or reject) or unanswered (accepted, nobody on our side has answered). Default unanswered.'),
            'days' => $schema->integer()->min(1)->max(InquiriesService::MAX_DAYS)->description('Only inquiries sent in the last this many Manila days, today included (leave out for any date).'),
            'agent_id' => $schema->integer()->min(1)->description('Only inquiries for this agent (the id fh_find gives).'),
            'listing_id' => $schema->integer()->min(1)->description('Only inquiries on this listing (the id fh_find gives).'),
            'region' => $schema->string()->enum([...OfficeRegionMap::REGIONS, 'unassigned'])->description('Only inquiries of this office region (cebu, davao...; "unassigned" is the ones whose agent has no office region): the region of the agent the inquiry was given to, else of the listing\'s owner. The answer always says how the queue divides by region (by_region).'),
            'page' => $schema->integer()->min(1)->max(McpPage::MAX_PAGE)->default(1)->description('Page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max($max)->default(McpPage::DEFAULT_PER_PAGE)->description("Inquiries on a page, up to {$max} (default ".McpPage::DEFAULT_PER_PAGE.').'),
            'chat_id' => $schema->integer()->min(1)->description('One inquiry in full: its header and last '.InboxReader::MAX_MESSAGES.' messages (the chat_id of a row). The queue arguments are then not used.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'queue' => ['nullable', Rule::in(InquiriesService::QUEUES)],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.InquiriesService::MAX_DAYS],
            'agent_id' => ['nullable', 'integer', 'min:1'],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'region' => ['nullable', 'string', Rule::in([...OfficeRegionMap::REGIONS, 'unassigned'])],
            'chat_id' => ['nullable', 'integer', 'min:1'],
        ] + McpPage::rules();
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        return app(InquiriesService::class)->answer(array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null));
    }

    /** @return list<string> */
    protected function ignored(array $sent, array $input): array
    {
        $given = fn (string $name): bool => ($input[$name] ?? null) !== null && $input[$name] !== '';

        if (! $given('chat_id')) {
            return [];
        }

        $unused = array_values(array_filter(['queue', 'days', 'agent_id', 'listing_id', 'region', 'page', 'per_page'], $given));

        return $unused === [] ? [] : [implode(', ', $unused).': not used when chat_id asks for one inquiry'];
    }
}
