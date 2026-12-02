<?php

namespace App\Services\AiActions;

use App\Models\McpPendingAction;
use App\Models\User;

/**
 * A kind the website's own page finishes (a reply draft: the agent presses Send in the inbox) and that therefore has
 * something to hand that page, which the confirm page's preview is not. The action's page reads it from
 * GET /api/mcp/actions/{id} under "draft".
 */
interface ProvidesDraft
{
    /**
     * What the page that finishes it needs, as the person's own (it is shown only to them), or null when it cannot be opened.
     *
     * @return array<string, mixed>|null
     */
    public function draft(McpPendingAction $action, User $person): ?array;
}
