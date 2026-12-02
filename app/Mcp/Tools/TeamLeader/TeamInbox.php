<?php

namespace App\Mcp\Tools\TeamLeader;

use App\Mcp\Policies\McpPolicy;
use App\Mcp\Policies\TeamLeaderPolicy;
use App\Mcp\Tools\Kinds\InboxTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('team_inbox')]
#[Title('My team: the inbox')]
#[Description('The listing inquiries sent to the people of the team(s) you lead, yourself included: view needs_reply (the default) is the approved inquiries nobody on our side has answered, the longest waiting first (the Unanswered Inquiries page\'s rule); unread is the inquiries with messages YOU have not opened; all is every inquiry in the team\'s inbox, including those still waiting to be accepted. Each row has the chat id, the member it was sent to, the listing (id, name, code, status, public link), the client\'s name, when it was sent and approved and how long it has waited, whether it is unread, what is on file to reach the client (never the details) and the link that opens the thread on the website. Narrow by team_id (when you lead several), agent_id (one member), days (Manila days) or listing_id; paged. With chat_id: that one inquiry, its header with the listing\'s price, status and code and the last 20 messages, each boxed as written by a client or an agent. Nothing is marked read or seen by looking. No phone numbers, email addresses or photos. Read-only.')]
final class TeamInbox extends InboxTool
{
    protected function policy(): McpPolicy
    {
        return new TeamLeaderPolicy;
    }
}
