<?php

namespace App\Services\Events;

/**
 * Which links may be an event's video. The public page turns the link into a player (the website's toVideoEmbed), so
 * this accepts exactly the hosts that player knows (YouTube, Facebook, Instagram, TikTok, Vimeo and Google Drive) and
 * nothing else, and the two lists have to stay the same.
 *
 * The link ends up in an iframe on a public page, so it is held to what a browser reads the same way we do: https only,
 * a plain host (letters, digits, dots and dashes: no user name or password, no port, no look-alike spelled with
 * characters of another script), and that host must be the provider's own or one of its subdomains: "youtube.com.evil.example"
 * and "youtube.com@evil.example" are other sites. Nothing here ever fetches the link.
 *
 * The subdomains include a provider's redirector hosts (l.facebook.com, l.instagram.com), so the link as it was typed must never be
 * linked to or fetched: the public page builds a player from the known parts of a link and nothing else.
 */
final class EventVideo
{
    /** The most characters a link may have (the column's size). */
    public const MAX_LENGTH = 500;

    /**
     * Each provider as the person knows it, with the host names that are its own: "=" a host written exactly (a leading
     * "www." does not count), "." the host and every subdomain of it.
     */
    private const PROVIDERS = [
        'YouTube' => ['.youtube.com', '=youtu.be'],
        'Facebook' => ['.facebook.com', '=fb.watch'],
        'Instagram' => ['.instagram.com'],
        'TikTok' => ['.tiktok.com'],
        'Vimeo' => ['=vimeo.com'],
        'Google Drive' => ['=drive.google.com'],
    ];

    /** The provider's name for a link, or null when it is not an acceptable video link. */
    public static function provider(?string $url): ?string
    {
        $host = self::host($url);

        if ($host === null) {
            return null;
        }

        foreach (self::PROVIDERS as $name => $hosts) {
            foreach ($hosts as $rule) {
                $domain = substr($rule, 1);

                if (($rule[0] === '=' && $host === $domain) || ($rule[0] === '.' && ($host === $domain || str_ends_with($host, '.'.$domain)))) {
                    return $name;
                }
            }
        }

        return null;
    }

    public static function accepts(?string $url): bool
    {
        return self::provider($url) !== null;
    }

    /** The names of the providers, for a message that says which links work. */
    public static function providerNames(): string
    {
        $names = array_keys(self::PROVIDERS);
        $last = array_pop($names);

        return implode(', ', $names).' or '.$last;
    }

    /** The link as it is kept: trimmed, and null for nothing. */
    public static function clean(mixed $url): ?string
    {
        $url = is_string($url) ? trim($url) : '';

        return $url === '' ? null : $url;
    }

    /** The link's host, lower case and without a leading "www.", or null when the link is not a plain https one. */
    private static function host(?string $url): ?string
    {
        $url = (string) $url;

        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f<>"\'`\\\\]/', $url) === 1) {
            return null;
        }

        // The whole of the authority is the host: a "@" (a user name), a backslash, a port or anything else ends the match.
        if (preg_match('~^https://([a-z0-9][a-z0-9.-]*)(?:[/?\#]|$)~i', $url, $match) !== 1) {
            return null;
        }

        $host = strtolower(rtrim($match[1], '.'));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
