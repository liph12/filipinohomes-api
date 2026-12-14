<?php

namespace App\Services;

use App\Models\SiteUpdate;
use App\Models\SiteUpdateImage;
use App\Natcon\Services\PhotoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use RuntimeException;

/**
 * Stores a picture of a "What's new" entry: encode (main + thumb), upload to S3, append a row.
 *
 * The shape of CompanyEventPhotoService (and the same PhotoService::inspect() gate, which is a guard and not a tuning
 * knob) with what screenshots need instead of what photographs need:
 *   - WebP at quality 90, not a JPEG: coloured text on white fringes in a lossy JPEG, and a screenshot is mostly text;
 *   - the WIDTH is capped, not the box: a phone screenshot is tall and narrow, and fitting it in a square would shrink
 *     the text until it blurs. A phone picture is capped at 1440 wide, a desktop one at 2560; both at 4096 tall;
 *   - any number of pictures per entry, and no replace step.
 *
 * Every upload is public on S3 like all of ours, "admin only" hides the address from agents and is not a lock: nothing
 * real (a client, a phone number) may be in a screenshot, however it is flagged.
 */
final class SiteUpdateImageService
{
    private const PHONE_WIDTH = 1440;

    private const DESKTOP_WIDTH = 2560;

    private const MAX_HEIGHT = 4096;

    private const QUALITY = 90;

    private const THUMB_WIDTH = 480;

    private const THUMB_QUALITY = 80;

    private const S3_PREFIX = 'filipinohomes-new/site-updates';

    public function __construct(private PhotoService $photos) {}

    /**
     * @param  array{kind?: string, admin_only?: bool, alt?: ?string, caption?: ?string, wide?: bool, source_hash?: ?string}  $meta
     */
    public function store(SiteUpdate $update, UploadedFile $file, array $meta = []): SiteUpdateImage
    {
        // Before Intervention touches the file: the gate runs on getimagesize(), not the decoder.
        $check = $this->photos->inspect($file);
        if (! $check['ok']) {
            throw new RuntimeException($check['reason'] ?? 'Unsupported image.');
        }

        $manager = new ImageManager(new Driver);
        $image = $manager->read($file->getRealPath())
            ->scaleDown(width: ($meta['wide'] ?? false) ? self::DESKTOP_WIDTH : self::PHONE_WIDTH)
            ->scaleDown(height: self::MAX_HEIGHT);
        $encoded = (string) $image->toWebp(self::QUALITY);

        // The thumb from a FRESH read of the encoded bytes: Intervention v3 mutates in place, so scaling $image again
        // would compound and the recorded width and height would describe a different file.
        $thumbEncoded = (string) $manager->read($encoded)->scaleDown(width: self::THUMB_WIDTH)->toWebp(self::THUMB_QUALITY);

        $uuid = (string) Str::uuid();
        $key = self::S3_PREFIX.'/'.$uuid.'.webp';
        $thumbKey = self::S3_PREFIX.'/'.$uuid.'-480.webp';

        Storage::disk('s3')->put($key, $encoded, 'public');
        Storage::disk('s3')->put($thumbKey, $thumbEncoded, 'public');

        $base = rtrim((string) config('filesystems.disks.s3.url'), '/');

        return SiteUpdateImage::query()->create([
            'site_update_id' => $update->id,
            'kind' => in_array($meta['kind'] ?? null, SiteUpdateImage::KINDS, true) ? $meta['kind'] : 'plain',
            'admin_only' => (bool) ($meta['admin_only'] ?? false),
            'image_url' => $base.'/'.$key,
            'thumb_url' => $base.'/'.$thumbKey,
            's3_key' => $key,
            'width' => $image->width(),
            'height' => $image->height(),
            'alt' => $this->clip($meta['alt'] ?? null),
            'caption' => $this->clip($meta['caption'] ?? null),
            // The end of the row, counted over every picture of the entry so a removed one never collides.
            'sort_order' => (int) SiteUpdateImage::query()->where('site_update_id', $update->id)->max('sort_order') + 1,
            'source_hash' => $meta['source_hash'] ?? null,
        ]);
    }

    private function clip(?string $text): ?string
    {
        $text = $text === null ? null : trim($text);

        return $text === null || $text === '' ? null : Str::limit($text, 300, '');
    }
}
