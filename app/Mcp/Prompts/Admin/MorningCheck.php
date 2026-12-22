<?php

namespace App\Mcp\Prompts\Admin;

use App\Mcp\Prompts\McpPrompt;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\Admin\FhSystemStatus;
use App\Mcp\Tools\Admin\FhToday;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** The morning check: what is waiting (fh_today), then only what is wrong with how the website is running (fh_system_status). Offered with More answers. */
#[Name('morning_check')]
#[Title('Morning check')]
#[Description('What needs my attention today, and anything that is not running as it should.')]
final class MorningCheck extends McpPrompt
{
    protected function requires(): array
    {
        return [FhToday::class, FhSystemStatus::class];
    }

    protected function compose(Request $request, User $user, McpRole $role): string
    {
        return <<<'TEXT'
            Give me my morning check for Filipino Homes.

            1. Call fh_today and tell me what needs my attention, the most important first. For each item say how many, what it means, and give the link from the answer.
            2. Call fh_system_status and tell me only what is not as it should be: the website or the app in maintenance, outgoing messages not going out (and the reason), the queue behind or stalled, inquiries waiting for the automatic approver while it is off, or the sitemaps (the latest check found a "bad" problem, or it has not run for over a day and a half). If everything is as it should be, say so in one line.

            Keep it short enough to read in a minute. Say only what the tools say; do not guess. Do not change anything.
            TEXT;
    }
}
