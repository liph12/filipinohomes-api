<?php

namespace App\Services\Events;

use App\Models\CompanyEvent;
use App\Models\CompanyEventPhoto;
use App\Natcon\Services\LandingCachePurger;
use App\Services\CompanyEventPhotoService;
use RuntimeException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Creating and editing a company event, in one place for the dashboard's event manager
 * (CompanyEventController) and Claude (the MCP's fh_create_event / fh_update_event), so both take the
 * same fields, the same rules and the same defaults and leave the same row behind.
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
        $this->purger->purgeCompanyEvents($event->slug);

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
        $this->purger->purgeCompanyEvents($event->slug);

        return $event;
    }

    /**
     * The event's cover photo from a public link to the image (Claude's cover_photo_url): fetched under RemoteImage's
     * rules, then checked and stored exactly like a dashboard upload, replacing the photo the event had (one per event).
     *
     * @throws RuntimeException with a message that can be told to the person; the event is left as it was
     */
    public function coverFromUrl(CompanyEvent $event, string $url, ?int $userId): CompanyEventPhoto
    {
        $file = $this->remote->fetch($url);

        try {
            $photo = $this->photos->store($event, $file, $userId);
        } finally {
            $this->remote->delete($file);
        }

        $this->purger->purgeCompanyEvents($event->slug);

        return $photo;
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
