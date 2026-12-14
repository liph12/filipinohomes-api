<?php

namespace App\Mcp\Apps;

use App\Mcp\Support\AvatarHosts;
use Laravel\Mcp\Enums\CacheScope;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Cacheable;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Ui\AppMeta;
use Laravel\Mcp\Server\Ui\Csp;

/**
 * The reply box Claude shows in the chat (an MCP App), for a reply to an inquiry or to a direct message, drawn as a messenger: the person
 * it is to (their picture and name) in a header, the last messages as bubbles (theirs on the left with their picture, the person's own on
 * the right), the reply Claude wrote in a text area the person can change, and two buttons, Send and Don't send. Pressing one calls
 * inquiry_reply_from_app, which only the box calls (the AI is not offered it), so a reply is sent only by the person's own press.
 *
 * The page holds nothing of anyone's: the reply and the messages come with the tool's answer, drawn as plain text, and the person's name
 * and picture come through the box's own call (decision "people"), so a picture's address never reaches the model. The pictures it may
 * load are AvatarHosts' (our storage, and the ones Google and Facebook sign-ins bring); anything else, or a picture that is gone, is
 * drawn as the person's initials.
 */
#[Uri('ui://filipinohomes/inquiry-reply')]
#[Description('A box in the chat to read the last messages of an inquiry or a direct message, check the reply, change it, and send it or not.')]
// The same page for everyone, so a client may keep it for an hour instead of asking each time the chat is opened.
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class InquiryReplyApp extends AppResource
{
    /**
     * The profile pictures the box shows (AvatarHosts: ours and the ones Google and Facebook sign-ins bring), and no ui.domain (see
     * EventCoverApp): the library would derive it from the API's host, which is not the address Claude knows.
     */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->csp(Csp::make()->resourceDomains(AvatarHosts::origins()))->withoutDomain();
    }

    public function handle(Request $request): Response
    {
        return Response::view('mcp.inquiry-reply', ['title' => 'Reply']);
    }
}
