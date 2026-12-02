<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\SiteKnowledge;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * How the Filipino Homes admin website works, for an admin's AI to answer "how do I...", "where is..." and "what
 * does ... mean" without guessing: the layout and where each page is, what the statuses and terms mean, and the
 * link to every page it names.
 *
 * It is a reference, not a report. The answer is SiteKnowledge, fixed text written from FH's own code, so the tool
 * reads no database and there is no record in it to leak. It still goes through the one door every tool uses
 * (McpTool: scrubbed, capped, on record), and it carries two locks of its own:
 *
 *  - An admin's tool (AdminPolicy): it describes the admin side of the website, which is the admin's. An agent or a
 *    team leader has their own guide.
 *  - The "More answers" switch (System Settings > AI access): off, it is not listed and a call is refused, like every
 *    tool a switch opens. A client that has not signed in yet is not shown it either, since it cannot yet be known
 *    whether the switch is open for the person.
 *
 * Without a topic it is the index (every topic's key, title and one line), so the AI can pick; with one, that topic
 * in full. A topic that does not exist is said plainly, without repeating what was sent.
 */
#[Name('fh_site_guide')]
#[Title('Filipino Homes: how the website works')]
#[Description('How the Filipino Homes admin website works, as reference text: the layout and where each page is, what the terms and statuses mean (agent status and the dormancy rule, inquiry approval and "unanswered", audit and Authority to Sell, the Buyers & Sellers Link and lead grades, company events), the system pages, the AI Report and AI access, and the tools of this connection. Each topic has steps and facts, the pages with their links, and example questions the other tools answer. Without a topic it lists the topics. Fixed text written from FH\'s own code, not live data. Read-only.')]
final class FhSiteGuide extends ReportTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }

    /** An admin's, and only while the "More answers" switch is open for admins (or everyone). */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::More, $role);
    }

    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'topic' => $schema->string()->enum(SiteKnowledge::keys())->description('One topic, for its steps and facts, its pages with links and example questions. Leave out to list the topics.'),
        ];
    }

    protected function rules(): array
    {
        return ['topic' => ['nullable', 'string', Rule::in(SiteKnowledge::keys())]];
    }

    /** What the caller is told for a topic that is not one: the topics, and nothing of what was sent. */
    protected function invalid(ValidationException $e): string
    {
        return 'That is not one of the topics. They are: '.implode(', ', SiteKnowledge::keys()).'. Leave the topic out to list them, a line each.';
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $topic = (string) ($input['topic'] ?? '');

        if ($topic === '') {
            return [
                'guide' => 'How the Filipino Homes admin website works. Each topic is a reference: steps and facts, the pages with their links, and example questions the other tools answer.',
                'topics' => SiteKnowledge::index(),
                'next' => 'Call again with a topic to get it in full.',
            ];
        }

        return SiteKnowledge::topic($topic);
    }
}
