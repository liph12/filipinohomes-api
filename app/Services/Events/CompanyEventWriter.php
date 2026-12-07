<?php

namespace App\Services\Events;

use App\Models\CompanyEvent;
use App\Models\CompanyEventPhoto;
use App\Natcon\Services\LandingCachePurger;
use App\Services\CompanyEventPhotoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Creating and editing a company event, in one place for the dashboard's event manager
 * (CompanyEventController) and for what Claude prepares for a person (AiActions\EventPreparer, Kinds\EventChangeAction),
 * so both take the same fields, the same rules and the same defaults and leave the same row behind.
 *
 * The form: title, place and start (a wall clock, Y-m-dTH:i, in the event's timezone — Asia/Manila
 * unless said) are required to create; end, description, "show on the public site" (default on),
 * "accept registrations" (default on) and seats (default unlimited) are optional. An edit changes only
 * the fields it is given. Times are stored UTC; the end may not be before the start. Every save is
 * audited with its source and refreshes the public events pages.
 *
 * Beyond those: how many days the event runs (event_days, 1 to 7) with a time and seats for each (day_times, day_seats:
 * one entry per day, day 1's time is starts_at), a video link (EventVideo's hosts), a map pin (place_lat, place_lng and,
 * when the venue came from a place search, place_id: the coordinates with the place id when there is one, and any of the
 * three sent as null removes the whole pin, see pin())
 * and the sign-up form's own questions (registration_fields: the whole list the form should have afterwards, see
 * RegistrationFields, which also decides what is retired). An agent's event also takes where it appears (`placement`, see
 * placementFor() and AgentEventPlacement): only an agent's, and only changeable while the site-wide setting lets agents choose;
 * the agent it belongs to is never from the input. prepare() reads every cross-field rule against the event as
 * it would be and throws once with every problem, so a person or Claude fixes them in one go.
 */
class CompanyEventWriter
{
    public function __construct(
        private LandingCachePurger $purger,
        private CompanyEventPhotoService $photos,
        private RemoteImage $remote,
        private AgentEventPlacement $placement,
    ) {}

    /** The most seats an event, or one day of it, may have. */
    private const MAX_SEATS = 100000;

    /**
     * The dashboard form's rules: everything required on create, piecemeal on edit. The dotted ones (a day's time, a day's
     * seats) are for the writer's own checks; messages() words them by position, which a tool's rules do not.
     *
     * @return array<string, mixed>
     */
    public static function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'title' => $req.'|string|max:160',
            'description' => 'sometimes|nullable|string|max:5000',
            'place' => $req.'|string|max:255',
            'starts_at' => $req.'|date_format:Y-m-d\TH:i',
            'ends_at' => 'sometimes|nullable|date_format:Y-m-d\TH:i',
            'timezone' => 'sometimes|string|timezone|max:64',
            'is_public' => 'sometimes|boolean',
            'registration_open' => 'sometimes|boolean',
            'capacity' => 'sometimes|nullable|integer|min:1|max:'.self::MAX_SEATS,
            'event_days' => 'sometimes|integer|min:1|max:'.CompanyEvent::MAX_DAYS,
            'day_times' => 'sometimes|nullable|array|max:'.CompanyEvent::MAX_DAYS,
            'day_times.*' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'day_seats' => 'sometimes|nullable|array|max:'.CompanyEvent::MAX_DAYS,
            'day_seats.*' => 'nullable|integer|min:1|max:'.self::MAX_SEATS,
            'video_url' => ['sometimes', 'nullable', 'string', 'max:'.EventVideo::MAX_LENGTH, function (string $attribute, mixed $value, \Closure $fail): void {
                if (EventVideo::clean($value) !== null && ! EventVideo::accepts(EventVideo::clean($value))) {
                    $fail('The video link must be a public https link from '.EventVideo::providerNames().'.');
                }
            }],
            'place_lat' => 'sometimes|nullable|numeric|between:-90,90',
            'place_lng' => 'sometimes|nullable|numeric|between:-180,180',
            'place_id' => 'sometimes|nullable|string|max:255',
            'registration_fields' => 'sometimes|nullable|array|max:'.RegistrationFields::MAX_FIELDS,
            // Where an agent's event appears. Whether it counts (the setting, the kind of event) is the writer's own rule, see placementFor().
            'placement' => 'sometimes|nullable|string|in:'.implode(',', CompanyEvent::PLACEMENTS),
        ];
    }

    /**
     * Words for the rules a person can break by position: "Day 2" is the second entry of a list (:position counts from 1).
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'event_days.integer' => 'The number of days must be a whole number from 1 to '.CompanyEvent::MAX_DAYS.'.',
            'event_days.min' => 'An event runs at least 1 day.',
            'event_days.max' => 'An event can run at most '.CompanyEvent::MAX_DAYS.' days.',
            'day_times.array' => 'Send the day times as a list, one for each day.',
            'day_times.max' => 'An event has at most '.CompanyEvent::MAX_DAYS.' days, so at most that many day times.',
            'day_times.*.regex' => 'Day :position needs a time written like 09:30 (24-hour), or nothing for the same time as day 1.',
            'day_seats.array' => 'Send the seats of each day as a list, one for each day.',
            'day_seats.max' => 'An event has at most '.CompanyEvent::MAX_DAYS.' days, so at most that many day seats.',
            'day_seats.*.integer' => 'The seats of day :position must be a whole number, or nothing to use the event\'s seats.',
            'day_seats.*.min' => 'Day :position needs at least 1 seat; leave it empty to use the event\'s seats.',
            'day_seats.*.max' => 'Day :position can have at most '.self::MAX_SEATS.' seats.',
            'place_lat.between' => 'The latitude of the map pin must be between -90 and 90.',
            'place_lng.between' => 'The longitude of the map pin must be between -180 and 180.',
            'registration_fields.array' => 'Send the sign-up questions as a list.',
            'registration_fields.max' => 'An event can have at most '.RegistrationFields::MAX_FIELDS.' extra sign-up questions.',
            'placement.in' => 'Where an event appears must be the agent\'s own page, the Filipino Homes events page, or both.',
        ];
    }

    /**
     * @param  array<string, mixed>  $input  the form's fields (anything else is ignored)
     * @param  int|null  $forAgent  the agent the event belongs to when an agent makes it (never from the input); null is a company event, which has no placement
     *
     * @throws ValidationException
     */
    public function create(array $input, ?int $userId, string $source, ?int $forAgent = null): CompanyEvent
    {
        $event = new CompanyEvent(array_merge($this->prepare($input, creating: true, forAgent: $forAgent), [
            'status' => CompanyEvent::STATUS_ACTIVE,
            'created_by' => $userId,
            'agent_id' => $forAgent,
        ]));
        $event->auditSource = $source;
        $event->save();
        $this->refreshPublicPages($event);

        return $event;
    }

    /**
     * @param  array<string, mixed>  $input  only the fields to change
     *
     * @throws ValidationException
     */
    public function update(CompanyEvent $event, array $input, string $source): CompanyEvent
    {
        $event->fill($this->prepare($input, creating: false, event: $event));
        $event->auditSource = $source;
        $event->save();
        $this->refreshPublicPages($event);

        return $event;
    }

    /**
     * The event's cover photo from a public link to the image (Claude's cover_photo_link): fetched under RemoteImage's
     * rules, then checked and stored exactly like a dashboard upload, replacing the photo the event had (one per event).
     *
     * @throws RuntimeException with a message that can be told to the person; the event is left as it was
     */
    public function coverFromUrl(CompanyEvent $event, string $url, ?int $userId): CompanyEventPhoto
    {
        $file = $this->remote->fetch($url);

        try {
            return $this->coverFromUpload($event, $file, $userId);
        } finally {
            $this->remote->delete($file);
        }
    }

    /**
     * The event's cover photo from a file (the one-time upload address below): checked and stored exactly like a
     * dashboard upload, replacing the photo the event had.
     *
     * @throws RuntimeException with a message that can be told to the person
     */
    public function coverFromUpload(CompanyEvent $event, UploadedFile $file, ?int $userId): CompanyEventPhoto
    {
        $photo = $this->photos->store($event, $file, $userId);
        $this->refreshPublicPages($event);

        return $photo;
    }

    /** The most a cover photo sent from Claude's in-chat panel may be, decoded (it shrinks the photo first). */
    public const PANEL_MAX_BYTES = 8 * 1024 * 1024;

    /**
     * The event's cover photo from Claude's in-chat panel (EventCoverApp): the photo the person picked there, shrunk in
     * their browser and sent as base64 through the connector. Checked and stored exactly like a dashboard upload.
     *
     * @throws RuntimeException with a message that can be told to the person
     */
    public function coverFromBase64(CompanyEvent $event, string $base64, ?int $userId): CompanyEventPhoto
    {
        $base64 = preg_replace('#^data:image/[a-z0-9.+-]+;base64,#i', '', trim($base64));
        $bytes = base64_decode((string) $base64, true);

        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('That photo could not be read. Choose it again.');
        }
        if (strlen($bytes) > self::PANEL_MAX_BYTES) {
            throw new RuntimeException('That photo is too large. Choose a smaller one.');
        }

        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset($types[$mime])) {
            throw new RuntimeException('That file is not a JPG, PNG or WebP photo.');
        }

        $path = tempnam(sys_get_temp_dir(), 'evcover');
        file_put_contents($path, $bytes);

        try {
            return $this->coverFromUpload($event, new UploadedFile($path, 'cover.'.$types[$mime], $mime, null, true), $userId);
        } finally {
            @unlink($path);
        }
    }

    /** How long a one-time cover upload address works. */
    public const UPLOAD_MINUTES = 15;

    /**
     * A one-time address to send this event's cover photo to (POST, multipart, field "photo"), for a script that has
     * the file, such as Claude's code-execution sandbox with the photo the person attached. It is a random token,
     * good for one upload of one photo to this event only, for UPLOAD_MINUTES, on behalf of this person (whose right
     * to edit the event is checked again when it is used). EventCoverUploadController takes it.
     */
    public function coverUploadUrl(CompanyEvent $event, int $userId): string
    {
        $token = Str::random(48);
        Cache::put(self::uploadKey($token), ['event_id' => (int) $event->id, 'user_id' => $userId], now()->addMinutes(self::UPLOAD_MINUTES));

        $base = rtrim((string) (config('fhmcp.upload_url') ?: config('app.url')), '/');

        return $base.'/mcp/uploads/event-cover/'.$token;
    }

    /**
     * What a one-time upload token stands for, taken out so it cannot be used again; null when it is unknown,
     * expired or already used.
     *
     * @return array{event_id: int, user_id: int}|null
     */
    public function takeUploadToken(string $token): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{48}$/', $token)) {
            return null;
        }

        $data = Cache::pull(self::uploadKey($token));

        return is_array($data) ? $data : null;
    }

    private static function uploadKey(string $token): string
    {
        return 'events:cover-upload:'.hash('sha256', $token);
    }

    /**
     * Refreshes the public events pages. Inside a transaction (a prepared change that the person confirmed is made in one) it
     * waits for the commit, so the site never reads the row as it was; outside one, as on the dashboard, it is at once.
     * One POST whatever the event: an agent's also names its agent's page, whose list is tagged on its own.
     */
    private function refreshPublicPages(CompanyEvent $event): void
    {
        $slug = $event->slug;
        $pageSlug = $this->placement->pageSlugOf($event);

        DB::afterCommit(fn () => $this->purger->purgeCompanyEvents($slug, $pageSlug));
    }

    /**
     * Validates the form's fields and turns the wall clocks into UTC in the event's timezone.
     *
     * What comes back is what to store: the fields as given, times as UTC, and, when a schedule field (days, day times,
     * day seats), the map pin or the sign-up questions were sent, the whole of what depends on it (the three schedule
     * fields together, the pin's three, the questions with the retired ones). A field that was not sent is not in it.
     *
     * @param  array<string, mixed>  $input
     * @param  int|null  $forAgent  on create, the agent the event is for (null: a company event, whose `placement` is dropped)
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function prepare(array $input, bool $creating, ?CompanyEvent $event = null, ?int $forAgent = null): array
    {
        // The rules of each field first; then the rules that read fields against each other, on the fields that passed, so that
        // every problem of a save is found in one go (a field that failed is left out of the rules that would read it).
        $validator = Validator::make(self::tidy($input), self::rules($creating), self::messages());
        $problems = $validator->fails() ? $validator->errors()->toArray() : [];
        // Only the fields the rules name (valid() alone would hand back whatever else was sent: a slug, a status, who made it).
        $data = array_intersect_key($validator->valid(), $validator->getRules());
        $failed = array_unique(array_map(fn (string $field): string => explode('.', $field)[0], array_keys($problems)));
        $broken = fn (string ...$fields): bool => array_intersect($fields, $failed) !== [];

        $tz = $data['timezone'] ?? $event?->timezone ?: 'Asia/Manila';

        if (array_key_exists('starts_at', $data)) {
            $data['starts_at'] = Carbon::parse($data['starts_at'], $tz)->utc();
        }
        if (array_key_exists('ends_at', $data)) {
            $data['ends_at'] = $data['ends_at'] === null ? null : Carbon::parse($data['ends_at'], $tz)->utc();
        }

        [$schedule, $scheduleProblems] = $this->schedule($data, $event);
        $problems = array_merge_recursive($problems, $scheduleProblems);
        $data = array_merge($data, $schedule['store']);

        $starts = $data['starts_at'] ?? $event?->starts_at;
        $ends = array_key_exists('ends_at', $data) ? $data['ends_at'] : $event?->ends_at;

        if (! $broken('starts_at', 'ends_at', 'timezone', 'event_days', 'day_times')) {
            if ($starts && $ends && $ends->lessThan($starts)) {
                $problems['ends_at'][] = 'The end time must be after the start time.';
            } elseif ($starts && $ends && $schedule['days'] > 1) {
                $lastDay = CompanyEvent::dayStartOf($starts, $tz, $schedule['times'], $schedule['days']);

                if ($ends->lessThan($lastDay)) {
                    $problems['ends_at'][] = 'The end time must not be before the start of the last day (day '.$schedule['days'].', '.$lastDay->clone()->setTimezone($tz)->format('Y-m-d H:i').').';
                }
            }
        }

        if (! $broken('place_lat', 'place_lng', 'place_id')) {
            [$pin, $pinProblems] = $this->pin($data, $event);
            $problems = array_merge_recursive($problems, $pinProblems);
            $data = array_merge($data, $pin);
        }

        if (array_key_exists('video_url', $data)) {
            $data['video_url'] = EventVideo::clean($data['video_url']);
        }

        if (array_key_exists('registration_fields', $data)) {
            try {
                $questions = RegistrationFields::clean(
                    $data['registration_fields'],
                    (array) ($event?->registration_fields ?? []),
                    (array) ($event?->retired_registration_fields ?? []),
                    $event === null ? [] : EventSeats::answerCounts($event),
                );

                $data['registration_fields'] = $questions['fields'] === [] ? null : $questions['fields'];
                $data['retired_registration_fields'] = $questions['retired'] === [] ? null : $questions['retired'];
            } catch (ValidationException $e) {
                $problems = array_merge_recursive($problems, $e->errors());
            }
        }

        // Where an agent's event appears: what is stored depends on the kind of event and on the site-wide setting, never on the input alone.
        unset($data['placement']);

        if (! $broken('placement')) {
            [$placement, $placementProblems] = $this->placementFor($input['placement'] ?? null, $creating, $event, $forAgent);
            $problems = array_merge_recursive($problems, $placementProblems);
            $data = array_merge($data, $placement);
        }

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        return $data;
    }

    /**
     * What to store for `placement` once this save is made, and what is wrong with it.
     *
     * - A new company event has none: whatever was sent is dropped.
     * - A new agent event is on `own_page` unless agents may choose and the form said otherwise.
     * - A change names a placement only for an agent's event, and only while agents may choose; one equal to what is stored is
     *   no change at all (the editor sends its current choice back with every save).
     *
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    private function placementFor(mixed $sent, bool $creating, ?CompanyEvent $event, ?int $forAgent): array
    {
        $sent = is_string($sent) && in_array($sent, CompanyEvent::PLACEMENTS, true) ? $sent : null;

        if ($creating) {
            if ($forAgent === null) {
                return [[], []];
            }

            return [['placement' => $this->placement->mayChoose() ? ($sent ?? CompanyEvent::PLACEMENT_OWN_PAGE) : CompanyEvent::PLACEMENT_OWN_PAGE], []];
        }

        if ($sent === null || $event === null) {
            return [[], []];
        }

        if (! $event->isAgentEvent()) {
            return [[], ['placement' => ['Company events always appear on the Filipino Homes events page, so there is no choice to make.']]];
        }

        if ($sent === $event->placement) {
            return [[], []];
        }

        if (! $this->placement->mayChoose()) {
            return [[], ['placement' => [AgentEventPlacement::LOCKED_MESSAGE]]];
        }

        return [['placement' => $sent], []];
    }

    /**
     * What a person or Claude sends as an empty box, as nothing: an empty time or seat count in a day list is "same as
     * the event", an empty pin field is no pin, and an empty video link is none.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function tidy(array $input): array
    {
        // An empty box for the pin is no pin (an empty latitude is not the point 0, 0).
        foreach (['place_lat', 'place_lng', 'place_id'] as $key) {
            if (array_key_exists($key, $input) && is_string($input[$key]) && trim($input[$key]) === '') {
                $input[$key] = null;
            }
        }

        foreach (['day_times', 'day_seats'] as $list) {
            if (isset($input[$list]) && is_array($input[$list])) {
                $input[$list] = array_map(fn (mixed $entry): mixed => is_string($entry) && trim($entry) === '' ? null : (is_string($entry) ? trim($entry) : $entry), $input[$list]);
            }
        }

        return $input;
    }

    /**
     * The days of the event once this save is made: how many, each day's time and seats, and what to store for them. The
     * three fields are stored together whenever any was sent (a different number of days changes what the lists must
     * hold), padded or cut to the number of days; an event of one day stores none, whatever was sent.
     *
     * @param  array<string, mixed>  $data  the validated fields
     * @return array{0: array{days: int, times: array<int, string|null>, store: array<string, mixed>}, 1: array<string, list<string>>}
     */
    private function schedule(array $data, ?CompanyEvent $event): array
    {
        $days = array_key_exists('event_days', $data) ? (int) $data['event_days'] : ($event?->dayCount() ?? 1);
        $times = (array) (array_key_exists('day_times', $data) ? $data['day_times'] : ($event?->day_times ?? []));
        $seats = (array) (array_key_exists('day_seats', $data) ? $data['day_seats'] : ($event?->day_seats ?? []));
        $problems = [];

        foreach (['day_times', 'day_seats'] as $list) {
            if (isset($data[$list]) && ! array_is_list($data[$list])) {
                $problems[$list][] = 'Send the '.($list === 'day_times' ? 'day times' : 'seats of each day').' as a list, one for each day.';
            }
        }

        $times = array_slice(array_pad(array_values($times), $days, null), 0, $days);
        $times[0] = null;
        $seats = array_map(fn (mixed $seat): ?int => $seat === null ? null : (int) $seat, array_slice(array_pad(array_values($seats), $days, null), 0, $days));

        $store = [];

        if (array_intersect(['event_days', 'day_times', 'day_seats'], array_keys($data)) !== []) {
            $single = $days === 1;
            $store = [
                'event_days' => $days,
                'day_times' => $single || count(array_filter($times, fn (?string $time): bool => $time !== null)) === 0 ? null : $times,
                'day_seats' => $single || count(array_filter($seats, fn (?int $seat): bool => $seat !== null)) === 0 ? null : $seats,
            ];
        }

        return [['days' => $days, 'times' => $times, 'store' => $store], $problems];
    }

    /**
     * The map pin once this save is made: a latitude and a longitude together, with the id of the place when the venue
     * came from a place search (a pin made on the map search has none).
     *
     * - Any of the three sent as null removes the whole pin, the place id with it: that is how an editor takes a pin off (all three
     *   as null) and what a caller that sends one of them means. The one exception is a null place id sent WITH coordinates, which
     *   is a pin by coordinates alone (the map search without a place id), not a removal.
     * - Coordinates sent without a place id are a new pin: the old id marked the old place, so it goes, never kept beside them.
     *   One coordinate sent alone moves that one, against the other as it is; a latitude sent with a longitude as null is
     *   a contradiction and is refused, and so is a place id sent with a removal.
     * - A place id sent alone is the id of the pin there is, and refused where there is none.
     * - A pin that was not sent is dropped when the place's text changes (an editor sends the place on every save, so only a real
     *   change counts): it marked the old place.
     *
     * @param  array<string, mixed>  $data  the validated fields
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>} what to store (nothing when the pin is as it was), and the problems
     */
    private function pin(array $data, ?CompanyEvent $event): array
    {
        $none = ['place_lat' => null, 'place_lng' => null, 'place_id' => null];
        $coordinates = array_intersect_key($data, ['place_lat' => true, 'place_lng' => true]);
        $given = array_filter($coordinates, fn (mixed $value): bool => $value !== null);
        $idSent = array_key_exists('place_id', $data);

        if ($coordinates === [] && ! $idSent) {
            $moved = $event !== null && array_key_exists('place', $data) && trim((string) $data['place']) !== trim((string) $event->place);
            $pinned = $event !== null && ($event->place_lat !== null || $event->place_lng !== null || $event->place_id !== null);

            return [$moved && $pinned ? $none : [], []];
        }

        if ($given !== [] && count($given) < count($coordinates)) {
            return [[], ['place_lat' => ['A map pin needs both a latitude and a longitude.']]];
        }

        // A coordinate as null, or only the place id as null: the pin is taken off.
        if (($coordinates !== [] && $given === []) || ($coordinates === [] && $data['place_id'] === null)) {
            return $idSent && $data['place_id'] !== null
                ? [[], ['place_id' => ['A place id needs a map pin: send its latitude and longitude too.']]]
                : [$none, []];
        }

        $round = fn (mixed $value): ?float => $value === null ? null : round((float) $value, 7);

        if ($coordinates === []) {
            if ($event === null || $event->place_lat === null || $event->place_lng === null) {
                return [[], ['place_id' => ['A place id needs a map pin: send its latitude and longitude too.']]];
            }

            return [['place_id' => $data['place_id']], []];
        }

        $lat = $round($given['place_lat'] ?? $event?->place_lat);
        $lng = $round($given['place_lng'] ?? $event?->place_lng);

        if (($lat === null) !== ($lng === null)) {
            return [[], ['place_lat' => ['A map pin needs both a latitude and a longitude.']]];
        }

        return [['place_lat' => $lat, 'place_lng' => $lng, 'place_id' => $data['place_id'] ?? null], []];
    }
}
