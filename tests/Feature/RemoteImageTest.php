<?php

namespace Tests\Feature;

use App\Services\Events\RemoteImage;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use RuntimeException;
use Tests\TestCase;

/**
 * A cover photo from a link is a request the server makes on someone's say-so: only public https images, never this
 * server, the private network or the cloud's metadata address, however the link gets there.
 */
class RemoteImageTest extends TestCase
{
    /** @var array<int, mixed> */
    private array $sent = [];

    /**
     * A fetcher whose DNS answers come from $dns and whose web answers are $responses, in order.
     *
     * @param  array<string, list<string>>  $dns
     * @param  list<Response>  $responses
     */
    private function fetcher(array $dns, array $responses): RemoteImage
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new class(new Client(['handler' => $stack]), $dns) extends RemoteImage
        {
            /** @param  array<string, list<string>>  $dns */
            public function __construct(Client $http, private array $dns)
            {
                parent::__construct($http);
            }

            protected function addresses(string $host): array
            {
                return $this->dns[$host] ?? [];
            }
        };
    }

    private static function jpeg(): string
    {
        $img = imagecreatetruecolor(32, 32);
        ob_start();
        imagejpeg($img);

        return (string) ob_get_clean();
    }

    private function refuses(RemoteImage $fetcher, string $url, string $why): void
    {
        try {
            $fetcher->fetch($url);
            $this->fail("{$url} was fetched: {$why}");
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
    }

    public function test_a_public_https_image_is_fetched_from_the_address_that_was_checked(): void
    {
        $fetcher = $this->fetcher(['cdn.example.com' => ['93.184.216.34']], [new Response(200, ['Content-Type' => 'image/jpeg'], self::jpeg())]);

        $file = $fetcher->fetch('https://cdn.example.com/cover.jpg');

        $this->assertSame(self::jpeg(), file_get_contents($file->getPathname()));
        $this->assertSame('image/jpeg', $file->getClientMimeType());
        $this->assertSame(['cdn.example.com:443:93.184.216.34'], $this->sent[0]['options']['curl'][CURLOPT_RESOLVE], 'pinned to the checked address');
        $fetcher->delete($file);
        $this->assertFileDoesNotExist($file->getPathname());
    }

    public function test_links_that_reach_inside_are_refused_before_any_request(): void
    {
        $fetcher = $this->fetcher([
            'internal.example.com' => ['10.0.0.5'],
            'mixed.example.com' => ['93.184.216.34', '192.168.1.10'],
            'metadata.example.com' => ['169.254.169.254'],
            'cgnat.example.com' => ['100.100.100.200'],
            'v6.example.com' => ['::1'],
            'mapped.example.com' => ['::ffff:127.0.0.1'],
            'nowhere.example.com' => [],
        ], []);

        foreach ([
            'http://cdn.example.com/a.jpg' => 'not https',
            'ftp://cdn.example.com/a.jpg' => 'not https',
            'https://user:pw@cdn.example.com/a.jpg' => 'credentials in the link',
            'https://cdn.example.com:8443/a.jpg' => 'another port',
            'https://127.0.0.1/a.jpg' => 'loopback',
            'https://169.254.169.254/latest/meta-data' => 'cloud metadata',
            'https://[::1]/a.jpg' => 'IPv6 loopback',
            'https://internal.example.com/a.jpg' => 'resolves to a private address',
            'https://mixed.example.com/a.jpg' => 'one of its addresses is private',
            'https://metadata.example.com/a.jpg' => 'resolves to the metadata address',
            'https://cgnat.example.com/a.jpg' => 'shared (CGNAT) address',
            'https://v6.example.com/a.jpg' => 'resolves to IPv6 loopback',
            'https://mapped.example.com/a.jpg' => 'IPv4 loopback inside IPv6',
            'https://nowhere.example.com/a.jpg' => 'does not resolve',
            'not a link' => 'not a link',
        ] as $url => $why) {
            $this->refuses($fetcher, $url, $why);
        }

        $this->assertSame([], $this->sent, 'nothing was requested');
    }

    public function test_a_redirect_is_checked_like_the_link_itself(): void
    {
        $fetcher = $this->fetcher(['cdn.example.com' => ['93.184.216.34'], 'img.example.net' => ['93.184.216.35']], [
            new Response(302, ['Location' => 'https://img.example.net/real.jpg']),
            new Response(200, ['Content-Type' => 'image/jpeg'], self::jpeg()),
        ]);
        $this->assertFileExists($fetcher->fetch('https://cdn.example.com/short')->getPathname());
        $this->assertSame('https://img.example.net/real.jpg', (string) $this->sent[1]['request']->getUri());

        $this->sent = [];
        $sneaky = $this->fetcher(['cdn.example.com' => ['93.184.216.34']], [new Response(302, ['Location' => 'https://169.254.169.254/latest/meta-data'])]);
        $this->refuses($sneaky, 'https://cdn.example.com/short', 'redirects to the metadata address');
        $this->assertCount(1, $this->sent, 'the redirect target was never requested');

        $loop = $this->fetcher(['cdn.example.com' => ['93.184.216.34']], array_fill(0, 5, new Response(302, ['Location' => 'https://cdn.example.com/again'])));
        $this->refuses($loop, 'https://cdn.example.com/again', 'too many redirects');
    }

    public function test_only_a_jpg_png_or_webp_of_at_most_15_mb(): void
    {
        $dns = ['cdn.example.com' => ['93.184.216.34']];

        $this->refuses($this->fetcher($dns, [new Response(200, ['Content-Type' => 'text/html'], '<html>')]), 'https://cdn.example.com/page', 'a web page');
        $this->refuses($this->fetcher($dns, [new Response(200, ['Content-Type' => 'image/svg+xml'], '<svg/>')]), 'https://cdn.example.com/a.svg', 'an SVG');
        $this->refuses($this->fetcher($dns, [new Response(404)]), 'https://cdn.example.com/gone.jpg', 'not found');
        $this->refuses($this->fetcher($dns, [new Response(200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) (RemoteImage::MAX_BYTES + 1)], 'x')]), 'https://cdn.example.com/big.jpg', 'says it is too big');
        $this->refuses($this->fetcher($dns, [new Response(200, ['Content-Type' => 'image/jpeg'], str_repeat('x', RemoteImage::MAX_BYTES + 1))]), 'https://cdn.example.com/big.jpg', 'is too big without saying so');
        $this->refuses($this->fetcher($dns, [new Response(200, ['Content-Type' => 'image/jpeg'], '')]), 'https://cdn.example.com/empty.jpg', 'empty');
    }
}
