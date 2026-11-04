<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\AiAnalyticsHistory;
use App\Helpers\DataMaskingHelper;
use Inertia\Inertia;

/**
 * Controller for managing Audit Logs.
 * Only accessible by Superadmin users.
 */
class AuditLogController extends Controller
{
    /**
     * Display a listing of the audit logs.
     *
     * @return \Inertia\Response
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'user_id' => ['nullable'], // changed from integer to nullable string support
            'date' => ['nullable', 'date'],
            'log_type' => ['nullable', 'in:' . implode(',', [
                AuditLog::TYPE_SYSTEM,
                AuditLog::TYPE_AUDIT,
                AuditLog::TYPE_SECURITY,
            ])],
            'search' => ['nullable', 'string'],
        ]);

        $baseQuery = AuditLog::query();
        
        // Apply all filters EXCEPT log_type for the counts
        $filtersForCounts = $filters;
        unset($filtersForCounts['log_type']);
        $this->applyFilters($baseQuery, $filtersForCounts);

        $typeCounts = (clone $baseQuery)
            ->selectRaw('log_type, count(*) as total')
            ->groupBy('log_type')
            ->pluck('total', 'log_type')
            ->toArray();

        $logCounts = [
            'SYSTEM' => $typeCounts[AuditLog::TYPE_SYSTEM] ?? 0,
            'AUDIT' => $typeCounts[AuditLog::TYPE_AUDIT] ?? 0,
            'SECURITY' => $typeCounts[AuditLog::TYPE_SECURITY] ?? 0,
        ];

        // Now apply log_type filter for the actual list
        $logsQuery = clone $baseQuery;
        if (!empty($filters['log_type'])) {
            $logsQuery->where('log_type', $filters['log_type']);
        }

        $logs = $logsQuery
            ->latestFirst()
            ->paginate(50)
            ->withQueryString();

        // Fetch real user names where available to populate the filter dropdown
        $userIds = AuditLog::query()
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        $usersById = User::whereIn('id', $userIds)
            ->get(['id', 'firstname', 'lastname', 'email'])
            ->keyBy(fn ($u) => (string) $u->id);

        $users = AuditLog::query()
            ->select('user_id as id', 'username as email')
            ->whereNotNull('user_id')
            ->groupBy('user_id', 'username')
            ->get()
            ->map(function ($log) use ($usersById) {
                $userModel = $usersById->get((string) $log->id);
                return [
                    'id' => $log->id,
                    'firstname' => $userModel?->firstname ?? 'User',
                    'lastname' => $userModel?->lastname ?? "#{$log->id}",
                    'email' => $log->email,
                ];
            });

        // Add a "System/API" option for logs without a user_id
        $hasSystemLogs = AuditLog::whereNull('user_id')->exists();
        if ($hasSystemLogs) {
            $users->prepend([
                'id' => 'system',
                'firstname' => 'System/API',
                'lastname' => '',
                'email' => 'system',
            ]);
        }

        $shouldMask = DataMaskingHelper::resolveForRequest($request, $request->user(), 'Audit Logs');
        if ($shouldMask) {
            $logs->through(function ($log) {
                if ($log->username && $log->username !== 'system') {
                    $log->username = DataMaskingHelper::maskEmail($log->username);
                }
                return $log;
            });

            $users->transform(function ($user) {
                if ($user['id'] !== 'system') {
                    if (!empty($user['firstname'])) {
                        $user['firstname'] = DataMaskingHelper::maskName($user['firstname']);
                    }
                    if (!empty($user['lastname']) && !str_starts_with($user['lastname'], '#')) {
                        $user['lastname'] = DataMaskingHelper::maskName($user['lastname']);
                    }
                    if (!empty($user['email'])) {
                        $user['email'] = DataMaskingHelper::maskEmail($user['email']);
                    }
                }
                return $user;
            });
        }

        return Inertia::render('SuperAdmin/Logs', [
            'logs' => $logs,
            'logCounts' => $logCounts,
            'users' => $users,
            'logTypes' => [
                AuditLog::TYPE_SYSTEM,
                AuditLog::TYPE_AUDIT,
                AuditLog::TYPE_SECURITY,
            ],
            'filters' => [
                'user_id' => $filters['user_id'] ?? null,
                'date' => $filters['date'] ?? null,
                'log_type' => $filters['log_type'] ?? null,
                'search' => $filters['search'] ?? null,
            ],
            // Summary metrics — aggregated in DB, never loaded into memory
            'metrics' => [
                'total'  => AuditLog::count(),
                'today'  => AuditLog::whereDate('created_at', now()->toDateString())->count(),
                'create' => AuditLog::where('action_type', AuditLog::ACTION_CREATE)->count(),
                'update' => AuditLog::where('action_type', AuditLog::ACTION_UPDATE)->count(),
                'delete' => AuditLog::where('action_type', AuditLog::ACTION_DELETE)->count(),
            ],
        ]);
    }

    /**
     * Cursor-based scroll endpoint for infinite-scroll in the Vue frontend.
     *
     * Returns the next batch of logs older than the given cursor (last visible log id),
     * applying the same filters as the index page. Uses cursor pagination (WHERE id < ?)
     * so it's efficient even on large tables — no OFFSET scanning.
     *
     * GET /admin/audit-logs/scroll?cursor=<last_id>&per_page=50&[filters]
     */
    public function scroll(Request $request): \Illuminate\Http\JsonResponse
    {
        $cursor  = (int) $request->query('cursor', 0);
        $perPage = min((int) $request->query('per_page', 50), 100); // hard cap at 100

        $filters = $request->validate([
            'user_id'  => ['nullable'],
            'date'     => ['nullable', 'date'],
            'log_type' => ['nullable', 'in:' . implode(',', [
                AuditLog::TYPE_SYSTEM,
                AuditLog::TYPE_AUDIT,
                AuditLog::TYPE_SECURITY,
            ])],
            'search'   => ['nullable', 'string'],
        ]);

        $query = AuditLog::query();

        // Cursor: fetch rows with id strictly less than the last-seen id
        if ($cursor > 0) {
            $query->where('id', '<', $cursor);
        }

        $this->applyFilters($query, $filters);

        $rows = $query->latestFirst()->limit($perPage)->get();

        return response()->json([
            'data'     => $rows,
            'has_more' => $rows->count() === $perPage,
            'next_cursor' => $rows->isNotEmpty() ? $rows->last()->id : null,
        ]);
    }

    /**
     * Polling endpoint to check for new logs
     */
    public function checkNew(Request $request)
    {
        $sinceId = (int) $request->query('since_id', 0);
        $filters = $request->validate([
            'user_id' => ['nullable'], // changed from integer
            'date' => ['nullable', 'date'],
            'log_type' => ['nullable', 'in:' . implode(',', [
                AuditLog::TYPE_SYSTEM,
                AuditLog::TYPE_AUDIT,
                AuditLog::TYPE_SECURITY,
            ])],
            'search' => ['nullable', 'string'],
        ]);

        $query = AuditLog::query()->where('id', '>', $sinceId);
        $this->applyFilters($query, $filters);

        $newLogIds = $query->pluck('id')->toArray();
        $total = AuditLog::count();

        return response()->json([
            'has_new' => count($newLogIds) > 0,
            'new_log_ids' => $newLogIds,
            'total' => $total,
        ]);
    }

    /**
     * Apply filters to the query.
     */
    private function applyFilters($query, array $filters): void
    {
        if (!empty($filters['user_id'])) {
            // Support filtering by 'system' for API/system logs
            if ($filters['user_id'] === 'system') {
                $query->whereNull('user_id');
            } else {
                $query->where('user_id', $filters['user_id']);
            }
        }

        if (!empty($filters['date'])) {
            $query->forDate($filters['date']);
        }

        if (!empty($filters['log_type'])) {
            $query->forType($filters['log_type']);
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('module_name', 'like', "%{$search}%")
                  ->orWhere('user_role', 'like', "%{$search}%");
            });
        }
    }

    /**
     * Analyze logs using DeepSeek AI.
     */
    public function analyze(Request $request)
    {
        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $startDate = $request->start_date;
        $endDate = $request->end_date;

        // Availability Fix: Restrict to 31 days max to prevent slow queries
        $start = \Carbon\Carbon::parse($startDate);
        $end = \Carbon\Carbon::parse($endDate);
        if ($start->diffInDays($end) > 31) {
            return response()->json(['summary' => 'Date range cannot exceed 31 days for system availability reasons.'], 422);
        }

        // Availability Fix: Aggregate queries instead of loading models into RAM
        $totalLogs = AuditLog::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->count();

        if ($totalLogs === 0) {
            return response()->json(['summary' => 'No logs found for the selected date range.']);
        }

        // Action Counts
        $actionCounts = AuditLog::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->selectRaw('action_type, count(*) as count')
            ->groupBy('action_type')
            ->pluck('count', 'action_type');

        // Type Counts
        $typeCounts = AuditLog::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->selectRaw('log_type, count(*) as count')
            ->groupBy('log_type')
            ->pluck('count', 'log_type');

        // Integrity & Confidentiality Fix: Limit to 10 logs to avoid token exhaustion and Prompt Injection limits
        $criticalLogs = AuditLog::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->where('log_type', 'SECURITY')
            ->take(10)
            ->pluck('description')
            ->toArray();

        // Confidentiality Fix: Aggressively strip PII before sending to the external DeepSeek API.
        //
        // What we strip:
        //   - Email addresses             → [REDACTED_EMAIL]
        //   - IPv4 and IPv6 addresses     → [REDACTED_IP]
        //   - Full names (Title Case runs)→ [REDACTED_NAME]
        //   - Reference/ID-like numbers   → [REDACTED_ID]
        //   - Structural injection chars  → removed
        //   - Usernames / "user X" phrases kept only as "a user" (no identifier)
        //
        // We also cap each description at 120 characters to limit token exposure
        // and drop any description that is still too close to a PII pattern after
        // redaction. What remains is purely behavioural context (action verbs,
        // module names, outcome words) — useful for the AI but not identifying.
        $sanitizedLogs = [];
        foreach ($criticalLogs as $desc) {
            // 1. Redact email addresses
            $desc = preg_replace('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/', '[REDACTED_EMAIL]', $desc);

            // 2. Redact IPv6 addresses (before IPv4 to avoid partial matches)
            $desc = preg_replace('/([0-9a-fA-F]{1,4}:){2,7}[0-9a-fA-F]{1,4}/', '[REDACTED_IP]', $desc);

            // 3. Redact IPv4 addresses
            $desc = preg_replace('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', '[REDACTED_IP]', $desc);

            // 4. Redact full names — two or more consecutive Title-Case words
            //    (e.g. "Juan Dela Cruz", "Maria Santos") that are NOT known system
            //    keywords. This catches names embedded by fullName() in log descriptions.
            $desc = preg_replace('/\b([A-Z][a-z]{1,30}\s){1,4}[A-Z][a-z]{1,30}\b/', '[REDACTED_NAME]', $desc);

            // 5. Redact standalone numeric IDs / reference numbers (≥4 digits)
            $desc = preg_replace('/\b\d{4,}\b/', '[REDACTED_ID]', $desc);

            // 6. Normalise "user <anything> logged" patterns so no identifier leaks
            $desc = preg_replace('/\buser\s+\S+\s+(logged|performed|accessed)/i', 'a user $1', $desc);

            // 7. Strip structural injection characters
            $desc = str_replace(['{', '}', '[', ']', '<', '>', '`', '"', "'"], '', $desc);

            // 8. Collapse excess whitespace left by redactions
            $desc = trim(preg_replace('/\s{2,}/', ' ', $desc));

            // 9. Cap at 150 characters — long enough for context, short enough to limit exposure
            if (strlen($desc) > 150) {
                $desc = substr($desc, 0, 147) . '...';
            }

            // 10. Drop the entry if it still contains an @ sign or looks like a raw
            //     email / credential after all redactions (belt-and-suspenders guard).
            if (str_contains($desc, '@') || preg_match('/\b[a-z0-9._%+\-]{3,}@/i', $desc)) {
                continue;
            }

            $sanitizedLogs[] = $desc;
        }

        // Module-level action breakdown — purely numeric, zero PII
        $moduleBreakdown = AuditLog::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->selectRaw('module_name, action_type, count(*) as count')
            ->groupBy('module_name', 'action_type')
            ->orderByDesc('count')
            ->limit(15)
            ->get()
            ->mapToGroups(fn ($row) => [$row->module_name => "{$row->action_type}: {$row->count}"])
            ->map(fn ($items) => $items->implode(', '));

        // Suspicious activity alerts written by DetectSuspiciousActivity command.
        // We query ACTION_ALERT entries and group them by module_name, which maps
        // directly to the detection rule that fired (e.g. "Authentication",
        // "Data Management", "Audit Access"). This is entirely numeric — no PII.
        $alertSummary = AuditLog::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->where('action_type', AuditLog::ACTION_ALERT)
            ->selectRaw('module_name, count(*) as total')
            ->groupBy('module_name')
            ->orderByDesc('total')
            ->get();

        // Break down alert descriptions into named rule categories by matching
        // the keyword the DetectSuspiciousActivity command embeds in each description.
        // This gives the AI human-readable rule names without sending raw text.
        $alertRuleBreakdown = AuditLog::whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->where('action_type', AuditLog::ACTION_ALERT)
            ->pluck('description')
            ->countBy(function (string $desc): string {
                if (str_contains($desc, 'Brute-force'))       return 'Brute-force login attempts';
                if (str_contains($desc, 'Multi-IP') || str_contains($desc, 'new IP')) return 'Multi-IP / concurrent session';
                if (str_contains($desc, 'Bulk-delete'))        return 'Bulk-delete spree';
                if (str_contains($desc, 'Off-hours'))          return 'Off-hours security activity';
                if (str_contains($desc, 'PII unmask') || str_contains($desc, 'unmask spike')) return 'PII unmask spike';
                return 'Other';
            });

        // Build the prompt from aggregated, PII-free data only.
        // IMPORTANT: No raw usernames, emails, names, IPs, or reference numbers
        // are sent to DeepSeek. All descriptions have been sanitized above.
        $prompt  = "You are an AI assistant for a system administrator. Summarize the following audit log statistics from {$startDate} to {$endDate}.\n";
        $prompt .= "Focus on patterns, volume anomalies, and security implications. Format the response in Markdown.\n";
        $prompt .= "IMPORTANT: Do NOT hallucinate. Only use the data strictly provided below.\n";
        $prompt .= "NOTE: All user identifiers, emails, IPs, and names have been redacted — do not speculate about them.\n\n";

        $prompt .= "## Summary\n";
        $prompt .= "- Total log entries: {$totalLogs}\n\n";

        $prompt .= "## Action Breakdown\n";
        foreach ($actionCounts as $action => $count) {
            $prompt .= "- " . ($action ?: 'UNKNOWN') . ": {$count}\n";
        }

        $prompt .= "\n## Log Type Breakdown\n";
        foreach ($typeCounts as $type => $count) {
            $prompt .= "- " . ($type ?: 'UNKNOWN') . ": {$count}\n";
        }

        if ($moduleBreakdown->isNotEmpty()) {
            $prompt .= "\n## Activity by Module\n";
            foreach ($moduleBreakdown as $module => $actions) {
                $prompt .= "- {$module}: {$actions}\n";
            }
        }

        if (! empty($sanitizedLogs)) {
            $prompt .= "\n## Sample Security Event Descriptions (PII redacted)\n";
            foreach ($sanitizedLogs as $desc) {
                $prompt .= "- {$desc}\n";
            }
        }

        // Suspicious activity alert section — added only when alerts exist in the period.
        // The alert entries were written by the automated DetectSuspiciousActivity command
        // and represent confirmed threshold breaches, not raw log noise.
        $totalAlerts = $alertSummary->sum('total');
        if ($totalAlerts > 0) {
            $prompt .= "\n## Automated Suspicious Activity Alerts\n";
            $prompt .= "The system's detection engine fired **{$totalAlerts}** alert(s) during this period.\n\n";

            if ($alertRuleBreakdown->isNotEmpty()) {
                $prompt .= "### Alerts by Detection Rule\n";
                foreach ($alertRuleBreakdown as $rule => $count) {
                    $prompt .= "- {$rule}: {$count}\n";
                }
            }

            if ($alertSummary->isNotEmpty()) {
                $prompt .= "\n### Alerts by Affected Module\n";
                foreach ($alertSummary as $row) {
                    $prompt .= "- {$row->module_name}: {$row->total}\n";
                }
            }

            $prompt .= "\nPlease highlight these alerts prominently in your summary and assess their combined security impact.\n";
        } else {
            $prompt .= "\n## Automated Suspicious Activity Alerts\n";
            $prompt .= "No automated alerts were triggered by the detection engine during this period.\n";
        }

        try {
            $apiKey = config('services.deepseek.key');
            if (empty($apiKey)) {
                return response()->json(['summary' => 'DeepSeek API Key is not configured in the environment.'], 500);
            }

            // --- Latency tracking: start timer just before the API call ---
            $callStart = microtime(true);

            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(60)->post('https://api.deepseek.com/chat/completions', [
                'model' => 'deepseek-chat',
                'messages' => [
                    ['role' => 'system', 'content' => 'You are an expert security analyst and auditor.'],
                    ['role' => 'user', 'content' => $prompt]
                ],
                'temperature' => 0.5,
                'max_tokens' => 1500,
            ]);

            // Capture wall-clock latency regardless of outcome
            $latencyMs = (int) round((microtime(true) - $callStart) * 1000);

            if ($response->successful()) {
                $result = $response->json();
                $summary = $result['choices'][0]['message']['content'] ?? 'Failed to generate summary.';

                // Save to history — including the measured latency
                $record = AiAnalyticsHistory::create([
                    'user_id'    => auth()->id(),
                    'start_date' => $startDate,
                    'end_date'   => $endDate,
                    'summary'    => $summary,
                    'latency_ms' => $latencyMs,
                ]);

                return response()->json([
                    'summary'    => $summary,
                    'history_id' => $record->id,
                    'latency_ms' => $latencyMs,
                ]);
            } else {
                \Illuminate\Support\Facades\Log::error('DeepSeek API Error: ' . $response->body());
                return response()->json(['summary' => 'Error communicating with AI service. Details: ' . $response->body()], 500);
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('DeepSeek Exception: ' . $e->getMessage());
            return response()->json(['summary' => 'An error occurred while analyzing logs. ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get AI Analytics History
     */
    public function getHistory()
    {
        $history = AiAnalyticsHistory::with('user:id,email,firstname,lastname')
            ->orderBy('created_at', 'desc')
            ->get();
            
        return response()->json(['history' => $history]);
    }

    /**
     * Delete AI Analytics History
     */
    public function deleteHistory($id)
    {
        $history = AiAnalyticsHistory::findOrFail($id);
        $history->delete();
        
        return response()->json(['success' => true]);
    }

    /**
     * Record thumbs-up / thumbs-down feedback for an AI analysis.
     * Called from the AuditLogAiModal after the summary is shown.
     */
    public function submitFeedback(Request $request, $id)
    {
        $request->validate([
            'feedback' => 'required|in:positive,negative',
        ]);

        $history = AiAnalyticsHistory::findOrFail($id);
        $history->update(['feedback' => $request->feedback]);

        return response()->json(['success' => true]);
    }

    /**
     * Return aggregated AI performance metrics for the SuperAdmin dashboard.
     *
     * Metrics returned:
     *   total_analyses   — total number of AI analyses ever run
     *   success_rate     — percentage where a summary was saved (all rows = success)
     *   avg_latency_ms   — average DeepSeek response time in ms
     *   min_latency_ms   — fastest recorded call
     *   max_latency_ms   — slowest recorded call
     *   positive_rate    — % of rated analyses that got a thumbs-up
     *   rated_count      — how many analyses have been rated (thumbs up or down)
     *   recent_latencies — last 10 latency values (ms) for a sparkline
     */
    public function getMetrics()
    {
        $total = AiAnalyticsHistory::count();

        $latencyStats = AiAnalyticsHistory::whereNotNull('latency_ms')
            ->selectRaw('AVG(latency_ms) as avg_ms, MIN(latency_ms) as min_ms, MAX(latency_ms) as max_ms')
            ->first();

        $feedbackCounts = AiAnalyticsHistory::whereNotNull('feedback')
            ->selectRaw('feedback, count(*) as cnt')
            ->groupBy('feedback')
            ->pluck('cnt', 'feedback');

        $positiveFeedback = $feedbackCounts['positive'] ?? 0;
        $negativeFeedback = $feedbackCounts['negative'] ?? 0;
        $ratedCount       = $positiveFeedback + $negativeFeedback;
        $positiveRate     = $ratedCount > 0 ? round(($positiveFeedback / $ratedCount) * 100) : null;

        $recentLatencies = AiAnalyticsHistory::whereNotNull('latency_ms')
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->pluck('latency_ms')
            ->reverse()
            ->values();

        return response()->json([
            'total_analyses'   => $total,
            'avg_latency_ms'   => $latencyStats->avg_ms ? (int) round($latencyStats->avg_ms) : null,
            'min_latency_ms'   => $latencyStats->min_ms,
            'max_latency_ms'   => $latencyStats->max_ms,
            'positive_rate'    => $positiveRate,
            'rated_count'      => $ratedCount,
            'recent_latencies' => $recentLatencies,
        ]);
    }
}
