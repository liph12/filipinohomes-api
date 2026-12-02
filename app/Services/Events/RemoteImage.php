<?php

namespace App\Services\Events;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * An image fetched from a link someone gave (Claude's cover_photo_link), as an upload the event photo pipeline takes.
 *
 * A link from outside is a request the server makes on someone's say-so, so it is held to the narrowest thing that
 * works for "a photo that is online":
 *  - https only, on the standard port, with no user name or password in it;
 *  - the host must resolve ONLY to public internet addresses (never this server, the private network or the cloud's
 *    metadata address), and the request goes to the address that was checked (pinned), so the name cannot be
 *    switched to a private one between the check and the request;
 *  - at most three redirects, each checked the same way;
 *  - JPG, PNG or WebP, at most 15 MB, read in pieces and stopped at the limit; short timeouts.
 * What comes back is then checked and re-encoded by CompanyEventPhotoService exactly like a dashboard upload, so a
 * file that only claims to be an image goes no further.
 */
class RemoteImage
{
    public const MAX_BYTES = 15 * 1024 * 1024;

    private const MAX_REDIRECTS = 3;

    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private ?ClientInterface $http = null) {}

    /**
     * The image at `$url`, saved to a temporary file. The caller deletes it (delete()).
     *
     * @throws RuntimeException with a message that can be told to the person
     */
    public function fetch(string $url): UploadedFile
    {
        $url = trim($url);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $address] = $this->check($url);

            try {
                $response = $this->http()->request('GET', $url, [
                    'allow_redirects' => false,
                    'http_errors' => false,
                    'stream' => true,
                    'connect_timeout' => 5,
                    'read_timeout' => 10,
                    'timeout' => 25,
                    'headers' => ['Accept' => implode(',', array_keys(self::TYPES)), 'User-Agent' => 'FilipinoHomes-EventPhoto/1.0'],
                    'curl' => [
                        // The address that was checked, not a second lookup.
                        CURLOPT_RESOLVE => [$host.':443:'.(str_contains($address, ':') ? '['.$address.']' : $address)],
                        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    ],
                ]);
            } catch (Throwable) {
                throw new RuntimeException('That link could not be opened. Check that it is a public link to the image.');
            }

            $status = $response->getStatusCode();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = $response->getHeaderLine('Location');
                if ($location === '') {
                    break;
                }
                $url = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($location));

                continue;
            }

            if ($status !== 200) {
                throw new RuntimeException("That link did not give the image (the site answered {$status}). It may be private or need a sign-in: use the upload link instead.");
            }

            $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
            if (! isset(self::TYPES[$type])) {
                throw new RuntimeException('That link is not a JPG, PNG or WebP image (it may be a web page showing the photo). Use a direct link to the image, or the upload link.');
            }

            $length = $response->getHeaderLine('Content-Length');
            if ($length !== '' && (int) $length > self::MAX_BYTES) {
                throw new RuntimeException('That image is larger than 15 MB.');
            }

            return $this->save($response->getBody(), $type);
        }

        throw new RuntimeException('That link redirects too many times. Use a direct link to the image, or the upload link.');
    }

    /** Removes the temporary file fetch() made. */
    public function delete(UploadedFile $file): void
    {
        @unlink($file->getPathname());
    }

    /**
     * The host of an allowed link and the public address it is fetched from.
     *
     * @return array{0: string, 1: string}
     */
    private function check(string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            throw new RuntimeException('The cover photo link must be a full https:// link to the image.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            throw new RuntimeException('That kind of link is not accepted. Use a plain https:// link to the image.');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->addresses($host);

        if ($addresses === []) {
            throw new RuntimeException('That link\'s site could not be found.');
        }

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                throw new RuntimeException('That link points somewhere the server will not fetch from. Use a public link to the image.');
            }
        }

        // An IPv4 address first: it works on every network.
        usort($addresses, fn (string $a, string $b): int => str_contains($a, ':') <=> str_contains($b, ':'));

        return [$host, $addresses[0]];
    }

    /**
     * Every address the host resolves to (A and AAAA): all of them are checked, so a host that also points at a
     * private address is refused.
     *
     * @return list<string>
     */
    protected function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_unique(array_filter(array_map(
            fn (array $r): ?string => $r['ip'] ?? $r['ipv6'] ?? null,
            $records,
        ))));
    }

    /** Not private, reserved, loopback, link-local (cloud metadata), shared (CGNAT) or an IPv4 address hidden in IPv6. */
    private function isPublic(string $address): bool
    {
        // ::ffff:10.0.0.1 and the like are judged as the IPv4 address they carry.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $address, $m)) {
            $address = $m[1];
        } elseif (str_contains($address, ':') && preg_match('/^(::|64:ff9b::|2002:)/i', $address)) {
            return false; // unspecified, NAT64 and 6to4 can all lead back to an IPv4 address.
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $n = ip2long($address);
            foreach ([['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 4]] as [$net, $bits]) {
                $mask = -1 << (32 - $bits);
                if (($n & $mask) === (ip2long($net) & $mask)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function save(StreamInterface $body, string $type): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'evphoto');
        $out = fopen($path, 'wb');
        $bytes = 0;

        try {
            while (! $body->eof()) {
                $chunk = $body->read(65536);
                $bytes += strlen($chunk);
                if ($bytes > self::MAX_BYTES) {
                    throw new RuntimeException('That image is larger than 15 MB.');
                }
                fwrite($out, $chunk);
            }
        } catch (RuntimeException $e) {
            fclose($out);
            @unlink($path);

            throw $e;
        }

        fclose($out);

        if ($bytes === 0) {
            @unlink($path);

            throw new RuntimeException('That link gave an empty file.');
        }

        return new UploadedFile($path, 'cover.'.self::TYPES[$type], $type, null, true);
    }

    private function http(): ClientInterface
    {
        return $this->http ??= new Client;
    }
}
