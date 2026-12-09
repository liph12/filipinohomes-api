<?php

namespace App\Services\AiActions;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Mcp\Support\Refusal;
use App\Models\CompanyEvent;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\Kinds\EventChangeAction;
use App\Services\AiActions\Kinds\EventCoverAction;
use App\Services\AiActions\Kinds\EventCreateAction;
use App\Services\Events\AgentEventPlacement;
use App\Services\Events\Canonical;
use App\Services\Events\CompanyEventWriter;
use App\Services\Events\EventPlacementWords;
use App\Services\Events\EventSeats;
use App\Services\Events\EventSummary;
use App\Support\LeftCompany;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * What the event tools do (fh_event_prepare, my_event_prepare), kept out of app/Mcp because it writes: a tool only
 * hands over what it was asked and tells the answer.
 *
 *  - A NEW event is saved at once, but never public and never open to registrations, because the public cannot see it
 *    yet: the person adds its photo and makes it public on the website. It goes through CompanyEventWriter as the person,
 *    and a done row of it is kept (PendingActions::runNow), which is also what the limit on how many a person may save in
 *    a day is counted from. An agent or a team leader needs a page of their own first (the event is saved to it): without
 *    one it is refused, with the link to make it, before anything is asked or counted. An admin's new event is a company event.
 *  - A CHANGE to an event that exists is only proposed (PendingActions::propose): the person reads it, before and after,
 *    on the confirm page and presses the button (EventChangeAction). That includes making it public or opening
 *    registrations, which is the part everyone can see.
 *
 * An admin may do either for any event; an agent or a team leader only for the events they created (the rule of
 * CompanyEventController::mustManage), and an event that is not theirs is answered like one that does not exist.
 *
 * The days, the video and the sign-up questions go through the writer like every other field, and what it makes of them
 * (the days padded to their number, the questions with the keys it gave them) is what is kept in the payload, so what a
 * person confirms is exactly what is saved. The map pin is the person's to set in the editor: Claude has no way to.
 */
final class EventPreparer
{
    /** What the audit says made it: the labels the dashboard's own form uses. */
    private const SOURCE_ADMIN = 'admin_company_events';

    private const SOURCE_AGENT = 'agent_company_events';

    /** The flags of the form that a new event does not take from here. */
    private const NOT_FOR_A_NEW_EVENT = ['is_public', 'registration_open'];

    /** The map pin: set by the person in the event's editor, never from here. */
    private const PIN = ['place_lat', 'place_lng', 'place_id'];

    /** What the writer works out from what it is given, and so what the payload keeps in its place (the days padded, the questions with their keys). */
    private const CLEANED = ['event_days', 'day_times', 'day_seats', 'video_url', 'registration_fields'];

    /** How long an identical save is taken for the same call again. */
    private const REPEAT_MINUTES = 5;

    public function __construct(
        private readonly PendingActions $actions,
        private readonly CompanyEventWriter $writer,
        private readonly AgentEventPlacement $placement,
    ) {}

    public static function savesPerDay(): int
    {
        return (int) config('fhmcp.actions.event_saves_per_day', 10);
    }

    /**
     * Saves a new event that is not visible to the public yet and is not taking sign-ups yet.
     *
     * @param  array<string, mixed>  $fields  the form's fields (is_public and registration_open are not taken)
     * @return array{event: array<string, mixed>, action: McpPendingAction, open_to_finish: string, public_link: ?string, also_at: ?string, notes: list<string>, not_set_yet: list<string>}
     *
     * @throws ValidationException when the form's rules say no (nothing is saved)
     * @throws Refusal when an agent has no page of their own yet, or the person has saved as many as are allowed in a day
     */
    public function saveNew(McpActor $actor, array $fields): array
    {
        $notes = [];
        $role = $actor->role;
        $forAgent = null;

        // An agent's or a team leader's event is saved to their own page: no page, no event (before anything is asked or counted).
        if ($role !== McpRole::Admin) {
            $standing = $this->placement->standing($actor->user);

            if ($standing['host'] === null) {
                $message = AgentEventPlacement::refusalMessage($standing['refusal']);

                throw new Refusal($standing['refusal'] === AgentEventPlacement::NO_PAGE ? $message.' Open the Website Builder to make it: '.McpLinks::websiteBuilder() : $message);
            }

            $forAgent = (int) $standing['host']->id;
        }

        if (array_intersect(self::NOT_FOR_A_NEW_EVENT, array_keys($fields)) !== []) {
            $notes[] = 'A new event is not visible to the public yet and is not taking sign-ups yet, so those two choices were not used. Make it public and open sign-ups on the website when it is ready.';
        }

        if (($fields['placement'] ?? null) !== null && ($forAgent === null || ! $this->placement->mayChoose())) {
            $notes[] = $forAgent === null
                ? 'Where the event appears was not used: a company event always appears on the Filipino Homes events page.'
                : 'Where the event appears was not used: for now, events appear on the person\'s own page.';
        }

        $fields = self::normalize(Arr::except($fields, [...self::NOT_FOR_A_NEW_EVENT, ...self::PIN]));

        // The form's own rules (everything required to create), before anything is saved or counted; and what the writer made of the days,
        // the questions and where it appears is what is kept.
        $prepared = $this->writer->prepare($fields, creating: true, forAgent: $forAgent);
        $fields = array_merge(Arr::except($fields, ['placement']), array_intersect_key($prepared, array_flip([...self::CLEANED, 'placement'])));
        $this->mayStillSave($actor->user);

        $action = $this->actions->runNow(
            $actor->user, $role, EventCreateAction::KEY, $fields, 'event', null,
            function (McpPendingAction $running) use ($actor, $fields, $role, $forAgent): array {
                // The count again, now that this row is in it and the person's own row is locked: two saves at once cannot both slip under the limit.
                User::query()->whereKey($actor->user->id)->lockForUpdate()->first(['id']);

                // The same call twice (a retry, or two at once) is one event: what was saved a moment ago is not saved again.
                // Compared as the values they are: a JSON column hands the keys back in an order of its own, which `===` on arrays reads as another call.
                $again = McpPendingAction::query()->where('user_id', $actor->user->id)->where('kind', EventCreateAction::KEY)->where('id', '!=', $running->id)
                    ->where('created_at', '>', now()->subMinutes(self::REPEAT_MINUTES))->get()->first(fn (McpPendingAction $earlier): bool => Canonical::same((array) $earlier->payload, $fields));

                if ($again !== null) {
                    throw new Refusal('An event with exactly these details was saved a moment ago, so nothing new was saved. Change a detail if a second event is meant.');
                }

                if ($this->savedToday($actor->user) > self::savesPerDay()) {
                    throw $this->overTheLimit();
                }

                $event = $this->writer->create($fields + ['is_public' => false, 'registration_open' => false], $actor->user->id, $this->source($role), $forAgent);

                return [
                    'message' => 'Saved "'.$event->title.'". It is not visible to the public yet and is not taking sign-ups yet. Add its photo and make it public on the Events page.',
                    'link' => McpLinks::eventPhotos($role, (int) $event->id),
                    'record_id' => (int) $event->id,
                ];
            },
            $actor->key,
            $actor->connection,
        );

        $event = CompanyEvent::query()->findOrFail($action->record_id);
        $where = $this->placement->effective($event);

        return [
            'event' => $this->describe($event, $forAgent !== null),
            'action' => $action,
            'open_to_finish' => McpLinks::eventPhotos($role, (int) $event->id),
            // Its address is known from the moment it is saved (the slug is made on creation), but nobody can open it until it is made public.
            // It follows where the event appears: the events page's, or the address under the agent's own page; the second one when it is on both.
            'public_link' => RecordLinks::eventAddress($event->slug === null ? null : (string) $event->slug, $where),
            'also_at' => RecordLinks::eventAlsoAt($event->slug === null ? null : (string) $event->slug, $where),
            'notes' => $notes,
            'not_set_yet' => $this->notSetYet($event),
        ];
    }

    /**
     * Prepares a change to an event for the person to confirm. Nothing is changed. An agent needs no page to change an event they
     * already have; where it appears is only for an agent's event, and only while agents may choose (the writer says so).
     *
     * @param  array<string, mixed>  $fields  only the form's fields to change
     * @return array{action: McpPendingAction, preview: Preview, event: array<string, mixed>, told: list<string>}
     *
     * @throws ValidationException when a rule of the form says no
     * @throws Refusal when there is no such event for this person, or nothing would change
     */
    public function propose(McpActor $actor, int $eventId, array $fields): array
    {
        $event = $this->manageable($actor, $eventId);
        $fields = self::normalize(Arr::only($fields, array_keys(EventChangeAction::FIELDS)));

        // No placement named is no change to it (an empty one must not read as "remove it").
        if (array_key_exists('placement', $fields) && $fields['placement'] === null) {
            unset($fields['placement']);
        }

        // While agents may not choose, asking to change where an agent's event appears is refused whatever the value: one equal to what is
        // stored is not "nothing to change" (an old event stored as "both" is shown on its page only now, so that would be untrue).
        if (array_key_exists('placement', $fields) && $event->isAgentEvent() && ! $this->placement->mayChoose()) {
            throw ValidationException::withMessages(['placement' => [AgentEventPlacement::LOCKED_MESSAGE]]);
        }

        if ($fields === []) {
            throw new Refusal('Nothing to change: say at least one thing that should be different.');
        }

        // The same rules as the form, against the event as it is now (an end before the start is refused here too).
        $fields = array_merge($fields, array_intersect_key($this->writer->prepare($fields, creating: false, event: $event), array_flip(self::CLEANED)));
        $changed = EventChangeAction::changed($event, $fields);

        if ($changed === []) {
            throw new Refusal('Nothing to change: the event already has these values.');
        }

        // What the answer says is worked out before the change is saved, so that a failure here leaves nothing waiting that the
        // caller was told was not prepared.
        $kind = ActionKinds::for(EventChangeAction::KEY);
        $preview = $kind->preview(new McpPendingAction(['user_id' => $actor->user->id, 'role' => $actor->role->value, 'kind' => EventChangeAction::KEY, 'record_type' => 'event', 'record_id' => (int) $event->id, 'payload' => $changed]), $actor->user);
        $own = (int) $event->created_by === (int) $actor->user->id;
        $described = $this->describe($event, $own);

        $action = $this->actions->propose($actor->user, $actor->role, EventChangeAction::KEY, $changed, 'event', (int) $event->id, $actor->key, $actor->connection);

        return ['action' => $action, 'preview' => $preview, 'event' => $described, 'told' => EventChangeAction::clientLines($event, $changed, $own)];
    }

    /**
     * A one-time address for the cover photo of an event that is not public yet. Only one that is not: a photo on a public event is a
     * change people see, and those are made on the website, in the event's editor.
     *
     * @return array{event_id: int, upload_url: string, editor_link: string}
     *
     * @throws Refusal when there is no such event for this person, or it is already public
     */
    public function coverUploadLink(McpActor $actor, int $eventId): array
    {
        $event = $this->manageable($actor, $eventId);
        $editor = McpLinks::eventPhotos($actor->role, (int) $event->id);

        if ($event->is_public) {
            throw new Refusal('That event is already on the public site, so its photo is changed on the website, not from here: '.$editor);
        }

        return ['event_id' => (int) $event->id, 'upload_url' => $this->writer->coverUploadUrl($event, (int) $actor->user->id), 'editor_link' => $editor];
    }

    /**
     * The "Add cover photo" box in the chat (EventCoverApp, via event_cover_photo) for an event that is not public yet: which
     * event it is for and whether it has a photo. A public event's photo is changed in its editor, as for the upload address.
     *
     * @return array{event_id: int, title: string, has_cover_photo: bool, editor_link: string}
     *
     * @throws Refusal
     */
    public function coverBox(McpActor $actor, int $eventId): array
    {
        $event = $this->notPublicForCover($actor, $eventId);

        return [
            'event_id' => (int) $event->id,
            'title' => (string) $event->title,
            'has_cover_photo' => $event->livePhotos()->exists(),
            'editor_link' => McpLinks::eventPhotos($actor->role, (int) $event->id),
        ];
    }

    /**
     * Saves the photo the person chose in the box (event_cover_from_app, the box's own call) as the cover of an event that is
     * not public yet, through the dashboard's writer: checked and re-encoded like an upload, replacing the photo it had. The public
     * sees nothing of such an event, so this is made at once, like the upload address; the person makes it public on the website.
     *
     * @return array{event_id: int, cover_photo: string}
     *
     * @throws Refusal
     */
    public function coverFromBox(McpActor $actor, int $eventId, string $base64): array
    {
        $event = $this->notPublicForCover($actor, $eventId);
        $this->mayStillAddCover($actor->user);

        $thumb = '';

        try {
            // Kept as a done row (what Claude did, and the day's count), with the photo's audit rows tagged as done through an AI.
            // If the photo is refused nothing is kept; the row and the photo are one transaction.
            $this->actions->runNow(
                $actor->user, $actor->role, EventCoverAction::KEY, ['event_id' => (int) $event->id], 'event', (int) $event->id,
                function (McpPendingAction $running) use ($actor, $event, $base64, &$thumb): array {
                    // The count again, now that this row is in it and the person's own row is locked: two at once cannot both slip under the limit.
                    User::query()->whereKey($actor->user->id)->lockForUpdate()->first(['id']);

                    if ($this->coversToday($actor->user) > self::coversPerDay()) {
                        throw $this->overTheCoverLimit();
                    }

                    $thumb = (string) $this->writer->coverFromBase64($event, $base64, (int) $actor->user->id)->thumb_url;

                    return [
                        'message' => 'Added the cover photo of "'.$event->title.'". The event is not visible to the public yet: make it public on the Events page when it is ready.',
                        'link' => McpLinks::eventPhotos($actor->role, (int) $event->id),
                        'link_label' => 'Open the event',
                        'record_id' => (int) $event->id,
                    ];
                },
                $actor->key,
                $actor->connection,
            );
        } catch (\RuntimeException $e) {
            throw new Refusal($e->getMessage());
        }

        return ['event_id' => (int) $event->id, 'cover_photo' => $thumb];
    }

    public static function coversPerDay(): int
    {
        return (int) config('fhmcp.actions.event_covers_per_day', 20);
    }

    /** How many cover photos this person has added from the box in the last 24 hours, by the rows kept of them. */
    private function coversToday(User $person): int
    {
        return McpPendingAction::query()->where('user_id', $person->id)->where('kind', EventCoverAction::KEY)->where('created_at', '>', now()->subDay())->count();
    }

    /** @throws Refusal */
    private function mayStillAddCover(User $person): void
    {
        if ($this->coversToday($person) >= self::coversPerDay()) {
            throw $this->overTheCoverLimit();
        }
    }

    private function overTheCoverLimit(): Refusal
    {
        return new Refusal('This person has already added '.self::coversPerDay().' cover photos through Claude in the last 24 hours. More can be added tomorrow, or on the Events page of the website.');
    }

    /** @throws Refusal */
    private function notPublicForCover(McpActor $actor, int $eventId): CompanyEvent
    {
        $event = $this->manageable($actor, $eventId);

        if ($event->is_public) {
            throw new Refusal('That event is already on the public site, so its photo is changed on the website, not from here: '.McpLinks::eventPhotos($actor->role, (int) $event->id));
        }

        return $event;
    }

    /**
     * A live event this person may manage: any for an admin, their own for an agent or a team leader. Anything else is
     * answered as an event that is not there, so nobody learns of other people's events. So is the event of an agent who
     * has left Filipino Homes (LeftCompany): a company event, or an inactive agent's, stays.
     *
     * @throws Refusal
     */
    private function manageable(McpActor $actor, int $eventId): CompanyEvent
    {
        $live = CompanyEvent::live();
        $event = LeftCompany::excludeAgents($live, $live->qualifyColumn('agent_id'))->find($eventId);

        if ($event === null || ($actor->role !== McpRole::Admin && (int) $event->created_by !== (int) $actor->user->id)) {
            throw new Refusal('There is no event like that among the ones this person can change. Check their list of events and choose one from it.');
        }

        return $event;
    }

    /**
     * The form's values as the dashboard would have them: text trimmed, and an empty one as nothing (the dashboard turns
     * an empty box into null before the rules run), a number as a number and a flag as a flag.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     *
     * @throws ValidationException for a title, place or start that is empty
     */
    private static function normalize(array $fields): array
    {
        foreach ($fields as $name => $value) {
            if (is_string($value) && ! in_array($name, ['is_public', 'registration_open'], true)) {
                $value = trim($value);
                $fields[$name] = $value === '' ? null : $value;
            }
        }

        // A flag is a flag whichever way it was written (true, 1, "1"): the rule lets those through, and what follows (the
        // button's label, the preview) reads it as one.
        foreach (['is_public', 'registration_open'] as $flag) {
            if (array_key_exists($flag, $fields)) {
                $fields[$flag] = filter_var($fields[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        foreach (['title' => 'title', 'place' => 'place', 'starts_at' => 'start time'] as $name => $label) {
            if (array_key_exists($name, $fields) && $fields[$name] === null) {
                throw ValidationException::withMessages([$name => "The {$label} cannot be empty."]);
            }
        }

        return $fields;
    }

    /** How many events this person has saved from here in the last 24 hours, by the rows kept of them. */
    private function savedToday(User $person): int
    {
        return McpPendingAction::query()->where('user_id', $person->id)->where('kind', EventCreateAction::KEY)->where('created_at', '>', now()->subDay())->count();
    }

    private function mayStillSave(User $person): void
    {
        if ($this->savedToday($person) >= self::savesPerDay()) {
            throw $this->overTheLimit();
        }
    }

    private function overTheLimit(): Refusal
    {
        return new Refusal('This person has already saved '.self::savesPerDay().' events through Claude in the last 24 hours. More can be saved tomorrow, or on the Events page of the website.');
    }

    private function source(McpRole $role): string
    {
        return $role === McpRole::Admin ? self::SOURCE_ADMIN : self::SOURCE_AGENT;
    }

    /**
     * What a new event still lacks that the form can have, so that Claude can offer it: a video link, questions on the
     * sign-up form, a seat limit, and the venue pin (which only the person sets, on the website).
     *
     * @return list<string>
     */
    private function notSetYet(CompanyEvent $event): array
    {
        $lacks = [];

        if (EventSummary::video($event) === null) {
            $lacks[] = 'a video link';
        }
        if (EventSummary::questions($event) === null) {
            $lacks[] = 'extra sign-up questions (the form asks name, email and mobile number)';
        }
        if ($event->capacity === null && (array) ($event->day_seats ?? []) === []) {
            $lacks[] = 'a seat limit';
        }
        if (! EventSummary::venuePinned($event)) {
            $lacks[] = 'the venue\'s pin on the map (added on the website when the event is finished)';
        }

        return $lacks;
    }

    /**
     * The event as the tool answers: its values in words (times as the dashboard shows them), where it appears, not public and
     * not taking sign-ups when it was just made, and no public page until it is published. The days come as lines of seats in words, the
     * video as the provider it is on, and the sign-up questions as a list in a box that says an agent wrote them
     * (EventSummary).
     *
     * @param  bool  $own  the person is the one who made it (it is "your page"; else "the agent's page")
     * @return array<string, mixed>
     */
    private function describe(CompanyEvent $event, bool $own): array
    {
        $tz = $event->timezone ?: 'Asia/Manila';
        $wall = fn (?Carbon $at): ?string => $at?->clone()->setTimezone($tz)->format('Y-m-d H:i');

        return [
            'id' => (int) $event->id,
            'title' => (string) $event->title,
            'place' => (string) $event->place,
            'starts' => $wall($event->starts_at),
            'ends' => $wall($event->ends_at),
            'times' => $tz === 'Asia/Manila' ? 'Manila time' : $tz,
            // Written by an agent: boxed, and cut, as every text someone wrote is when it goes to the AI.
            'description' => ClientText::fence($event->description, 400, 'an agent'),
            'seats' => $event->capacity,
            'days' => $event->dayCount(),
            'schedule' => EventSummary::days($event, EventSeats::takenByDay([$event])[$event->id] ?? null),
            'video' => EventSummary::video($event),
            'venue_pinned' => EventSummary::venuePinned($event),
            'sign_up_questions' => EventSummary::questions($event),
            // Where the public can find it now (the setting, the agent's choice and their page together), in words.
            'appears_on' => EventPlacementWords::inEffect($this->placement->effective($event), $own),
            'shown_on_public_site' => (bool) $event->is_public,
            // Whether the form takes sign-ups now: the switch, and not past the automatic close.
            'accepting_registrations' => $event->acceptsRegistrations(),
            'has_photo' => $event->livePhotos()->exists(),
        ];
    }
}
