<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Models\CompanyEvent;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionRefused;
use App\Services\AiActions\Preview;
use App\Services\Events\AgentEventPlacement;
use App\Services\Events\Canonical;
use App\Services\Events\CompanyEventWriter;
use App\Services\Events\EventPlacementWords;
use App\Services\Events\EventSeats;
use App\Services\Events\EventVideo;
use App\Services\Events\RegistrationFields;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A change to a company event that Claude prepared and the person confirms on the website (docs/mcp.md, "Changes"): the
 * same edit the dashboard's Edit event form makes, through the same CompanyEventWriter. The payload is only the form's
 * fields that would change, in the form's own values (times are wall clocks in the event's timezone). The confirm page
 * shows each of them before and after, and what follows (the event goes public, registration opens, how many people
 * already signed up: a number, never who), read from the event as it is when the page asks.
 *
 * The days, the video and the sign-up questions are changed here too (the map pin is not: Claude cannot set one). The days
 * are three fields that go together (how many, each day's time, each day's seats), and the questions are the whole list
 * the form should have afterwards, with the keys the writer made: a change that adds a question carries its key, so the
 * person confirms exactly what is saved. Lists are compared as the values they stand for (trailing empty days do not count,
 * and neither does the order of an object's keys), so padding a list to the number of days is not a change.
 *
 * Who may: an admin, any event; an agent or team leader, an event they created: the dashboard's own rule
 * (CompanyEventController::mustManage). The event's link (its slug) is never changed by an edit.
 *
 * Where an agent's event appears (`placement`) is a change like the others, with the same rule as the dashboard's: only for an
 * agent's event, and only while agents may choose (the writer refuses it otherwise, and the page then says so before the
 * button). The consequences say whether the event leaves or joins the Filipino Homes events page and the agent's own page.
 */
final class EventChangeAction implements ActionKind
{
    public const KEY = 'event_change';

    /** The form's fields a change may name, and what each is called to a person. */
    public const FIELDS = [
        'title' => 'Title',
        'place' => 'Place',
        'starts_at' => 'Starts',
        'ends_at' => 'Ends',
        'description' => 'Description',
        'capacity' => 'Seats',
        'is_public' => 'Shown on the public site',
        'registration_open' => 'Accepting registrations',
        'event_days' => 'Number of days',
        'day_times' => 'Day times',
        'day_seats' => 'Seats per day',
        'video_url' => 'Video link',
        'registration_fields' => 'Sign-up questions',
        'placement' => 'Where it appears',
    ];

    /** The audit's source for an edit made as an admin, and as an agent: the labels the dashboard's own form uses. */
    private const SOURCE_ADMIN = 'admin_company_events';

    private const SOURCE_AGENT = 'agent_company_events';

    public function __construct(private readonly CompanyEventWriter $writer) {}

    public static function key(): string
    {
        return self::KEY;
    }

    public function confirmable(): bool
    {
        return true;
    }

    public function title(McpPendingAction $action): string
    {
        $title = CompanyEvent::query()->whereKey($action->record_id)->value('title');

        return $title === null ? 'Change an event' : 'Change event: '.$title;
    }

    public function openPath(McpPendingAction $action): string
    {
        return '/connect/action?id='.$action->public_id;
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        $role = McpRole::of($person) ?? McpRole::Agent;
        $event = CompanyEvent::live()->find($action->record_id);

        if ($event === null) {
            return new Preview('Change an event', ['type' => 'event', 'label' => 'An event that no longer exists', 'link' => null], [], [], 'Save changes', 'This event no longer exists, so it cannot be changed.');
        }

        $payload = (array) $action->payload;
        $changed = self::changed($event, $payload);
        $tz = $event->timezone ?: 'Asia/Manila';
        $current = self::current($event);
        $own = (int) $event->created_by === (int) $person->id;

        $rows = [];
        foreach ($changed as $field => $value) {
            $rows[] = ['label' => self::FIELDS[$field], 'before' => self::say($field, $current[$field], $tz, $own), 'after' => self::say($field, $value, $tz, $own)];
        }

        $label = count($changed) === 0 ? 'the event' : implode(', ', array_map(fn (string $field): string => Str::lower(self::FIELDS[$field]), array_keys($changed)));
        $publishes = isset($changed['is_public']) && $changed['is_public'] === true;

        return new Preview(
            'Change the event "'.$event->title.'": '.$label,
            ['type' => 'event', 'label' => (string) $event->title, 'link' => McpLinks::eventEditor($role, (int) $event->id)],
            $rows,
            self::consequences($event, $changed, $own),
            $publishes ? 'Publish event' : 'Save changes',
            $this->blocked($event, $changed),
        );
    }

    /** The event's own values for the fields at stake, and when it was last saved: anything another person does moves it. */
    public function fingerprint(McpPendingAction $action): string
    {
        $event = CompanyEvent::live()->find($action->record_id);

        if ($event === null) {
            return hash('sha256', 'event_change|gone|'.$action->record_id);
        }

        $current = self::current($event);
        $atStake = array_intersect_key($current, array_flip(array_keys((array) $action->payload)));
        ksort($atStake);

        return hash('sha256', 'event_change|'.$event->id.'|'.json_encode($atStake).'|'.$event->updated_at?->format('Y-m-d H:i:s.u'));
    }

    /** An admin, or the agent or team leader who created the event (a deleted one is still theirs: the page then says it is gone). */
    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        $role = McpRole::of($person);

        if ($role === McpRole::Admin) {
            return true;
        }

        if ($role === null) {
            return false;
        }

        $creator = CompanyEvent::query()->whereKey($action->record_id)->value('created_by');

        return $creator !== null && (int) $creator === (int) $person->id;
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        $role = McpRole::of($person) ?? McpRole::Agent;

        if (! $this->mayConfirm($action, $person)) {
            throw new ActionRefused('This event is not yours to change.');
        }

        $event = CompanyEvent::live()->find($action->record_id) ?? throw new ActionRefused('This event no longer exists, so it cannot be changed.');
        $changed = self::changed($event, (array) $action->payload);

        if ($changed === []) {
            throw new ActionRefused('Nothing to change: the event already has these values.');
        }

        // The dashboard's own edit: the same rules, the same saved row, the same audit and the same refresh of the public pages.
        $saved = $this->writer->update($event, $changed, $role === McpRole::Admin ? self::SOURCE_ADMIN : self::SOURCE_AGENT);

        // Its public page, where the event is shown and public; else its editor.
        $page = RecordLinks::eventPublicPage($saved->slug === null ? null : (string) $saved->slug, (bool) $saved->is_public, app(AgentEventPlacement::class)->effective($saved));

        return [
            'message' => 'Saved the changes to "'.$saved->title.'": '.implode(', ', array_map(fn (string $field): string => Str::lower(self::FIELDS[$field]), array_keys($changed))).'.',
            'link' => $page ?? McpLinks::eventEditor($role, (int) $saved->id),
            'link_label' => $page !== null ? 'Open the event page' : 'Open the event',
        ];
    }

    /**
     * The event's values as the form holds them: wall clocks in its own timezone, "no end" and "unlimited" as null.
     *
     * @return array<string, mixed>
     */
    public static function current(CompanyEvent $event): array
    {
        $tz = $event->timezone ?: 'Asia/Manila';
        $wall = fn (?Carbon $at): ?string => $at?->clone()->setTimezone($tz)->format('Y-m-d\TH:i');

        return [
            'title' => (string) $event->title,
            'place' => (string) $event->place,
            'starts_at' => $wall($event->starts_at),
            'ends_at' => $wall($event->ends_at),
            'description' => $event->description,
            'capacity' => $event->capacity,
            'is_public' => (bool) $event->is_public,
            'registration_open' => (bool) $event->registration_open,
            'event_days' => $event->dayCount(),
            'day_times' => array_slice(array_pad(array_values((array) ($event->day_times ?? [])), $event->dayCount(), null), 0, $event->dayCount()),
            'day_seats' => array_slice(array_pad(array_values((array) ($event->day_seats ?? [])), $event->dayCount(), null), 0, $event->dayCount()),
            'video_url' => EventVideo::clean($event->video_url),
            'registration_fields' => RegistrationFields::stored($event->registration_fields),
            // Where an agent's event appears, as stored (null for a company event, which has no choice).
            'placement' => in_array($event->placement, CompanyEvent::PLACEMENTS, true) ? (string) $event->placement : null,
        ];
    }

    /**
     * What of a payload would really change the event: the fields it names whose value differs from the event's now.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function changed(CompanyEvent $event, array $payload): array
    {
        $current = self::current($event);
        $changed = [];

        foreach (array_keys(self::FIELDS) as $field) {
            if (array_key_exists($field, $payload) && ! self::same($field, $current[$field], $payload[$field])) {
                $changed[$field] = $payload[$field];
            }
        }

        return $changed;
    }

    private static function same(string $field, mixed $now, mixed $new): bool
    {
        return match ($field) {
            'description' => (string) $now === (string) $new,
            'capacity' => ($now === null ? null : (int) $now) === ($new === null ? null : (int) $new),
            'is_public', 'registration_open' => (bool) $now === (bool) $new,
            'event_days' => (int) $now === (int) $new,
            'day_times' => Canonical::same(self::dayTimes($now), self::dayTimes($new)),
            'day_seats' => Canonical::same(self::daySeats($now), self::daySeats($new)),
            'video_url' => (string) EventVideo::clean($now) === (string) EventVideo::clean($new),
            'registration_fields' => Canonical::same(RegistrationFields::stored($now), RegistrationFields::stored($new)),
            'placement' => (string) $now === (string) $new,
            default => $now === $new,
        };
    }

    /**
     * The day times that count: each day's own time, day 1's never (it is the start), the empty ones at the end dropped.
     *
     * @return list<string|null>
     */
    private static function dayTimes(mixed $list): array
    {
        $times = array_values((array) $list);

        if ($times !== []) {
            $times[0] = null;
        }

        return self::withoutTrailingNulls($times);
    }

    /** @return list<int|null> each day's own seats, the empty ones at the end dropped */
    private static function daySeats(mixed $list): array
    {
        return self::withoutTrailingNulls(array_map(fn (mixed $seat): ?int => $seat === null ? null : (int) $seat, array_values((array) $list)));
    }

    /**
     * @param  list<mixed>  $list
     * @return list<mixed>
     */
    private static function withoutTrailingNulls(array $list): array
    {
        while ($list !== [] && end($list) === null) {
            array_pop($list);
        }

        return $list;
    }

    /**
     * Why it cannot be confirmed now: nothing would change, or a rule of the form fails against the event as it is now
     * (an end before the start, after someone moved the start).
     *
     * @param  array<string, mixed>  $changed
     */
    private function blocked(CompanyEvent $event, array $changed): ?string
    {
        if ($changed === []) {
            return 'Nothing would change: the event already has these values.';
        }

        try {
            $this->writer->prepare($changed, creating: false, event: $event);
        } catch (ValidationException $e) {
            return (string) (collect($e->errors())->flatten()->first() ?? 'That change is not valid any more.');
        }

        return null;
    }

    /**
     * What follows from it, from the event as it is. How many people signed up is a number; who they are stays on the
     * dashboard. Nothing here quotes a question or a choice a person typed: the rows above show those, and these lines
     * also go to Claude.
     *
     * @param  array<string, mixed>  $changed
     * @param  bool  $own  the person who reads it made the event ("your page"; else "the agent's page")
     * @return list<string>
     */
    private static function consequences(CompanyEvent $event, array $changed, bool $own = true): array
    {
        $after = array_merge(self::current($event), $changed);
        $lines = [];

        if (isset($changed['is_public'])) {
            $lines[] = $changed['is_public']
                ? 'The event becomes visible on the public site, on its own page.'
                : 'The event is taken off the public site. Its page stops showing it.';
        }

        if (isset($changed['registration_open'])) {
            if ($changed['registration_open']) {
                $seats = $after['capacity'] === null ? 'unlimited seats' : self::seats((int) $after['capacity']);
                $lines[] = 'Registration opens, with '.$seats.'.';

                if (! $after['is_public']) {
                    $lines[] = 'The event is not shown on the public site, so nobody can see the registration form yet.';
                }
            } else {
                $lines[] = 'Registration closes. Nobody new can sign up.';
            }
        }

        if (isset($changed['placement'])) {
            $lines = array_merge($lines, self::placementConsequences($event, (string) $changed['placement'], (bool) $after['is_public'], $own));
        }

        // The writer drops a map pin when the place's text changes (it marked the old place): the person is told before the button.
        if (array_key_exists('place', $changed) && trim((string) $changed['place']) !== trim((string) $event->place)
            && ($event->place_lat !== null || $event->place_lng !== null || $event->place_id !== null)) {
            $lines[] = 'The venue\'s map pin is removed, because it marked the old place. The person pins the new place in the event\'s editor.';
        }

        $signedUp = (int) $event->registrations()->count();

        if ($signedUp > 0 && array_intersect(['starts_at', 'ends_at', 'place', 'capacity', 'is_public', 'registration_open', 'event_days', 'day_times', 'day_seats'], array_keys($changed)) !== []) {
            $lines[] = $signedUp === 1 ? '1 person has already registered for this event.' : $signedUp.' people have already registered for this event.';

            if (isset($changed['capacity']) && $changed['capacity'] !== null && $after['event_days'] === 1 && $signedUp > (int) $changed['capacity']) {
                $lines[] = 'That is more than the new number of seats. Nobody is removed, and nobody new can sign up.';
            }
        }

        return array_merge($lines, self::dayConsequences($event, $changed, $after), self::questionConsequences($event, $changed, $signedUp));
    }

    /**
     * What a new placement does: whether the event leaves or joins the Filipino Homes events page and the agent's own page, from
     * where it is shown now to where it would be (the setting and the agent's page counted).
     *
     * @return list<string>
     */
    private static function placementConsequences(CompanyEvent $event, string $new, bool $public, bool $own): array
    {
        $placement = app(AgentEventPlacement::class);
        $before = $placement->effective($event);
        $after = $placement->effective($event, AgentEventPlacement::CHOOSE, $new);
        $page = $own ? 'your page' : 'the agent\'s page';
        $later = $public ? '' : ' once it is public';
        $lines = [];

        if ($before['on_main'] && ! $after['on_main']) {
            $lines[] = 'The event leaves the Filipino Homes events page.';
        } elseif (! $before['on_main'] && $after['on_main']) {
            $lines[] = 'The event appears on the Filipino Homes events page'.$later.'.';
        }

        if ($before['on_agent_page'] && ! $after['on_agent_page']) {
            $lines[] = 'The event leaves '.$page.'.';
        } elseif (! $before['on_agent_page'] && $after['on_agent_page']) {
            $lines[] = 'The event appears on '.$page.$later.'.';
        } elseif (! $after['on_agent_page'] && $new !== CompanyEvent::PLACEMENT_EVENTS_PAGE) {
            $lines[] = ucfirst($page).' is not there to show it: '.($own ? 'you have no page of your own' : 'the agent has no page of their own').'.';
        }

        return $lines;
    }

    /**
     * What the days of the event do to the people who signed up: a day that goes away, and a day whose seats are now fewer than its sign-ups.
     *
     * @param  array<string, mixed>  $changed
     * @param  array<string, mixed>  $after  the event's values once the change is made
     * @return list<string>
     */
    private static function dayConsequences(CompanyEvent $event, array $changed, array $after): array
    {
        if (array_intersect(['event_days', 'day_seats', 'capacity'], array_keys($changed)) === [] || $event->registrations()->doesntExist()) {
            return [];
        }

        $registrations = $event->registrations()->get(['id', 'days']);
        $days = (int) $after['event_days'];
        $lines = [];

        $dropped = $registrations->filter(fn ($registration): bool => $registration->days !== null && (array) $registration->days !== [] && max((array) $registration->days) > $days)->count();

        if ($dropped > 0) {
            $lines[] = $dropped === 1
                ? '1 person signed up for a day that this removes. Their sign-up is kept as it is.'
                : $dropped.' people signed up for a day that this removes. Their sign-ups are kept as they are.';
        }

        if ($days > 1) {
            foreach (EventSeats::countDays($registrations, $days) as $index => $taken) {
                $seats = ((array) $after['day_seats'])[$index] ?? $after['capacity'];

                if ($seats !== null && $taken > (int) $seats) {
                    $lines[] = 'Day '.($index + 1).' already has '.$taken.' sign-ups, more than its '.self::seats((int) $seats).'. Nobody is removed, and nobody new can sign up for that day.';
                }
            }
        }

        return $lines;
    }

    /**
     * What changing the form's questions does to the people who signed up already: the answers of a question that is removed
     * are kept (and still exported), and a new question is asked of new sign-ups only.
     *
     * @param  array<string, mixed>  $changed
     * @return list<string>
     */
    private static function questionConsequences(CompanyEvent $event, array $changed, int $signedUp): array
    {
        if (! array_key_exists('registration_fields', $changed) || $signedUp === 0) {
            return [];
        }

        $before = array_column(RegistrationFields::stored($event->registration_fields), null, 'key');
        $kept = array_column(RegistrationFields::stored($changed['registration_fields']), 'key');
        $answers = EventSeats::answerCounts($event);
        $lines = [];

        $removed = array_filter(array_keys($before), fn (string $key): bool => ! in_array($key, $kept, true) && ($answers[$key] ?? 0) > 0);

        if ($removed !== []) {
            $count = array_sum(array_map(fn (string $key): int => $answers[$key], $removed));
            $lines[] = count($removed) === 1
                ? 'A question that people already answered is removed ('.$count.' '.($count === 1 ? 'answer' : 'answers').'). The answers are kept and still exported.'
                : count($removed).' questions that people already answered are removed ('.$count.' answers in all). The answers are kept and still exported.';
        }

        if (array_diff($kept, array_keys($before)) !== []) {
            $lines[] = 'New questions are asked of new sign-ups only: the '.($signedUp === 1 ? 'person who registered is' : $signedUp.' people who registered are').' not asked again.';
        }

        return $lines;
    }

    private static function seats(int $count): string
    {
        return $count === 1 ? '1 seat' : $count.' seats';
    }

    /** A value in words, as the dashboard shows it. `$own`: the person who reads it made the event. */
    private static function say(string $field, mixed $value, string $tz, bool $own = true): string
    {
        return match ($field) {
            'starts_at', 'ends_at' => $value === null || $value === '' ? 'No end time' : Carbon::createFromFormat('Y-m-d\TH:i', (string) $value, 'UTC')->format('D, M j, Y, g:i A').' ('.($tz === 'Asia/Manila' ? 'Manila time' : $tz).')',
            // All of it: what the person presses the button on is what is saved, so nothing is cut from what they read.
            'description' => $value === null || trim((string) $value) === '' ? 'No description' : (string) $value,
            'capacity' => $value === null ? 'Unlimited' : self::seats((int) $value),
            'is_public', 'registration_open' => $value ? 'Yes' : 'No',
            'event_days' => (int) $value === 1 ? '1 day' : (int) $value.' days',
            'day_times' => self::sayDayTimes((array) $value),
            'day_seats' => self::sayDaySeats((array) $value),
            'video_url' => EventVideo::clean($value) ?? 'No video',
            'placement' => EventPlacementWords::chosen($value === null ? null : (string) $value, $own),
            'registration_fields' => ($questions = RegistrationFields::stored($value)) === [] ? 'No extra questions' : implode('; ', array_map(fn (array $question): string => RegistrationFields::describe($question), $questions)),
            default => (string) $value,
        };
    }

    /** @param  array<int, mixed>  $times */
    private static function sayDayTimes(array $times): string
    {
        $said = [];

        foreach (array_values($times) as $index => $time) {
            if ($index > 0 && is_string($time) && preg_match('/^(\d{2}):(\d{2})$/', $time) === 1) {
                $said[] = 'Day '.($index + 1).' at '.Carbon::createFromFormat('H:i', $time, 'UTC')->format('g:i A');
            }
        }

        return $said === [] ? 'The same time every day' : implode('; ', $said);
    }

    /** @param  array<int, mixed>  $seats */
    private static function sayDaySeats(array $seats): string
    {
        $seats = array_values($seats);

        if (count(array_filter($seats, fn (mixed $seat): bool => $seat !== null)) === 0) {
            return 'The event\'s seats on every day';
        }

        return implode('; ', array_map(fn (mixed $seat, int $index): string => 'Day '.($index + 1).': '.($seat === null ? 'the event\'s seats' : self::seats((int) $seat)), $seats, array_keys($seats)));
    }

    /**
     * The rows of a change as Claude is told them: the same words as the person's rows, except for what is not Claude's to
     * be handed back. A description is not (the person reads it in full on the website), a video is told by the provider
     * it is on (never the link), and the sign-up questions by how many there are (the person reads them there).
     *
     * @param  array<string, mixed>  $changed
     * @param  bool  $own  the person asking made the event
     * @return list<string>
     */
    public static function clientLines(CompanyEvent $event, array $changed, bool $own = true): array
    {
        $current = self::current($event);
        $tz = $event->timezone ?: 'Asia/Manila';
        $lines = [];

        foreach ($changed as $field => $value) {
            $lines[] = match ($field) {
                'description' => self::FIELDS[$field].': changed (the person reads it in full on the website)',
                'video_url' => self::FIELDS[$field].': '.self::videoWords($current[$field]).' → '.self::videoWords($value),
                'registration_fields' => self::FIELDS[$field].': '.self::questionCount(count($current[$field])).' → '.self::questionCount(count(RegistrationFields::stored($value))).' (the person reads them on the website)',
                default => self::FIELDS[$field].': '.self::say($field, $current[$field], $tz, $own).' → '.self::say($field, $value, $tz, $own),
            };
        }

        return $lines;
    }

    private static function videoWords(mixed $url): string
    {
        $url = EventVideo::clean($url);

        return $url === null ? 'none' : 'a '.(EventVideo::provider($url) ?? 'video').' video';
    }

    private static function questionCount(int $count): string
    {
        return $count === 1 ? '1 question' : $count.' questions';
    }
}
