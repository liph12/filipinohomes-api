<?php

namespace App\Http\Controllers;

use App\Models\CompanyEvent;
use App\Models\CompanyEventPhoto;
use App\Models\CompanyEventRegistration;
use App\Natcon\Services\LandingCachePurger;
use App\Services\CompanyEventPhotoService;
use App\Services\Events\CompanyEventWriter;
use App\Services\Events\EventSeats;
use App\Services\Events\RegistrationFields;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Company Events — the dashboard's event manager (title, description, time,
 * place, pictures). Admins manage every event (/admin/events, RoleMiddleware:admin). Agents manage
 * their OWN (/agent/events, RoleMiddleware:agent): list, create, edit, photos and sign-ups, held to
 * events they created (created_by) — anyone else's answers 404, as if it were not there. Deleting an
 * event or a sign-up is admin-only. Then the PUBLIC PAGE trio at the bottom: publicIndex / publicShow (token-
 * less reads for the site's SSR and Googlebot) and register (guest token +
 * throttle), which collects name, email, mobile number, who invited the person, the days they will attend and the
 * answers to the event's own questions into company_event_registrations. Sign-ups never leave the admin API.
 *
 * Every write purges the Next cache for /events and /events/{slug} (tags
 * `company-events`, `company-event-{slug}`) through LandingCachePurger.
 *
 * ─── Timestamps (the house rule) ─────────────────────────────────────────────
 * config('app.timezone') is UTC. The dashboard form posts
 * <input type="datetime-local"> values — wall clocks in the EVENT's timezone —
 * so writes go through Carbon::parse($value, $tz)->utc(), and every response
 * carries a *_local (Y-m-d\TH:i) twin for the form to read back. A bare
 * Carbon::parse() here is the walked-deadline bug, third edition.
 */
class CompanyEventController extends Controller
{
    public function __construct(
        private CompanyEventPhotoService $photos,
        private LandingCachePurger $purger,
        private CompanyEventWriter $writer,
    ) {}

    /** GET /admin/events — every live event (an agent's: their own), soonest-upcoming block first. */
    public function index(Request $request): JsonResponse
    {
        $events = CompanyEvent::live()
            ->when(! $this->isAdmin($request), fn ($q) => $q->where('created_by', $request->user()?->id))
            ->with('livePhotos')
            ->withCount('registrations')
            ->orderByDesc('starts_at')
            ->get();

        $taken = EventSeats::takenByDay($events);

        return response()->json([
            'data' => $events->map(fn (CompanyEvent $e) => $this->present($e, $taken[$e->id] ?? null))->values(),
        ]);
    }

    /** POST /admin/events */
    public function store(Request $request): JsonResponse
    {
        $event = $this->writer->create($request->all(), $request->user()?->id, $this->source($request));

        // Read back, so the defaults the database filled in (public, registrations open) show as saved.
        return response()->json(['data' => $this->present($event->fresh(['livePhotos'])->loadCount('registrations'))], 201);
    }

    /** PATCH /admin/events/{event} */
    public function update(Request $request, CompanyEvent $event): JsonResponse
    {
        $this->mustManage($request, $event);
        $event = $this->writer->update($event, $request->all(), $this->source($request));

        return response()->json(['data' => $this->present($event->fresh(['livePhotos'])->loadCount('registrations'))]);
    }

    /** DELETE /admin/events/{event} — a status flip, never delete():
     *  the photos' rows are the only pointers to their S3 objects. */
    public function destroy(CompanyEvent $event): JsonResponse
    {
        $event->status = CompanyEvent::STATUS_DELETED;
        $event->auditSource = 'admin_company_events';
        $event->save();
        $this->purger->purgeCompanyEvents($event->slug);

        return response()->json(['data' => true]);
    }

    /** GET /admin/events/{event}/registrations — every sign-up, newest first. */
    public function registrations(Request $request, CompanyEvent $event): JsonResponse
    {
        $this->mustManage($request, $event);
        $rows = $event->registrations()->orderByDesc('id')->get();

        return response()->json([
            'data' => $rows->map(fn (CompanyEventRegistration $r) => $this->presentRegistration($r))->values(),
            'meta' => [
                'count' => $rows->count(),
                'capacity' => $event->capacity,
                // The event's questions now, and the ones removed after people answered them: the table and the export need both.
                'fields' => RegistrationFields::stored($event->registration_fields),
                'retired_fields' => RegistrationFields::stored($event->retired_registration_fields),
            ],
        ]);
    }

    /** DELETE /admin/events/{event}/registrations/{registration} — a real
     *  delete: this is someone's personal data, and there is nothing to keep. */
    public function destroyRegistration(CompanyEvent $event, CompanyEventRegistration $registration): JsonResponse
    {
        if ($registration->company_event_id !== $event->id) {
            return response()->json(['message' => 'Registration not found.'], 404);
        }
        $registration->delete();
        $this->purger->purgeCompanyEvents($event->slug);

        return response()->json(['data' => true]);
    }

    // ── The public page ─────────────────────────────────────────────────────

    /** GET /events — published events, upcoming soonest-first, then past newest-first. */
    public function publicIndex(): JsonResponse
    {
        $events = CompanyEvent::published()->with('livePhotos')->withCount('registrations')->get();
        [$upcoming, $past] = $events->partition(fn (CompanyEvent $e) => ! $e->isPast());
        $taken = EventSeats::takenByDay($events);

        return response()->json([
            'data' => $upcoming->sortBy('starts_at')->values()
                ->concat($past->sortByDesc('starts_at')->values())
                ->map(fn (CompanyEvent $e) => $this->presentPublic($e, $taken[$e->id] ?? null))
                ->values(),
        ]);
    }

    /** GET /events/{slug} */
    public function publicShow(string $slug): JsonResponse
    {
        $event = CompanyEvent::published()->where('slug', $slug)->with('livePhotos')->withCount('registrations')->first();
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }

        return response()->json(['data' => $this->presentPublic($event)]);
    }

    /**
     * POST /events/{slug}/register — guest token + throttle. One seat per mobile number per event; every refusal is
     * a 422 with a sentence the form can show as-is. Nothing here may answer 401 (the frontend interceptor would read it
     * as a dead login).
     *
     * The form asks name, email and mobile number, then (for an event of several days) which days, then the event's own
     * questions, then who invited the person. The event is read again under a lock before anything is counted, so
     * two people who press the button for the last seat of a day at once cannot both have it; the seats are counted
     * day by day from the sign-ups, and a day that is full refuses while the others still accept. Answers that are
     * missing or not valid are `answers.<key>` errors, a duplicate number is `phone`, a day that is full is `days`,
     * and every refusal that is about the days, or about the form being closed, carries the days as they are now so
     * the form can grey the full one, or all of them.
     */
    public function register(Request $request, string $slug): JsonResponse
    {
        $event = CompanyEvent::published()->where('slug', $slug)->first();
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }
        if (($closed = $this->closedMessage($event)) !== null) {
            // A page drawn before the close redraws from the days in the answer, with none of them open.
            return response()->json(['message' => $closed] + $this->freshDays($event), 422);
        }

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => 'required|string|max:32',
            'email' => 'required|email|max:191',
            'invited_by' => 'nullable|string|max:120',
            'days' => 'nullable|array|max:'.CompanyEvent::MAX_DAYS,
            'days.*' => 'integer|min:1|max:'.CompanyEvent::MAX_DAYS,
            'answers' => 'nullable|array',
            // What the form asked before this one: still stored when an older page sends them.
            'address' => 'sometimes|nullable|string|max:255',
            'notes' => 'sometimes|nullable|string|max:500',
        ], [
            'name.required' => 'Please enter your name.',
            'phone.required' => 'Please enter your mobile number.',
            'email.required' => 'Please enter your email address.',
            'email.email' => 'That email address does not look right.',
            // One sentence for every way a day can be wrong (not a number, not a day this event has, too many of them).
            'days.array' => 'Choose from the days of this event.',
            'days.max' => 'Choose from the days of this event.',
            'days.*.integer' => 'Choose from the days of this event.',
            'days.*.min' => 'Choose from the days of this event.',
            'days.*.max' => 'Choose from the days of this event.',
        ]);

        $phone = $this->normalizePhone($data['phone']);
        if ($phone === null) {
            return response()->json([
                'message' => 'Enter a valid Philippine mobile number, e.g. 0917 123 4567.',
                'errors' => ['phone' => ['Enter a valid Philippine mobile number, e.g. 0917 123 4567.']],
            ], 422);
        }

        try {
            $outcome = DB::transaction(function () use ($slug, $data, $phone, $request): array {
                // The first statement: the event, locked, so what follows (the seats, the closing time) is read as it is
                // while this sign-up is the only one being counted.
                $event = CompanyEvent::published()->where('slug', $slug)->lockForUpdate()->first();

                if (! $event) {
                    return ['refused' => [404, ['message' => 'Event not found.']]];
                }
                if (($closed = $this->closedMessage($event)) !== null) {
                    return ['refused' => [422, ['message' => $closed] + $this->freshDays($event)]];
                }

                $answers = RegistrationFields::validateAnswers((array) $event->registration_fields, $data['answers'] ?? null);
                $chosen = $this->chosenDays($event, $data['days'] ?? null, EventSeats::takenByDay([$event])[$event->id]);

                if (is_string($chosen)) {
                    return ['refused' => [422, ['message' => $chosen, 'errors' => ['days' => [$chosen]]] + $this->freshDays($event)]];
                }
                if ($event->registrations()->where('phone', $phone)->exists()) {
                    return ['refused' => [422, $this->duplicatePhone()]];
                }

                $registration = $event->registrations()->create([
                    'name' => trim($data['name']),
                    'phone' => $phone,
                    'email' => Str::lower(trim($data['email'])),
                    'invited_by' => isset($data['invited_by']) && trim($data['invited_by']) !== '' ? trim($data['invited_by']) : null,
                    'days' => $chosen,
                    'answers' => $answers === [] ? null : $answers,
                    // The column is NOT NULL: a sign-up that was not asked for an address keeps none.
                    'address' => trim((string) ($data['address'] ?? '')),
                    'notes' => isset($data['notes']) && trim($data['notes']) !== '' ? trim($data['notes']) : null,
                    'ip_hash' => hash('sha256', (string) $request->ip().'|'.(string) config('app.key')),
                ]);

                return ['registration' => $registration, 'event' => $event];
            });
        } catch (UniqueConstraintViolationException) {
            // Two sign-ups with the same number at once: the unique index decides, and the answer is the same as above.
            $outcome = ['refused' => [422, $this->duplicatePhone()]];
        }

        if (isset($outcome['refused'])) {
            [$status, $body] = $outcome['refused'];

            return response()->json($body, $status);
        }

        $event = $outcome['event'];

        // The page shows the seat counts, so it is stale the moment someone signs up (after the sign-up is kept).
        $this->purger->purgeCompanyEvents($event->slug);

        $fresh = $this->freshDays($event);

        return response()->json([
            'data' => [
                'id' => $outcome['registration']->id,
                'name' => $outcome['registration']->name,
                'event' => $event->title,
                'registered' => $event->registrations()->count(),
                'spots_left' => $this->spotsLeft($fresh['days']),
                'days' => $fresh['days'],
            ],
        ] + $fresh, 201);
    }

    /** @return array<string, mixed> */
    private function duplicatePhone(): array
    {
        $message = 'This mobile number is already registered for this event.';

        return ['message' => $message, 'errors' => ['phone' => [$message]]];
    }

    /** Why the form is closed to everyone now, or null when it takes sign-ups. */
    private function closedMessage(CompanyEvent $event): ?string
    {
        if (! $event->registration_open) {
            return 'Registration for this event is closed.';
        }

        return $event->acceptsRegistrations() ? null : 'This event has already taken place.';
    }

    /**
     * The days this person signs up for: all of an event of one day, otherwise the ones they chose. A sentence when
     * that cannot be: no day chosen, a day the event does not have, or a day that is full.
     *
     * @param  list<int>  $taken  the sign-ups of each day now
     * @return list<int>|string
     */
    private function chosenDays(CompanyEvent $event, mixed $asked, array $taken): array|string
    {
        $count = $event->dayCount();

        if ($count === 1) {
            $chosen = [1];
        } else {
            $chosen = array_values(array_unique(array_map('intval', (array) $asked)));
            sort($chosen);

            if ($chosen === []) {
                return 'Choose the day or days you will attend.';
            }
            if ($chosen[0] < 1 || $chosen[count($chosen) - 1] > $count) {
                return 'Choose from the days of this event.';
            }
        }

        $full = array_values(array_filter($chosen, function (int $day) use ($event, $taken): bool {
            $seats = $event->seatLimit($day);

            return $seats !== null && ($taken[$day - 1] ?? 0) >= $seats;
        }));

        if ($full === []) {
            return $chosen;
        }
        if ($count === 1) {
            return 'This event is fully booked.';
        }

        return count($full) === 1
            ? 'Day '.$full[0].' is fully booked. Choose another day.'
            : 'Days '.implode(', ', $full).' are fully booked. Choose other days.';
    }

    /**
     * The days as they are now, for an answer the form redraws from (a day that just filled up is greyed out). They are in
     * `days` at the top of the body, where a refusal keeps `message` and `errors`, and in `data.days` where a success keeps
     * its fields, and a refusal about the days has them in both places too, so the form finds them where it looks.
     *
     * @return array{days: list<array<string, mixed>>, data: array{days: list<array<string, mixed>>}}
     */
    private function freshDays(CompanyEvent $event): array
    {
        $days = $this->days($event, EventSeats::takenByDay([$event])[$event->id]);

        return ['days' => $days, 'data' => ['days' => $days]];
    }

    /**
     * PH mobile → 09XXXXXXXXX. Accepts 0917 123 4567, +63 917 123 4567,
     * 63917..., 917.... Anything else is null (the caller answers 422).
     */
    private function normalizePhone(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($digits, '63') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '0'.$digits;
        }

        return preg_match('/^09\d{9}$/', $digits) === 1 ? $digits : null;
    }

    /** POST /admin/events/photos — one file per request (the gallery upload
     *  convention: per-file progress, no post_max_size cliffs). */
    public function storePhoto(Request $request): JsonResponse
    {
        $data = $request->validate([
            'photo' => 'required|file|mimes:jpeg,jpg,png,webp|max:15360',
            'event_id' => 'required|integer',
        ], [
            'photo.max' => 'Each photo must be 15MB or smaller.',
        ]);

        $event = CompanyEvent::live()->find((int) $data['event_id']);
        if (! $event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }
        $this->mustManage($request, $event);

        try {
            $photo = $this->photos->store($event, $request->file('photo'), $request->user()?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentPhoto($photo)], 201);
    }

    /** DELETE /admin/events/photos/{photo} — status flip, same reason. */
    public function destroyPhoto(Request $request, CompanyEventPhoto $photo): JsonResponse
    {
        $this->mustManage($request, CompanyEvent::query()->find($photo->company_event_id));
        $photo->status = CompanyEventPhoto::STATUS_DELETED;
        $photo->auditSource = $this->source($request);
        $photo->save();

        return response()->json(['data' => true]);
    }

    private function isAdmin(Request $request): bool
    {
        return $request->user()?->role?->name === 'admin';
    }

    /** Admins manage every event; anyone else (an agent) only a live one they created — else 404, as if absent. */
    private function mustManage(Request $request, ?CompanyEvent $event): void
    {
        $mine = $event !== null
            && $event->status === CompanyEvent::STATUS_ACTIVE
            && (int) $event->created_by === (int) $request->user()?->id;

        if ($event === null || (! $this->isAdmin($request) && ! $mine)) {
            abort(response()->json(['message' => 'Event not found.'], 404));
        }
    }

    /** The activity log's source: which dashboard made the change. */
    private function source(Request $request): string
    {
        return $this->isAdmin($request) ? 'admin_company_events' : 'agent_company_events';
    }

    /**
     * The event as the dashboard's editor reads it: every field it can send back, the schedule, and whether the sign-up
     * form takes sign-ups now (`accepting_registrations`, which is the switch AND the automatic close) and whether the
     * event is over.
     *
     * @param  list<int>|null  $taken  the sign-ups of each day, when the caller worked them out for a list
     */
    private function present(CompanyEvent $e, ?array $taken = null): array
    {
        $tz = $e->timezone ?: 'Asia/Manila';
        $photos = $e->relationLoaded('livePhotos') ? $e->livePhotos : $e->livePhotos()->get();

        return [
            'id' => $e->id,
            'slug' => $e->slug,
            'title' => $e->title,
            'description' => $e->description,
            'place' => $e->place,
            'timezone' => $tz,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'starts_at_local' => $e->starts_at?->clone()->setTimezone($tz)->format('Y-m-d\TH:i'),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'ends_at_local' => $e->ends_at?->clone()->setTimezone($tz)->format('Y-m-d\TH:i'),
            'is_public' => (bool) $e->is_public,
            'registration_open' => (bool) $e->registration_open,
            'capacity' => $e->capacity,
            'registration_count' => $this->registrationCount($e),
            'is_past' => $e->isPast(),
            'photo_count' => $photos->count(),
            'photos' => $photos->map(fn (CompanyEventPhoto $p) => $this->presentPhoto($p))->values(),
            'created_at' => $e->created_at?->toIso8601String(),
        ] + $this->schedule($e, $taken);
    }

    /**
     * What the public page gets: facts, photos, the days with their seats and the seat count: no sign-up data. The
     * numbers before days existed are kept (`registered`, `spots_left`, `is_full`) for a page that does not know them: for an
     * event of one day they are what they were, for several days `spots_left` is the seats left in all (none when a
     * day has no limit) and `is_full` means every day is.
     *
     * @param  list<int>|null  $taken  the sign-ups of each day, when the caller worked them out for a list
     */
    private function presentPublic(CompanyEvent $e, ?array $taken = null): array
    {
        $tz = $e->timezone ?: 'Asia/Manila';
        $photos = $e->relationLoaded('livePhotos') ? $e->livePhotos : $e->livePhotos()->get();
        $schedule = $this->schedule($e, $taken);

        return [
            'id' => $e->id,
            'slug' => $e->slug,
            'title' => $e->title,
            'description' => $e->description,
            'place' => $e->place,
            'timezone' => $tz,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'starts_at_local' => $e->starts_at?->clone()->setTimezone($tz)->format('Y-m-d\TH:i'),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'ends_at_local' => $e->ends_at?->clone()->setTimezone($tz)->format('Y-m-d\TH:i'),
            'photos' => $photos->map(fn (CompanyEventPhoto $p) => $this->presentPhoto($p))->values(),
            'registration_open' => (bool) $e->registration_open,
            'capacity' => $e->capacity,
            'registered' => $this->registrationCount($e),
            'spots_left' => $this->spotsLeft($schedule['days']),
            'is_full' => $schedule['days'] !== [] && collect($schedule['days'])->every(fn (array $day): bool => $day['full']),
            'is_past' => $e->isPast(),
        ] + $schedule;
    }

    /**
     * The schedule and the sign-up form's parts, as the contract names them: how many days, each day's time and seats as
     * stored (one entry per day, day 1's time is `starts_at`), the video, the pin, the form's questions, and the days in
     * full: date, start, seats, taken, left, full, open.
     *
     * @param  list<int>|null  $taken
     * @return array<string, mixed>
     */
    private function schedule(CompanyEvent $e, ?array $taken): array
    {
        $count = $e->dayCount();

        return [
            'event_days' => $count,
            'day_times' => array_slice(array_pad(array_values((array) ($e->day_times ?? [])), $count, null), 0, $count),
            'day_seats' => array_slice(array_pad(array_values((array) ($e->day_seats ?? [])), $count, null), 0, $count),
            'video_url' => $e->video_url,
            'place_lat' => $e->place_lat,
            'place_lng' => $e->place_lng,
            'place_id' => $e->place_id,
            'registration_fields' => RegistrationFields::stored($e->registration_fields),
            'days' => $this->days($e, $taken ?? (EventSeats::takenByDay([$e])[$e->id] ?? [])),
            'accepting_registrations' => $e->acceptsRegistrations(),
        ];
    }

    /**
     * Each day of the event with its seats. A day is `open` while the form takes sign-ups and it has a seat left: it
     * stays selectable after its own start, because the form closes once for the whole event.
     *
     * @param  list<int>  $taken  the sign-ups of each day (day 1 first)
     * @return list<array<string, mixed>>
     */
    private function days(CompanyEvent $e, array $taken): array
    {
        $tz = $e->timezone ?: 'Asia/Manila';
        $accepting = $e->acceptsRegistrations();
        $days = [];

        foreach (range(1, $e->dayCount()) as $day) {
            $start = $e->dayStart($day)?->clone()->setTimezone($tz);
            $seats = $e->seatLimit($day);
            $count = (int) ($taken[$day - 1] ?? 0);
            $full = $seats !== null && $count >= $seats;

            $days[] = [
                'day' => $day,
                'date' => $start?->format('Y-m-d'),
                'starts_at_local' => $start?->format('Y-m-d\TH:i'),
                'seats' => $seats,
                'taken' => $count,
                'left' => $seats === null ? null : max(0, $seats - $count),
                'full' => $full,
                'open' => $accepting && ! $full,
            ];
        }

        return $days;
    }

    /**
     * The seats left in all the days (what an event of one day always had); null when a day has no limit.
     *
     * @param  list<array<string, mixed>>  $days
     */
    private function spotsLeft(array $days): ?int
    {
        $left = array_column($days, 'left');

        return $left !== [] && ! in_array(null, $left, true) ? (int) array_sum($left) : null;
    }

    private function registrationCount(CompanyEvent $e): int
    {
        return isset($e->registrations_count) ? (int) $e->registrations_count : $e->registrations()->count();
    }

    /** A sign-up as the dashboard's table reads it: `answers` is an object (empty when there are none), `days` null for a sign-up from before days existed (every day). */
    private function presentRegistration(CompanyEventRegistration $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'phone' => $r->phone,
            'email' => $r->email,
            'address' => $r->address,
            'notes' => $r->notes,
            'invited_by' => $r->invited_by,
            'days' => $r->days,
            'answers' => (object) ($r->answers ?? []),
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    private function presentPhoto(CompanyEventPhoto $p): array
    {
        return [
            'id' => $p->id,
            'image_url' => $p->image_url,
            'thumb_url' => $p->thumb_url,
            'width' => $p->width,
            'height' => $p->height,
            'sort_order' => $p->sort_order,
        ];
    }
}
