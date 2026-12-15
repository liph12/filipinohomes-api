<?php

namespace App\Support;

use App\Services\Events\EventVideo;
use Closure;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A listing's own video link (listings.video_url, migration 2026_12_15_000001).
 *
 * The link is held to the same rule as an event's video (EventVideo): the public page turns it into a player through
 * the website's toVideoEmbed, which knows the same providers, so the two lists stay one.
 *
 * Migrations are run by hand on api2 after the code is live, so until the column exists the code neither writes the
 * field nor fails a listing save over it: ready() is asked first.
 */
final class ListingVideo
{
    private const FLAG = 'listings.video_url_ready';

    /** Remembered for the rest of the request once TRUE, never while false (see SiteUpdateSchema::ready()). */
    public static function ready(): bool
    {
        $app = app();

        if ($app->bound(self::FLAG)) {
            return true;
        }

        try {
            $ready = Schema::hasColumn('listings', 'video_url');
        } catch (Throwable) {
            return false;
        }

        if ($ready) {
            $app->instance(self::FLAG, true);
        }

        return $ready;
    }

    /** The validation rules for the field, on a create or an edit. */
    public static function rules(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:'.EventVideo::MAX_LENGTH, function (string $attribute, mixed $value, Closure $fail): void {
            $url = EventVideo::clean($value);
            if ($url !== null && ! EventVideo::accepts($url)) {
                $fail('The video link must be a public https link from '.EventVideo::providerNames().'.');
            }
        }];
    }

    /**
     * The column's value to save from a request's data: the cleaned link (null for an empty one) when the field was sent
     * and the column exists, else nothing (the column stays as it is).
     *
     * @return array{video_url?: string|null}
     */
    public static function fromInput(array $data): array
    {
        if (! array_key_exists('video_url', $data) || ! self::ready()) {
            return [];
        }

        return ['video_url' => EventVideo::clean($data['video_url'])];
    }
}
