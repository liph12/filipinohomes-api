<?php

namespace App\Mcp\Prompts\Admin;

use App\Mcp\Prompts\McpPrompt;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\Admin\FhMetric;
use App\Models\User;
use App\Services\Reports\Executive\MetricRegistry;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompts\Argument;

/** The week in numbers, for the owner, from the AI Report's own numbers (fh_metric). Offered to every admin. */
#[Name('weekly_owner_report')]
#[Title('Weekly owner report')]
#[Description('The week for Filipino Homes: what moved, by how much, and what to look at next.')]
final class WeeklyOwnerReport extends McpPrompt
{
    /** The numbers of the report, by id, and what each is called in the prompt. */
    private const NUMBERS = [
        'listings.added' => 'listings added',
        'listings.live' => 'live listings',
        'inquiries.received' => 'inquiries received',
        'inquiries.answered' => 'inquiries answered',
        'inquiries.hanging.total' => 'hanging inquiries',
        'inquiries.first_reply_minutes' => 'the median first reply',
        'deals.total' => 'deals',
        'leads.all' => 'leads',
        'agents.active' => 'active agents',
        'usage.new_clients' => 'new clients',
    ];

    protected function requires(): array
    {
        return [FhMetric::class];
    }

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [new Argument('days', 'How many days the report covers, 1 to 30 (default 7). It is compared with the same number of days before.', false)];
    }

    protected function compose(Request $request, User $user, McpRole $role): string
    {
        $days = $this->days($request, 7, 30);

        $named = [];
        $asOfNow = [];

        foreach (self::NUMBERS as $id => $words) {
            $named[] = "{$words} ({$id})";

            // The registry says which numbers are measured as of now: they have no earlier period to compare with.
            if (MetricRegistry::get($id)['as_of'] === 'now') {
                $asOfNow[] = $words;
            }
        }

        $named = implode('; ', $named);
        $asOfNow = implode(', ', $asOfNow);

        return <<<TEXT
            Write the owner's report for Filipino Homes: the last {$days} days, compared with the {$days} days before them.

            Use fh_metric for these numbers: {$named}. Some are measured as of now and have no earlier period to compare with ({$asOfNow}): say "as of now" for them and never invent a change; the answer says when a comparison does not apply. If a number is marked partial, say so.

            Then write: three sentences on how the period went; what moved and by how much (real figures only, each with the days it covers); and what deserves a look next, with the link from an answer where there is one. Do not give any person's contact details. Do not change anything.
            TEXT;
    }
}
