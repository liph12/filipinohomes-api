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
 * The "Add cover photo" panel Claude shows in the chat (an MCP App): the person picks, drops or pastes a photo in it,
 * the panel shrinks it in their browser and hands it to event_cover_from_app, which only the panel calls. It is how a
 * photo reaches FH from inside the Claude app: a photo pasted in the chat itself never reaches a connector, and
 * Claude's code sandbox may not reach FH, but the panel runs in the person's own browser and talks through the
 * connector. It needs no network of its own (nothing to allow in its content policy).
 */
#[Uri('ui://filipinohomes/event-cover')]
#[Description('A box in the chat to add an event\'s cover photo: pick, drop or paste the photo.')]
// No ui.domain: the library would derive it from the address the request reached (the API's host, behind the website's
// proxy), which is not the connector address Claude knows, and Claude refuses to show a box whose domain does not match.
// Without it Claude shows the box in its standard sandbox, whichever address the person connected with.
#[AppMeta(domain: false)]
// The same page for everyone and it holds nothing of anyone's, so a client may keep it for an hour instead of asking for it
// again each time the chat is opened or refreshed (the event and the photo come and go through the tools, not the page).
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class EventCoverApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.event-cover', ['title' => 'Add a cover photo']);
    }
}
