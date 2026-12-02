<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\InboxTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_inbox')]
#[Title('My inbox')]
#[Description('The listing inquiries sent to YOU (an agent or a team leader, for yourself): view needs_reply (the default) is the approved inquiries nobody on our side has answered, the longest waiting first (the Unanswered Inquiries page\'s rule); unread is the inquiries with messages you have not opened; all is every inquiry in your inbox. Each row has the chat id, the listing (id, name, code, status, public link), the client\'s name, when it was sent and approved and how long it has waited, whether it is unread, what is on file to reach the client (never the details) and the link that opens the thread on the website. Narrow by days (Manila days) or listing_id; paged. With chat_id: that one inquiry, its header with the listing\'s price, status and code and the last 20 messages, each boxed as written by a client or an agent. Nothing is marked read or seen by looking. No phone numbers, email addresses or photos. Read-only.')]
final class MyInbox extends InboxTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
