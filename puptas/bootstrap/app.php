<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;


return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        channels: __DIR__ . '/../routes/channels.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__ . '/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware) {
        // Replace default TrustProxies with TrustRailwayProxy to properly resolve
        // the client IP from Railway's edge (100.0.0.0/8 private mesh) and protect against spoofing
        $middleware->replace(
            \Illuminate\Http\Middleware\TrustProxies::class,
            \App\Http\Middleware\TrustRailwayProxy::class,
        );

        // Replace Jetstream's ShareInertiaData with a lightweight version
        // to prevent $user->toArray() from loading all relationships on every request
        $middleware->replace(
            \Laravel\Jetstream\Http\Middleware\ShareInertiaData::class,
            \App\Http\Middleware\ShareInertiaData::class,
        );
        
        $middleware->web(append: [
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\RefreshIdpToken::class,
        ]);

        $middleware->api(append: [
            \App\Http\Middleware\SecurityHeaders::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            // Add any routes that should be exempt from CSRF protection
        ]);

        // Encrypt all cookies except XSRF-TOKEN.
        // XSRF-TOKEN must remain unencrypted so the browser's JS can read it
        // and attach it to AJAX/Inertia requests as a CSRF header.
        // All other cookies (session, access_token, refresh_token) are encrypted
        // so their values cannot be read or tampered with even if intercepted.
        $middleware->encryptCookies(except: [
            'XSRF-TOKEN',
        ]);

        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
            'client' => \Laravel\Passport\Http\Middleware\CheckClientCredentials::class,
            'medical.webhook' => \App\Http\Middleware\VerifyMedicalWebhookSignature::class,
            'refresh.idp' => \App\Http\Middleware\RefreshIdpToken::class,
            'idp.maintenance' => \App\Http\Middleware\IdpMaintenanceMode::class,
            'ensure.idp.down' => \App\Http\Middleware\EnsureIdpIsDown::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Throwable $e, Request $request) {
            return app(\App\Exceptions\Handler::class)->render($request, $e);
        });
    })
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule) {
        // Do not schedule tokens:prune-expired until the command prunes using
        // a column/criterion that reflects final token-record expiry rather than
        // the access-token expires_at used by middleware.
        
        // Prune models (e.g. AuditLog) daily
        $schedule->command('model:prune')->daily();

        // Automated Data Retention & Disposal Policy enforcement (scheduled daily at off-peak 02:00 AM when enabled)
        if (config('data_retention.enabled', false)) {
            $schedule->command('data-retention:purge --force')->dailyAt('02:00');
        }

        // Purge old audit logs monthly (retain 1 year of logs for compliance)
        $schedule->command('audit:purge --days=365')->monthly()->at('03:00');

        // Check IDP Health every minute for the emergency fallback
        $schedule->command('idp:check-health')->everyMinute();

        // Detect suspicious activity patterns every 15 minutes
        // Rules: brute-force IPs, bulk deletes, off-hours access, PII unmask spikes
        $schedule->command('audit:detect-suspicious')->everyFifteenMinutes();
    })->create();
