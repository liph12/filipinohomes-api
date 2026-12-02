<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\McpTool;
use App\Models\CompanyEvent;
use App\Models\User;
use App\Services\Events\CompanyEventWriter;
use Carbon\Carbon;
use InvalidArgumentException;
use RuntimeException;

/**
 * The tools that create and edit company events: an admin any event, an agent (team leaders too) only the
 * events they created, as on the dashboard. Not FhTool (they write), so they are named in tests/Feature/FhMcpTest.
 *
 * Everything McpTool does still holds (open to their role only, arguments validated and only what passed
 * reaches the tool, every call on record, the answer scrubbed). What differs, and why it is safe:
 *
 *  - They are off unless config('fhmcp.event_writes') is on: not listed, and refused if named (open()).
 *  - They write through CompanyEventWriter only — the dashboard's own path — so the same fields, rules
 *    and defaults apply, the change is in the audit trail (source "claude_mcp", the person as the user)
 *    and the public pages refresh. Nothing in this folder writes by itself (tests/Feature/FhMcpTest).
 *  - Clients are told they change data (annotations), so Claude asks the person before each call.
 */
abstract class FhWriteTool extends McpTool
{
    public const AUDIT_SOURCE = 'claude_mcp';

    /** Whether this write changes something that exists (an edit) rather than adding something new. */
    abstract protected function changesExisting(): bool;

    /** The role the tool is for (an admin's, or an agent's, which a team leader's covers). */
    abstract protected function policy(): McpPolicy;

    protected function open(User $user, McpRole $role): bool
    {
        return (bool) config('fhmcp.event_writes') && $role->covers($this->policy()->role());
    }

    /** Not before sign-in: whether it is offered depends on who is asking and on the switch. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, bool> */
    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => $this->changesExisting(), 'idempotentHint' => false, 'openWorldHint' => false];
    }

    /**
     * An event this person may edit: a live one, and for anyone but an admin one they created — else
     * the same "no such event" as for an id that does not exist, so nobody learns of others' events.
     *
     * @throws InvalidArgumentException
     */
    protected function manageable(int $id, McpActor $actor): CompanyEvent
    {
        $event = CompanyEvent::live()->find($id);

        if ($event === null || ($actor->role !== McpRole::Admin && (int) $event->created_by !== (int) $actor->user->id)) {
            throw new InvalidArgumentException("There is no event with id {$id} that you can edit. List yours with the events tool.");
        }

        return $event;
    }

    /** The cover_photo_url argument: what it is, for both tools. */
    protected const COVER_URL_HELP = 'Optional: a public https:// link straight to the cover photo (a JPG, PNG or WebP image, at most 15 MB), for when the person has the photo online. It replaces the event\'s photo (an event has one). A photo pasted in the chat cannot be sent: for that, leave this out and give them the add_cover_photo link from the answer.';

    /** @return array<string, list<string>> */
    protected static function coverRules(): array
    {
        return ['cover_photo_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'starts_with:https://']];
    }

    /**
     * The cover photo from the link, when one was given: what the answer says about it. The event is saved either
     * way; a link that does not work is reported with the reason, and the upload link still stands.
     *
     * @return array<string, mixed>
     */
    protected function coverFromLink(CompanyEvent $event, ?string $url, McpActor $actor): array
    {
        if ($url === null || trim($url) === '') {
            return [];
        }

        try {
            $this->writer()->coverFromUrl($event, $url, $actor->user->id);

            return ['cover_photo_from_link' => 'saved'];
        } catch (RuntimeException $e) {
            return ['cover_photo_from_link' => 'not saved: '.$e->getMessage().' The event itself is saved; give the person the add_cover_photo link to upload the photo instead.'];
        }
    }

    protected function writer(): CompanyEventWriter
    {
        if (! config('fhmcp.event_writes')) {
            throw new RuntimeException('Creating and editing events through Claude is switched off. Use the dashboard\'s Events page.');
        }

        return app(CompanyEventWriter::class);
    }

    /**
     * The event as Claude reports it back, read again from the database so the form's defaults (public,
     * registrations open, Manila) show as saved, with its times as Manila wall clocks, and whether it has its
     * cover photo yet: Claude cannot upload one, so without it the answer carries the link that opens the event
     * in the person's dashboard at its photo.
     *
     * @return array<string, mixed>
     */
    protected function describe(CompanyEvent $saved, McpActor $actor): array
    {
        $e = $saved->fresh() ?? $saved;
        $photos = $e->livePhotos()->count();
        $tz = $e->timezone ?: 'Asia/Manila';
        $local = fn (?string $utc): ?string => $utc === null ? null : Carbon::parse($utc, 'UTC')->setTimezone($tz)->format('Y-m-d H:i');

        return [
            'id' => $e->id,
            'title' => $e->title,
            'place' => $e->place,
            'starts' => $local($e->getRawOriginal('starts_at')),
            'ends' => $local($e->getRawOriginal('ends_at')),
            'timezone' => $tz,
            'description' => $e->description,
            'shown_on_public_site' => (bool) $e->is_public,
            'accepting_registrations' => (bool) $e->registration_open,
            'seats' => $e->capacity,
            'public_page' => McpLinks::companyEvent($e->slug),
            'has_cover_photo' => $photos > 0,
                        'add_cover_photo' => McpLinks::eventPhotos($actor->role, (int) $e->id),
            'cover_photo' => $photos > 0
                ? 'It has its cover photo (an event has one photo). To change it: a public link to the new image as cover_photo_url, or the add_cover_photo link to upload one.'
                : 'No cover photo yet (an event has one photo, its cover). Two ways to add it: a public https link to the image, sent as cover_photo_url with the edit tool, or the add_cover_photo link, which opens this event in their dashboard to upload it. A photo pasted in the chat cannot be sent.',
        ];
    }
}
