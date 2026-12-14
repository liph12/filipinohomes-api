<?php

namespace App\Mcp\Apps;

use Laravel\Mcp\Enums\CacheScope;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\AppMeta;
use Laravel\Mcp\Server\Attributes\Cacheable;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;

/**
 * The reply box Claude shows in the chat (an MCP App), for a reply to an inquiry or to a direct message: the last messages of the thread, the reply Claude wrote
 * in a text area the agent can change, and two buttons, Send and Don't send. Pressing one calls inquiry_reply_from_app, which
 * only the box calls (the AI is not offered it), so a reply is sent only by the agent's own press. The page holds nothing of
 * anyone's: the reply and the messages come with the tool's answer, which the box draws as plain text.
 */
#[Uri('ui://filipinohomes/inquiry-reply')]
#[Description('A box in the chat to read the last messages of an inquiry or a direct message, check the reply, change it, and send it or not.')]
// No ui.domain (see EventCoverApp): the library would derive it from the API's host, which is not the address Claude knows.
#[AppMeta(domain: false)]
// The same page for everyone, so a client may keep it for an hour instead of asking each time the chat is opened.
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class InquiryReplyApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.inquiry-reply', ['title' => 'Reply']);
    }
}
