<?php

namespace Tests\Unit;

use App\Services\Events\EventVideo;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which links may be an event's video: the six hosts the public page's player knows, over https, and nothing that
 * only looks like one. The link ends up in an iframe on a public page, so a look-alike host is the attack to hold.
 */
class EventVideoTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function accepted(): array
    {
        return [
            'youtube watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'YouTube'],
            'youtube short link' => ['https://youtu.be/dQw4w9WgXcQ', 'YouTube'],
            'youtube mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'YouTube'],
            'youtube shorts' => ['https://youtube.com/shorts/abc123', 'YouTube'],
            'facebook video' => ['https://www.facebook.com/filipinohomes/videos/1234567890', 'Facebook'],
            'facebook watch link' => ['https://fb.watch/abc123/', 'Facebook'],
            'instagram reel' => ['https://www.instagram.com/reel/ABC123/', 'Instagram'],
            'tiktok' => ['https://www.tiktok.com/@someone/video/7123456789', 'TikTok'],
            'vimeo' => ['https://vimeo.com/123456789', 'Vimeo'],
            'vimeo with www' => ['https://www.vimeo.com/123456789', 'Vimeo'],
            'google drive' => ['https://drive.google.com/file/d/1AbC-dEf/view', 'Google Drive'],
            'upper case host' => ['https://WWW.YouTube.COM/watch?v=x', 'YouTube'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_link_on_a_host_the_player_knows_is_accepted_and_named_by_its_provider(string $url, string $provider): void
    {
        $this->assertSame($provider, EventVideo::provider($url));
        $this->assertTrue(EventVideo::accepts($url));
    }

    /** @return array<string, array{0: string}> */
    public static function refused(): array
    {
        return [
            'look-alike by suffix' => ['https://youtube.com.evil.example/watch?v=x'],
            'look-alike by prefix' => ['https://evilyoutube.com/watch?v=x'],
            'user name that is the provider' => ['https://youtube.com@evil.example/watch?v=x'],
            'user name and password' => ['https://user:pass@youtube.com/watch?v=x'],
            'backslash before the real host' => ['https://evil.example\\@youtube.com/'],
            'a port' => ['https://youtube.com:8443/watch?v=x'],
            'http, not https' => ['http://www.youtube.com/watch?v=x'],
            'a script' => ['javascript:alert(1)'],
            'a data url' => ['data:text/html;base64,PHNjcmlwdD4='],
            'no scheme' => ['www.youtube.com/watch?v=x'],
            'protocol relative' => ['//www.youtube.com/watch?v=x'],
            'a host of the player that is not accepted' => ['https://player.vimeo.com/video/123'],
            'the nocookie host' => ['https://www.youtube-nocookie.com/embed/x'],
            'another site' => ['https://example.com/video.mp4'],
            'a drive host that is not drive' => ['https://docs.google.com/file/d/1/view'],
            'a space in it' => ['https://www.youtube.com/watch?v=x y'],
            'a quote in it' => ['https://www.youtube.com/watch?v="x"'],
            'a letter of another script in the host' => ['https://www.youtubе.com/watch?v=x'],
            'empty' => [''],
            'only the scheme' => ['https://'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_look_alike_or_unsafe_link_is_refused(string $url): void
    {
        $this->assertNull(EventVideo::provider($url));
        $this->assertFalse(EventVideo::accepts($url));
    }

    public function test_a_link_longer_than_the_column_is_refused(): void
    {
        $this->assertFalse(EventVideo::accepts('https://www.youtube.com/watch?v='.str_repeat('a', EventVideo::MAX_LENGTH)));
    }

    public function test_clean_keeps_a_link_trimmed_and_nothing_as_null(): void
    {
        $this->assertSame('https://youtu.be/x', EventVideo::clean("  https://youtu.be/x \n"));
        $this->assertNull(EventVideo::clean('   '));
        $this->assertNull(EventVideo::clean(null));
        $this->assertNull(EventVideo::clean(12));
    }

    public function test_the_providers_are_named_for_a_message(): void
    {
        $this->assertSame('YouTube, Facebook, Instagram, TikTok, Vimeo or Google Drive', EventVideo::providerNames());
    }
}
