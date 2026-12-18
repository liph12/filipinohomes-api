<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Artisan only auto-discovers app/Console/Commands. The NATCON module keeps
    // its commands with the rest of the feature, so that path is registered
    // explicitly — withCommands() MERGES with the default rather than replacing
    // it, so the other 21 commands are unaffected.
    //
    // ⚠️ Point at the Console directory, not app/Natcon: discovery is recursive
    //    and would otherwise reflect over every class in the module on each
    //    console boot.
    //
    // ⚠️ `php artisan schedule:list` will NOT catch a mistake here. Schedule
    //    entries pass a signature string, so Laravel never resolves the class —
    //    all three NATCON entries render fine whether or not this line exists,
    //    and you'd find out from cron stderr at 00:01. Verify with
    //    `php artisan list natcon` (must show 3).
    ->withCommands([__DIR__.'/../app/Natcon/Console'])
    ->withMiddleware(function (Middleware $middleware): void {
        // Traffic arrives through Cloudflare, so REMOTE_ADDR is a Cloudflare
        // edge IP and the real visitor is in X-Forwarded-For. Trust ONLY
        // Cloudflare's published ranges (never '*', which would let any client
        // spoof their IP) so $request->ip() — used for login logs and session
        // geolocation — resolves to the actual visitor.
        $middleware->trustProxies(at: [
            // Cloudflare IPv4 — https://www.cloudflare.com/ips-v4
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
            // Cloudflare IPv6 — https://www.cloudflare.com/ips-v6
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
            // Local reverse proxy, if any (loopback can't be spoofed externally)
            '127.0.0.1',
            '::1',
            // The AWS load balancer (filipinohomes-alb) in shared-vpc's public subnets. It adds
            // the Cloudflare edge's IP to X-Forwarded-For, and only it can reach the ECS
            // containers (security group filipinohomes-sg-ecs). These private ranges can't
            // reach the current server.
            '10.0.0.0/20',
            '10.0.16.0/20',
            // Only trust the client-IP header — leaves scheme/host/port
            // detection exactly as it is today, so the sole production change
            // is that $request->ip() resolves to the real visitor.
        ], headers: SymfonyRequest::HEADER_X_FORWARDED_FOR);

        // Laravel runs `throttle` ahead of route middleware it doesn't know. FH One's limit is per
        // key, so the key has to be checked first, or every key would share one bucket per IP and
        // unauthenticated calls would eat into a good key's allowance.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\VerifyFhOneKey::class,
        );

        $middleware->alias([
            'strip.tags'           => \App\Http\Middleware\StripHtmlTags::class,
            'verify.guest.token'   => \App\Http\Middleware\VerifyGuestToken::class,
            'verify.fh.agent.token' => \App\Http\Middleware\VerifyFhAgentToken::class,
            'verify.service.token' => \App\Http\Middleware\VerifyServiceToken::class,
            'verify.lr.token'      => \App\Http\Middleware\VerifyLrToken::class,
            'verify.fhone'         => \App\Http\Middleware\VerifyFhOneKey::class,
            'mcp.key'              => \App\Http\Middleware\AuthenticateMcpKey::class,
            'agent.active'         => \App\Http\Middleware\EnsureAgentActive::class,
            'team.secretary'       => \App\Http\Middleware\EnsureTeamSecretary::class,
        ]);

        // Every api call: a team secretary is held to what they may do (the middleware passes anyone else straight
        // through). On the group rather than on route groups so a route added later cannot forget it.
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureTeamSecretary::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn(Request $request) => $request->is('api/*') || $request->wantsJson()
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return response()->json(['message' => 'Unauthorized'], 401);
        });
    })->create();