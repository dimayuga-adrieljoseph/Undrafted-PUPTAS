<?php

namespace App\Exceptions;

use App\Models\AuditLog;
use App\Services\AuditLogService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * Sensitive request fields that must never appear in logs.
     */
    private const SENSITIVE_FIELDS = [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'api_key',
        'authorization',
        'access_token',
        'refresh_token',
        'mfa_code',
        'otp',
        'totp',
    ];

    /**
     * Render an exception into an HTTP response.
     */
    public function render($request, Throwable $e)
    {
        $this->logStructured($e, $request);

        // For Inertia requests, return a proper Inertia error response instead of
        // a raw HTML page (which causes the white popup modal in the browser).
        // Must be checked BEFORE wantsJson() since Inertia also sends Accept: application/json.
        if ($request->header('X-Inertia')) {
            if ($e instanceof ValidationException) {
                // Safely redirect back with validation errors instead of relying on parent::render()
                // which might cause infinite loops or crashes in some environments.
                return back()
                    ->withInput($request->except($this->dontFlash ?? []))
                    ->withErrors($e->errors(), $e->errorBag ?? 'default');
            }

            if ($e instanceof AuthenticationException) {
                return redirect()->route('login');
            }

            if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
                return back()->with('error', $e->getMessage() ?: 'You do not have permission to perform this action.');
            }

            if ($e instanceof InvalidSignatureException) {
                return back()->with('error', 'This link is invalid or has expired. Please request a new link.');
            }

            if ($e instanceof ThrottleRequestsException) {
                // Log brute-force / rate-limit hits as SECURITY events so the
                // DetectSuspiciousActivity command (and the Superadmin log view)
                // can surface repeated attempts against authentication endpoints.
                $this->logThrottleHit($request, $e);

                return back()->with('error', 'Too many requests. Please try again in a few minutes.');
            }

            return back()->with('error', 'Something went wrong. Please try again later.');
        }

        // If the request expects JSON (APIs, Axios, etc.), return standardized JSON errors.
        if ($request->wantsJson()) {
            if ($e instanceof ValidationException) {
                return response()->json([
                    'success'   => false,
                    'message'   => $e->getMessage(),
                    'errorCode' => 'VALIDATION_ERROR',
                    'errors'    => $e->errors(),
                ], 422, ['Content-Type' => 'application/json']);
            }

            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'success'   => false,
                    'message'   => 'You are not authenticated. Please log in.',
                    'errorCode' => 'UNAUTHENTICATED',
                ], 401, ['Content-Type' => 'application/json']);
            }

            if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
                return response()->json([
                    'success'   => false,
                    'message'   => 'You do not have permission to perform this action.',
                    'errorCode' => 'FORBIDDEN',
                ], 403, ['Content-Type' => 'application/json']);
            }

            if ($e instanceof InvalidSignatureException) {
                return response()->json([
                    'success'   => false,
                    'message'   => 'This link is invalid or has expired. Please request a new link.',
                    'errorCode' => 'INVALID_SIGNATURE',
                ], 403, ['Content-Type' => 'application/json']);
            }

            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return response()->json([
                    'success'   => false,
                    'message'   => 'The requested resource was not found.',
                    'errorCode' => 'NOT_FOUND',
                ], 404, ['Content-Type' => 'application/json']);
            }

            if ($e instanceof ThrottleRequestsException) {
                $this->logThrottleHit($request, $e);

                return response()->json([
                    'success'     => false,
                    'message'     => 'Too many attempts. Please wait before trying again.',
                    'errorCode'   => 'RATE_LIMITED',
                    'retry_after' => (int) $e->getHeaders()['Retry-After'] ?? 60,
                ], 429, $e->getHeaders());
            }

            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json([
                    'success'   => false,
                    'message'   => $e->getMessage() ?: 'An HTTP error occurred.',
                    'errorCode' => 'HTTP_' . $e->getStatusCode(),
                ], $e->getStatusCode(), ['Content-Type' => 'application/json']);
            }

            return response()->json([
                'success'   => false,
                'message'   => 'Something went wrong. Please try again later.',
                'errorCode' => 'INTERNAL_ERROR',
            ], 500, ['Content-Type' => 'application/json']);
        }

        // If it's a standard web request, let Laravel handle it normally 
        // (so it correctly redirects unauthenticated users back to the login page!).
        return null;
    }

    private static bool $isLogging = false;

    /**
     * Write a SECURITY audit log entry when a rate-limit (429) is hit.
     * Fires only on authentication-related routes to avoid flooding the log
     * with noise from high-traffic API throttles (e.g. external-api limits).
     * Uses a try/catch so an audit-log failure never masks the original 429.
     */
    private function logThrottleHit(Request $request, ThrottleRequestsException $e): void
    {
        // Only audit auth-related throttle hits; skip generic API rate limits
        $authPaths = ['login', 'logout', 'password', 'emergency-login', 'register', 'two-factor'];
        $isAuthPath = collect($authPaths)->contains(fn ($path) => str_contains($request->path(), $path));

        if (! $isAuthPath) {
            return;
        }

        try {
            /** @var AuditLogService $auditLogService */
            $auditLogService = app(AuditLogService::class);
            $user = null;
            try {
                $user = Auth::user();
            } catch (Throwable) {
                // Auth facade may not be available
            }

            $retryAfter = (int) ($e->getHeaders()['Retry-After'] ?? 60);
            $auditLogService->logActivity(
                AuditLog::ACTION_ATTEMPTED,
                'Authentication',
                "Rate-limited request on [{$request->method()}] /{$request->path()} from IP: {$request->ip()} (retry after {$retryAfter}s)",
                $user,
                AuditLog::CATEGORY_AUTHENTICATION,
            );
        } catch (Throwable $ex) {
            Log::warning('[Handler] Failed to audit throttle hit: ' . $ex->getMessage());
        }
    }

    /**
     * Write a structured log entry for the given exception and request.
     */
    private function logStructured(Throwable $e, Request $request): void
    {
        if (self::$isLogging) {
            return;
        }

        self::$isLogging = true;

        try {
            // Auth facade may not be available if the app container isn't fully booted
            // (e.g. during a ParseError), so we guard against that here.
            try {
                $userId = optional(Auth::user())->id;
            } catch (Throwable) {
                $userId = null;
            }

            Log::error('exception', [
                'message'      => $e->getMessage(),
                'exception'    => get_class($e),
                'trace'        => $e->getTraceAsString(),
                'timestamp'    => now()->utc()->toIso8601String(),
                'method'       => $request->method(),
                'endpoint'     => $request->path(),
                'user_id'      => $userId,
                'request_data' => $this->sanitize($request->all()),
            ]);
        } catch (Throwable) {
            // Suppress secondary exceptions during logging to prevent infinite loops
        } finally {
            self::$isLogging = false;
        }
    }

    /**
     * Recursively replace all SensitiveFields in the given array with "[REDACTED]".
     */
    private function sanitize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), self::SENSITIVE_FIELDS, true)) {
                $data[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $data[$key] = $this->sanitize($value);
            }
        }

        return $data;
    }
}
