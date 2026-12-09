<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Mcp\Tools\ReportTool;
use App\Models\CompanyEvent;
use App\Services\Events\AgentEventPlacement;
use App\Services\Events\EventPlacementWords;
use App\Services\Events\EventSeats;
use App\Services\Events\EventSummary;
use App\Support\LeftCompany;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The company events, as the dashboard's Events page lists them — an admin every event, anyone else
 * (an agent, a team leader) the events they created: upcoming soonest first, then past newest first. Read-only. How many signed up, never who: the sign-ups are people's details and stay
 * in the admin dashboard.
 *
 * With an event_id it opens that one event in full: its days with their seats and sign-ups, whether the venue is pinned,
 * the video as the provider it is on, and the sign-up questions with their keys, which is what a change to the questions
 * starts from (the questions are sent back as the whole list the form should have afterwards). Whether an event is over is
 * the model's own answer (the last day, and its end), not three copies of "its end, or its start".
 *
 * An agent's event says where it appears (`appears_on`, in words) and its public address follows that (the events page's, or
 * its address under the agent's own page; `also_at` is the second one when it is on both). An admin also sees who made it
 * (`made_by`). For an agent or a team leader the answer opens with `your_events_setup`: whether they may add an event (they need a
 * page of their own, and the link to make it when they have none), their page, and whether they choose where each event appears:
 * the live facts, which the server's instructions cannot carry (a client reads those once, and the setting can change).
 *
 * The events of an agent who has left Filipino Homes (LeftCompany) are not in it, and asked for by event_id answer like an
 * event that is not there: nobody who left is named. Company events (no agent) and the events of inactive agents stay.
 */
abstract class EventsTool extends ReportTool
{
    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->max(80)->description('Words in the title or place, to narrow the list.'),
            'when' => $schema->string()->enum(['upcoming', 'past', 'all'])->default('all')->description('Upcoming, past, or all (default).'),
            'event_id' => $schema->integer()->min(1)->description('Open this one event in full: its days with seats and sign-ups, its video (the provider only), whether the venue is pinned, and its sign-up questions with their keys.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:80'],
            'when' => ['nullable', 'in:upcoming,past,all'],
            'event_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $search = trim((string) ($input['search'] ?? ''));
        $when = (string) ($input['when'] ?? 'all');
        $one = isset($input['event_id']) ? (int) $input['event_id'] : null;

        $events = CompanyEvent::live()
            ->when($actor->role !== McpRole::Admin, fn ($q) => $q->where('created_by', $actor->user->id))
            ->when($one !== null, fn ($q) => $q->whereKey($one))
            ->tap(fn ($q) => LeftCompany::excludeAgents($q, $q->qualifyColumn('agent_id')))
            ->withHost()
            ->withCount(['registrations', 'livePhotos'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', "%{$search}%")->orWhere('place', 'like', "%{$search}%")))
            ->get()
            ->filter(fn (CompanyEvent $e) => match ($when) {
                'upcoming' => ! $e->isPast(),
                'past' => $e->isPast(),
                default => true,
            })
            ->sortBy(fn (CompanyEvent $e) => [$e->isPast() ? 1 : 0, $e->isPast() ? -$e->starts_at?->getTimestamp() : $e->starts_at?->getTimestamp()])
            ->take(50)
            ->values();

        $taken = $one === null ? [] : EventSeats::takenByDay($events);
        $placement = app(AgentEventPlacement::class);

        return array_filter([
            'your_events_setup' => $actor->role === McpRole::Admin ? null : $this->setup($actor, $placement),
            'count' => $events->count(),
            'events' => $events->map(function (CompanyEvent $e) use ($actor, $one, $taken, $placement) {
                $tz = $e->timezone ?: 'Asia/Manila';
                $questions = EventSummary::questions($e);
                $where = $placement->effective($e);
                $own = (int) $e->created_by === (int) $actor->user->id;

                return [
                    'id' => $e->id,
                    'title' => $e->title,
                    'place' => $e->place,
                    'starts' => $e->starts_at?->clone()->setTimezone($tz)->format('Y-m-d H:i'),
                    'ends' => $e->ends_at?->clone()->setTimezone($tz)->format('Y-m-d H:i'),
                    'days' => $e->dayCount(),
                    'shown_on_public_site' => (bool) $e->is_public,
                    'accepting_registrations' => $e->acceptsRegistrations(),
                    'seats' => $e->capacity,
                    'signed_up' => (int) $e->registrations_count,
                    'video' => EventSummary::video($e),
                    'sign_up_question_count' => count($questions['questions'] ?? []),
                    'has_cover_photo' => $e->live_photos_count > 0,
                    // The one link to show for it: its editor, which is this person's to open (an admin's for any event, anyone else's for the ones they made).
                    // Where the public can find it now, in words (a company event is on the events page).
                    'appears_on' => EventPlacementWords::inEffect($where, $own),
                    // The one link to show for it: its editor, which is this person's to open (an admin's for any event, anyone else's for the ones they made).
                    'link' => RecordLinks::companyEvent($actor->role, (int) $e->id, $e->slug, (bool) $e->is_public, own: true, where: $where),
                    // Nobody can open the public address until the event is public, so it is named for what it is. It follows where the event appears.
                    ($e->is_public ? 'public_page' : 'public_page_once_published') => RecordLinks::eventAddress($e->slug, $where),
                    'add_cover_photo' => McpLinks::eventPhotos($actor->role, (int) $e->id),
                    'open_to_edit' => McpLinks::eventEditor($actor->role, (int) $e->id),
                ] + ($actor->role === McpRole::Admin && $e->isAgentEvent() ? ['made_by' => AgentEventPlacement::nameOf($e->agent)] : [])
                  + (RecordLinks::eventAlsoAt($e->slug, $where) === null ? [] : ['also_at' => RecordLinks::eventAlsoAt($e->slug, $where)])
                  + ($one === null ? [] : [
                    'schedule' => EventSummary::days($e, $taken[$e->id] ?? null),
                    'venue_pinned' => EventSummary::venuePinned($e),
                    'sign_up_questions' => $questions,
                ]);
            })->all(),
            'times' => 'Manila time (each event\'s own timezone). At most 50, upcoming soonest first, then past newest first.',
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * What an agent or a team leader needs to know before adding an event: whether they may (they need a page of their own, which is
     * where a new event is saved), their page, and where an event appears (it depends on a setting an admin can change at any time).
     *
     * @return array<string, mixed>
     */
    private function setup(McpActor $actor, AgentEventPlacement $placement): array
    {
        $standing = $placement->standing($actor->user);
        $slug = $standing['page']?->slug;
        $mayChoose = $placement->mayChoose();
        $noPage = $standing['refusal'] === AgentEventPlacement::NO_PAGE;

        return array_filter([
            'can_add_events' => $standing['host'] !== null,
            'your_page' => $slug === null ? null : RecordLinks::safe(McpLinks::agentWebsite($slug)),
            'create_your_page_here' => $noPage ? McpLinks::websiteBuilder() : null,
            'note' => $standing['host'] === null ? ($noPage ? 'Events are added to your own page, and you do not have one yet. Create your page first, then add events. Events you already made can still be changed.' : 'Your account is not active, so events cannot be added right now. Events you already made can still be changed.') : null,
            'where_events_appear' => EventPlacementWords::ruleForAgents($mayChoose),
            'can_choose_where_events_appear' => $mayChoose,
        ], fn (mixed $value): bool => $value !== null);
    }
}
