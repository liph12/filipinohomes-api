<?php

namespace App\Providers;

use App\Mail\Transport\FailoverTransport;
use App\Services\Agent\AgentCachePurger;
use App\Services\AuditMailService;
use App\Services\TeamLeadershipService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TeamLeadershipService::class);
        $this->app->singleton(AuditMailService::class);
        // Singleton so the per-request id/tag accumulation in
        // AgentCachePurger actually spans every call made during the
        // request — a plain `app(AgentCachePurger::class)` resolution
        // would otherwise hand back a fresh, empty instance every time.
        $this->app->singleton(AgentCachePurger::class);
        // The same for the homepage's Featured section: one call however many boosts a request changes.
        $this->app->singleton(\App\Services\Listing\FeaturedRailCachePurger::class);
        // One per request: what it reads about a conversation is kept while the request's resources are built.
        $this->app->scoped(\App\Services\Inquiry\FilipinohomesContact::class);
    }

    public function boot(): void
    {
        // Define API limiter
        RateLimiter::for('api', function (Request $request) {
            // Trusted Next.js build server — bypass per-IP limit so SSG
            // pre-rendering (~3,500 pages × 5 calls) doesn't trip the
            // 120 req/min ceiling. Token is server-side only; never sent
            // by browser clients. EC2 load is controlled separately via
            // NEXT_PRIVATE_WORKER_COUNT on the Vercel build side.
            $buildToken = config('app.build_token');
            if ($buildToken && $request->header('X-Build-Token') === $buildToken) {
                return Limit::none();
            }

            // Same standing for our own backends (natcon-api-v2): a request
            // already carrying the service secret has authenticated as one of
            // our servers, and throttling server-to-server sync would just
            // make the sync flaky. VerifyServiceToken does the real gate.
            $serviceToken = config('app.fh_service_token');
            if ($serviceToken && hash_equals($serviceToken, (string) $request->header('X-FH-Service-Token', ''))) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        // BIR zonal values (GET /zonal/*): 60 a minute per visitor, its own counter. The website's server
        // renders carry the build token and aren't counted, or a crawl of the listing and location pages
        // from Vercel's few addresses would hide the zonal block once the minute's 60 were used.
        RateLimiter::for('zonal', function (Request $request) {
            $buildToken = config('app.build_token');
            if ($buildToken && hash_equals($buildToken, (string) $request->header('X-Build-Token', ''))) {
                return Limit::none();
            }

            return Limit::perMinute(60)->by('zonal|'.$request->ip());
        });

        // FH One's own limit, one bucket per key (VerifyFhOneKey runs first and names it).
        // Unlike 'api', no token lifts it: a key that misbehaves is slowed whatever else it holds.
        RateLimiter::for('fhone', function (Request $request) {
            return Limit::perMinute((int) config('fhone.rate_limit', 120))->by(
                'fhone:'.($request->attributes->get('fhone.key') ?? $request->ip())
            );
        });

        // Optional: auth limiter
        RateLimiter::for('auth', function (Request $request) {
            // Normalised: MySQL matches emails case-insensitively, so a raw
            // key gave every case variant of one address its own bucket.
            $email = $request->input('email');

            return Limit::perMinute(5)->by(
                (is_string($email) ? Str::lower(trim($email)) : '').'|'.$request->ip()
            );
        });

        // Optional: chat limiter
        RateLimiter::for('chat', function (Request $request) {
            return Limit::perMinute(300)->by(
                $request->user()?->id ?: $request->ip()
            );
        });

        // NATCON awardee photo upload. This is the only unauthenticated route in
        // the app that writes to production S3, so it gets its own tight limiter
        // rather than riding the 120/min `api` allowance.
        //
        // Two keys on purpose: the per-token limit stops one awardee re-uploading
        // in a loop, and the per-IP limit stops one actor cycling stolen or
        // guessed tokens. Neither alone is sufficient — a shared office NAT would
        // trip a per-IP-only limit for legitimate colleagues.
        /**
         * Reacting to an announcement. Anonymous, so there is no account to
         * limit — the two keys are the browser's visitor id and the IP, and
         * both are needed: the visitor id is clearable (one person could loop
         * it), and the IP is shared (one office is legitimately many people, so
         * it must be the looser of the two).
         *
         * Generous on purpose. Reading the feed and reacting to several posts is
         * normal behaviour; this exists to stop a script, not a keen reader.
         */
        RateLimiter::for('natcon-react', function (Request $request) {
            $visitor = (string) $request->input('visitor_id');

            return [
                Limit::perMinute(20)->by('natcon-react-vid:'.sha1($visitor ?: 'anon')),
                Limit::perMinute(60)->by('natcon-react-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('natcon-upload', function (Request $request) {
            $token = (string) $request->input('t');

            return [
                Limit::perHour(6)->by('natcon-tok:'.sha1($token ?: 'anon')),
                Limit::perHour(30)->by('natcon-ip:'.$request->ip()),
            ];
        });

        // Photographer upload invites: hundreds of files per session is the
        // NORMAL case on event day, so this is sized for throughput, not
        // suspicion — the invite token (revocable, admin-minted) is the real
        // control. Keyed on the token first; the IP ceiling is deliberately
        // loose because several photographers share the venue's NAT'd wifi.
        RateLimiter::for('gallery-invite-upload', function (Request $request) {
            $token = (string) $request->input('t');

            return [
                Limit::perMinute(30)->by('gi-tok:'.sha1($token ?: 'anon')),
                Limit::perHour(600)->by('gi-tok-h:'.sha1($token ?: 'anon')),
                Limit::perMinute(90)->by('gi-ip:'.$request->ip()),
            ];
        });

        // Global outbound-mail audit. Every successful Mail::send
        // in the app fires Illuminate\Mail\Events\MessageSent, so
        // this listener captures all of them — Get In Touch,
        // Contact Us, OTP login, inquiry mailers, notifications,
        // anything that ships an email. Failure-side writes are
        // handled at each Mail::send call site via try/catch +
        // AuditMailService::recordFailure (Laravel doesn't expose
        // a MessageFailed event).
        // People who left FH (resigned, terminated, agent profile removed)
        // get no email: their addresses come off every message before it
        // leaves, and a message with nobody left is not sent (LeftCompany).
        Event::listen(MessageSending::class, [\App\Mail\LeftCompanyMailGate::class, 'handle']);

        Event::listen(MessageSent::class, function (MessageSent $event) {
            app(AuditMailService::class)->recordSent($event);
        });

        // MAIL_MAILER=failover: the website's SMTP accounts in order, logging
        // which one delivered each email (config/mail.php, Email Health).
        Mail::extend('fh_failover', fn (array $config) => new FailoverTransport(
            fn (string $mailer) => Mail::createSymfonyTransport(config("mail.mailers.{$mailer}")),
            (int) ($config['retry_after'] ?? 60),
        ));
    }
}
