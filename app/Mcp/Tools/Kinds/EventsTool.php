<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\CompanyEvent;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * The company events, as the dashboard's Events page lists them — an admin every event, anyone else
 * (an agent, a team leader) the events they created: upcoming soonest first, then past newest first. Read-only. How many signed up, never who: the sign-ups are people's details and stay
 * in the admin dashboard.
 */
abstract class EventsTool extends ReportTool
{
    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->max(80)->description('Words in the title or place, to narrow the list.'),
            'when' => $schema->string()->enum(['upcoming', 'past', 'all'])->default('all')->description('Upcoming, past, or all (default).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:80'],
            'when' => ['nullable', 'in:upcoming,past,all'],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $search = trim((string) ($input['search'] ?? ''));
        $when = (string) ($input['when'] ?? 'all');
        $now = now();

        $events = CompanyEvent::live()
            ->when($actor->role !== McpRole::Admin, fn ($q) => $q->where('created_by', $actor->user->id))
            ->withCount(['registrations', 'livePhotos'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', "%{$search}%")->orWhere('place', 'like', "%{$search}%")))
            ->get()
            ->filter(fn (CompanyEvent $e) => match ($when) {
                'upcoming' => ($e->ends_at ?? $e->starts_at)?->greaterThanOrEqualTo($now) ?? false,
                'past' => ($e->ends_at ?? $e->starts_at)?->lessThan($now) ?? false,
                default => true,
            })
            ->sortBy(fn (CompanyEvent $e) => [($e->ends_at ?? $e->starts_at)?->lessThan($now) ? 1 : 0, ($e->ends_at ?? $e->starts_at)?->lessThan($now) ? -$e->starts_at?->getTimestamp() : $e->starts_at?->getTimestamp()])
            ->take(50)
            ->values();

        return [
            'count' => $events->count(),
            'events' => $events->map(function (CompanyEvent $e) use ($actor) {
                $tz = $e->timezone ?: 'Asia/Manila';

                return [
                    'id' => $e->id,
                    'title' => $e->title,
                    'place' => $e->place,
                    'starts' => $e->starts_at?->clone()->setTimezone($tz)->format('Y-m-d H:i'),
                    'ends' => $e->ends_at?->clone()->setTimezone($tz)->format('Y-m-d H:i'),
                    'shown_on_public_site' => (bool) $e->is_public,
                    'accepting_registrations' => (bool) $e->registration_open,
                    'seats' => $e->capacity,
                    'signed_up' => (int) $e->registrations_count,
                    'has_cover_photo' => $e->live_photos_count > 0,
                    'public_page' => McpLinks::companyEvent($e->slug),
                    'add_cover_photo' => McpLinks::eventPhotos($actor->role, (int) $e->id),
                    'open_to_edit' => McpLinks::eventEditor($actor->role, (int) $e->id),
                ];
            })->all(),
            'times' => 'Manila time (each event\'s own timezone). At most 50, upcoming soonest first, then past newest first.',
        ];
    }
}
