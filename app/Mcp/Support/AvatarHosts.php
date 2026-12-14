<?php

namespace App\Mcp\Support;

use App\Mcp\Apps\MagazinesApp;
use App\Support\AvatarUrl;

/**
 * Where the profile pictures a box in the chat may show come from, and which of a person's stored addresses it may be handed.
 * The same list is both what the box's page lets the host load (its content security policy: InquiryReplyApp) and what the server
 * hands it (url()), so an address on any other host is never given and, were it given, would not load: the box then shows the
 * person's initials, which is also what it shows while a picture loads and for a person who has none.
 *
 * The pictures here are the ones the website itself shows in its inbox: ours on the storage (`members/{id}/photo/...`, on the bucket's
 * own address and on the regional endpoint that older rows carry), and the ones a sign-in with Google or Facebook brought along.
 */
final class AvatarHosts
{
    /** The longest address kept: a longer one is not a picture's. */
    private const MAX_LENGTH = 500;

    /** The regional storage endpoint the older avatar rows point at, and the bucket folders of ours it may be handed from. */
    private const REGIONAL = 'https://s3-ap-southeast-1.amazonaws.com';

    private const BUCKET = 'filipinohomes';

    /** @return list<string> the origins the box may load pictures from (its CSP) */
    public static function origins(): array
    {
        return array_values(array_unique([
            ...MagazinesApp::imageHosts(),
            self::REGIONAL,
            'https://lh3.googleusercontent.com',
            'https://lh4.googleusercontent.com',
            'https://lh5.googleusercontent.com',
            'https://lh6.googleusercontent.com',
            'https://graph.facebook.com',
            'https://platform-lookaside.fbsbx.com',
        ]));
    }

    /** The address as the box may be given it (https, a host above, and on the shared regional endpoint only our own bucket), or null. */
    public static function url(mixed $stored): ?string
    {
        $url = AvatarUrl::clean($stored);

        if (! is_string($url) || strlen($url) > self::MAX_LENGTH || ! str_starts_with($url, 'https://') || preg_match('/[\s"\'<>]/', $url) === 1) {
            return null;
        }

        if (str_starts_with($url, self::REGIONAL.'/')) {
            $ours = array_filter([self::BUCKET, (string) config('filesystems.disks.s3.bucket')], fn (string $bucket): bool => $bucket !== '');

            foreach ($ours as $bucket) {
                if (str_starts_with($url, self::REGIONAL.'/'.$bucket.'/')) {
                    return $url;
                }
            }

            return null;
        }

        foreach (self::origins() as $origin) {
            if (str_starts_with($url, $origin.'/')) {
                return $url;
            }
        }

        return null;
    }
}
