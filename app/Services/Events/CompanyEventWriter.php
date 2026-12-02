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
 */
class CompanyEventWriter
{
    public function __construct(
        private LandingCachePurger $purger,
        private CompanyEventPhotoService $photos,
        private RemoteImage $remote,
    ) {}

    /** @return array<string, string> the dashboard form's rules; everything required on create, piecemeal on edit */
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
            'capacity' => 'sometimes|nullable|integer|min:1|max:100000',
        ];
    }

    /**
     * @param  array<string, mixed>  $input  the form's fields (anything else is ignored)
     *
     * @throws ValidationException
     */
    public function create(array $input, ?int $userId, string $source): CompanyEvent
    {
        $event = new CompanyEvent(array_merge($this->prepare($input, creating: true), [
            'status' => CompanyEvent::STATUS_ACTIVE,
            'created_by' => $userId,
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
     */
    private function refreshPublicPages(CompanyEvent $event): void
    {
        $slug = $event->slug;

        DB::afterCommit(fn () => $this->purger->purgeCompanyEvents($slug));
    }

    /**
     * Validates the form's fields and turns the wall clocks into UTC in the event's timezone.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function prepare(array $input, bool $creating, ?CompanyEvent $event = null): array
    {
        $data = Validator::make($input, self::rules($creating))->validate();

        $tz = $data['timezone'] ?? $event?->timezone ?? 'Asia/Manila';

        if (array_key_exists('starts_at', $data)) {
            $data['starts_at'] = Carbon::parse($data['starts_at'], $tz)->utc();
        }
        if (array_key_exists('ends_at', $data)) {
            $data['ends_at'] = $data['ends_at'] === null ? null : Carbon::parse($data['ends_at'], $tz)->utc();
        }

        $starts = $data['starts_at'] ?? $event?->starts_at;
        $ends = array_key_exists('ends_at', $data) ? $data['ends_at'] : $event?->ends_at;
        if ($starts && $ends && $ends->lessThan($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'The end time must be after the start time.']);
        }

        return $data;
    }
}
