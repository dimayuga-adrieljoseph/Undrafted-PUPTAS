<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use App\Models\SystemSetting;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            'flash' => [
                'error' => $request->session()->get('error'),
                'success' => $request->session()->get('success'),
                'status' => $request->session()->get('status'),
                'new_client' => $request->session()->get('new_client'),
            ],
            'auth' => [
                'user' => $request->user() ? [
                    'id'         => $request->user()->id,
                    'firstname'  => $request->user()->firstname,
                    'lastname'   => $request->user()->lastname,
                    'email'      => $request->user()->email,
                    'role_id'    => $request->user()->role_id,
                    // Intentionally excluding idp_user_id and tokens from frontend payload
                ] : null,
            ],
            // Strip server-only token fields before sending to frontend.
            // access_token and refresh_token are only needed server-side (cancelRegistration);
            // exposing them in the Inertia page payload would make them visible in DevTools.
            'pending_registration' => (function () use ($request) {
                $reg = $request->session()->get('pending_registration');
                if (!$reg) return null;
                return array_diff_key($reg, array_flip(['access_token', 'refresh_token']));
            })(),
            'test_passer_data' => function () use ($request) {
                $pendingReg = $request->session()->get('pending_registration');
                if ($pendingReg && !empty($pendingReg['email'])) {
                    $passer = \App\Models\TestPasser::where('email', $pendingReg['email'])
                        ->first([
                            'reference_number',
                            'first_name',
                            'surname',
                            'middle_name',
                            'email',
                            'shs_school',
                            'passer_status_id',
                        ]);
                    return $passer;
                }
                return null;
            },
            // Expose only a boolean — the actual env name ('staging', 'local') doesn't need to leave the server.
            'isDevMode' => in_array(config('app.env'), ['local', 'staging']),
            'privacy_consent' => [
                'required' => $request->user() ? !$request->user()->privacy_consent : false,
            ],
            'system_settings' => [
                'qualified_programs_enabled' => Cache::remember('setting_qualified_programs_view', 300, function () {
                    return SystemSetting::where('key', 'enable_qualified_programs_view')->value('value') !== '0';
                }),
            ],
            'cutoff' => function () use ($request) {
                $service = app(\App\Services\CutoffSettingsService::class);
                $isPassed = $service->isCutoffPassed();
                $hasOverride = false;

                $email = null;
                
                // Prioritize the IDP bypass email if it's provided in the URL,
                // otherwise an admin testing this in the same browser will have their admin email used!
                if ($request->has('email') && (in_array(strtolower(config('app.env')), ['local', 'staging']) && ($request->has('local') || $request->session()->get('local_bypass')))) {
                    $email = $request->query('email');
                } elseif ($user = $request->user()) {
                    $email = $user->email;
                } elseif ($pendingReg = $request->session()->get('pending_registration')) {
                    $email = $pendingReg['email'] ?? null;
                }

                if ($email) {
                    $testPasser = \App\Models\TestPasser::where('email', $email)->first();
                    
                    $scoreOverride = $testPasser && $service->isScoreAllowed((float) $testPasser->pupcet_total_score);
                    $emailOverride = $service->isEmailAllowed($email);
                    
                    if ($scoreOverride || $emailOverride) {
                        $hasOverride = true;
                        $isPassed = false; // Override cutoff for this specific applicant if it was passed
                    }
                }

                return [
                    'is_passed' => $isPassed,
                    'display' => $hasOverride ? null : $service->formatForDisplay(),
                    'has_override' => $hasOverride,
                ];
            },
            // Public Reverb connection config — app-secret is intentionally excluded.
            'reverb' => [
                'key'    => config('broadcasting.connections.reverb.key'),
                'host'   => config('broadcasting.connections.reverb.options.host'),
                'port'   => config('broadcasting.connections.reverb.options.port'),
                'scheme' => config('broadcasting.connections.reverb.options.scheme'),
            ],
        ]);
    }
}
