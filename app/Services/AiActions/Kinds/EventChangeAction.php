<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\CompanyEvent;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionRefused;
use App\Services\AiActions\Preview;
use App\Services\Events\CompanyEventWriter;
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
 * Who may: an admin, any event; an agent or team leader, an event they created: the dashboard's own rule
 * (CompanyEventController::mustManage). The event's link (its slug) is never changed by an edit.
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

        $rows = [];
        foreach ($changed as $field => $value) {
            $rows[] = ['label' => self::FIELDS[$field], 'before' => self::say($field, $current[$field], $tz), 'after' => self::say($field, $value, $tz)];
        }

        $label = count($changed) === 0 ? 'the event' : implode(', ', array_map(fn (string $field): string => Str::lower(self::FIELDS[$field]), array_keys($changed)));
        $publishes = isset($changed['is_public']) && $changed['is_public'] === true;

        return new Preview(
            'Change the event "'.$event->title.'": '.$label,
            ['type' => 'event', 'label' => (string) $event->title, 'link' => McpLinks::eventEditor($role, (int) $event->id)],
            $rows,
            self::consequences($event, $changed),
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

        return [
            'message' => 'Saved the changes to "'.$saved->title.'": '.implode(', ', array_map(fn (string $field): string => Str::lower(self::FIELDS[$field]), array_keys($changed))).'.',
            'link' => $saved->is_public ? McpLinks::companyEvent((string) $saved->slug) : McpLinks::eventEditor($role, (int) $saved->id),
            'link_label' => $saved->is_public ? 'Open the event page' : 'Open the event',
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
            default => $now === $new,
        };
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
     * dashboard.
     *
     * @param  array<string, mixed>  $changed
     * @return list<string>
     */
    private static function consequences(CompanyEvent $event, array $changed): array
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

        $signedUp = (int) $event->registrations()->count();

        if ($signedUp > 0 && array_intersect(['starts_at', 'ends_at', 'place', 'capacity', 'is_public', 'registration_open'], array_keys($changed)) !== []) {
            $lines[] = $signedUp === 1 ? '1 person has already registered for this event.' : $signedUp.' people have already registered for this event.';

            if (isset($changed['capacity']) && $changed['capacity'] !== null && $signedUp > (int) $changed['capacity']) {
                $lines[] = 'That is more than the new number of seats. Nobody is removed, and nobody new can sign up.';
            }
        }

        return $lines;
    }

    private static function seats(int $count): string
    {
        return $count === 1 ? '1 seat' : $count.' seats';
    }

    /** A value in words, as the dashboard shows it. */
    private static function say(string $field, mixed $value, string $tz): string
    {
        return match ($field) {
            'starts_at', 'ends_at' => $value === null || $value === '' ? 'No end time' : Carbon::createFromFormat('Y-m-d\TH:i', (string) $value, 'UTC')->format('D, M j, Y, g:i A').' ('.($tz === 'Asia/Manila' ? 'Manila time' : $tz).')',
            // All of it: what the person presses the button on is what is saved, so nothing is cut from what they read.
            'description' => $value === null || trim((string) $value) === '' ? 'No description' : (string) $value,
            'capacity' => $value === null ? 'Unlimited' : self::seats((int) $value),
            'is_public', 'registration_open' => $value ? 'Yes' : 'No',
            default => (string) $value,
        };
    }
}
