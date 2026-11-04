<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * DetectSuspiciousActivity
 *
 * Scheduled command that scans the audit_logs table for behavioural patterns
 * that indicate abuse, account compromise, or policy violations. When a
 * threshold is crossed it writes a TYPE_SECURITY / ACTION_ALERT entry so the
 * existing Superadmin Logs view surfaces the alert without any extra UI work.
 *
 * Run manually:  php artisan audit:detect-suspicious
 * Scheduled:     every 15 minutes via bootstrap/app.php
 *
 * Detection rules implemented
 * ──────────────────────────────────────────────────────────────────────────
 * 1. Brute-force / repeated ATTEMPTED auth events per IP      (last 10 min)
 * 2. Bulk-delete spree — single user, many DELETEs            (last 60 min)
 * 3. Off-hours SECURITY activity (midnight–06:00 local time)  (last 24 h)
 * 4. PII unmask spike — high AUDIT_ACCESS volume per user     (today)
 */
class DetectSuspiciousActivity extends Command
{
    protected $signature = 'audit:detect-suspicious
                            {--dry-run : Report findings without writing alert entries}
                            {--verbose-output : Print each alert to the console}';

    protected $description = 'Scan audit logs for suspicious activity patterns and write SECURITY ALERT entries';

    // ── Thresholds (tunable) ─────────────────────────────────────────────────

    /** Number of ATTEMPTED auth events from one IP in 10 min that triggers an alert */
    private const BRUTE_FORCE_THRESHOLD = 5;

    /** Number of DELETE events from one user in 60 min that triggers an alert */
    private const BULK_DELETE_THRESHOLD = 10;

    /** Number of AUDIT_ACCESS events from one user today that triggers an alert */
    private const PII_UNMASK_THRESHOLD = 20;

    /** Hour (0–23, inclusive) that marks the start of the "off-hours" window */
    private const OFF_HOURS_START = 0;

    /** Hour (0–23, exclusive) that marks the end of the "off-hours" window */
    private const OFF_HOURS_END = 6;

    /** Minimum number of SECURITY events in the off-hours window to fire an alert */
    private const OFF_HOURS_SECURITY_THRESHOLD = 3;

    // ────────────────────────────────────────────────────────────────────────

    private bool $dryRun = false;
    private int $alertsWritten = 0;

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');

        if ($this->dryRun) {
            $this->line('🔍 Dry-run mode — no alert entries will be written.');
        }

        $this->checkBruteForce();
        $this->checkBulkDeletes();
        $this->checkOffHoursActivity();
        $this->checkPiiUnmaskSpike();

        $label = $this->dryRun ? 'potential alerts found' : 'alert entries written';
        $this->line("audit:detect-suspicious complete — {$this->alertsWritten} {$label}.");

        return Command::SUCCESS;
    }

    // ── Detection rules ──────────────────────────────────────────────────────

    /**
     * Rule 1 — Brute-force detection
     *
     * Fire when the same IP address has >= BRUTE_FORCE_THRESHOLD "ATTEMPTED"
     * entries (rate-limited login hits) in the last 10 minutes.
     */
    private function checkBruteForce(): void
    {
        $window = now()->subMinutes(10);

        $suspiciousIps = AuditLog::select('ip_address', DB::raw('count(*) as total'))
            ->where('action_type', AuditLog::ACTION_ATTEMPTED)
            ->where('log_category', AuditLog::CATEGORY_AUTHENTICATION)
            ->where('created_at', '>=', $window)
            ->whereNotNull('ip_address')
            ->groupBy('ip_address')
            ->having('total', '>=', self::BRUTE_FORCE_THRESHOLD)
            ->get();

        foreach ($suspiciousIps as $row) {
            // Avoid duplicate alerts: skip if we already wrote one for this IP in the last 15 min
            if ($this->alertAlreadyExists('from IP ' . $row->ip_address, 15)) {
                continue;
            }

            $description = sprintf(
                'ALERT: Brute-force detected — %d rate-limited login attempts from IP %s in the last 10 minutes.',
                $row->total,
                $row->ip_address,
            );

            $this->fireAlert($description, 'Authentication', $row->ip_address);
        }
    }

    /**
     * Rule 2 — Bulk delete spree
     *
     * Fire when a single authenticated user performs >= BULK_DELETE_THRESHOLD
     * DELETE actions in any rolling 60-minute window.
     */
    private function checkBulkDeletes(): void
    {
        $window = now()->subHour();

        $deleters = AuditLog::select('user_id', 'username', DB::raw('count(*) as total'))
            ->where('action_type', AuditLog::ACTION_DELETE)
            ->where('created_at', '>=', $window)
            ->whereNotNull('user_id')
            ->groupBy('user_id', 'username')
            ->having('total', '>=', self::BULK_DELETE_THRESHOLD)
            ->get();

        foreach ($deleters as $row) {
            $dedupeKey = '(ID: ' . $row->user_id . ')';
            if ($this->alertAlreadyExists($dedupeKey . ' performed', 60)) {
                continue;
            }

            $description = sprintf(
                'ALERT: Bulk-delete activity — user %s (ID: %s) performed %d DELETE actions in the last 60 minutes.',
                $row->username ?? 'unknown',
                $row->user_id,
                $row->total,
            );

            $this->fireAlert($description, 'Data Management', null, (int) $row->user_id, $row->username);
        }
    }

    /**
     * Rule 3 — Off-hours SECURITY activity
     *
     * Fire when >= OFF_HOURS_SECURITY_THRESHOLD SECURITY-type events were
     * recorded between OFF_HOURS_START and OFF_HOURS_END (local server time)
     * in the last 24 hours. This catches night-time logins and unusual access.
     *
     * Uses DB-side HOUR() so the query is efficient on large tables.
     */
    private function checkOffHoursActivity(): void
    {
        $window = now()->subDay();
        $start  = self::OFF_HOURS_START;
        $end    = self::OFF_HOURS_END;

        $count = AuditLog::where('log_type', AuditLog::TYPE_SECURITY)
            ->where('created_at', '>=', $window)
            ->where('action_type', '!=', AuditLog::ACTION_ALERT) // Don't trigger on our own alerts
            ->whereRaw("HOUR(created_at) >= ? AND HOUR(created_at) < ?", [$start, $end])
            ->count();

        if ($count < self::OFF_HOURS_SECURITY_THRESHOLD) {
            return;
        }

        // Dedup: only one off-hours alert per 4-hour block
        if ($this->alertAlreadyExists('Off-hours security activity', 240)) {
            return;
        }

        $description = sprintf(
            'ALERT: Off-hours security activity — %d SECURITY events detected between %02d:00 and %02d:00 in the last 24 hours. Possible unauthorised access.',
            $count,
            $start,
            $end,
        );

        $this->fireAlert($description, 'Authentication');
    }

    /**
     * Rule 4 — PII unmask spike
     *
     * Fire when a single user has >= PII_UNMASK_THRESHOLD AUDIT_ACCESS log
     * entries today. High unmask volume may indicate credential misuse or
     * an insider threat collecting personal data.
     */
    private function checkPiiUnmaskSpike(): void
    {
        $offenders = AuditLog::select('user_id', 'username', DB::raw('count(*) as total'))
            ->where('log_category', AuditLog::CATEGORY_AUDIT_ACCESS)
            ->whereDate('created_at', today())
            ->whereNotNull('user_id')
            ->groupBy('user_id', 'username')
            ->having('total', '>=', self::PII_UNMASK_THRESHOLD)
            ->get();

        foreach ($offenders as $row) {
            // Dedup once per day per user: look for an existing alert with this user's ID
            if ($this->alertAlreadyExists('(ID: ' . $row->user_id . ') accessed', 1440)) {
                continue;
            }

            $description = sprintf(
                'ALERT: PII unmask spike — user %s (ID: %s) accessed %d protected records today (threshold: %d). Possible data harvesting.',
                $row->username ?? 'unknown',
                $row->user_id,
                $row->total,
                self::PII_UNMASK_THRESHOLD,
            );

            $this->fireAlert($description, 'Audit Access', null, (int) $row->user_id, $row->username);
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Write a TYPE_SECURITY / ACTION_ALERT audit log entry.
     * Silently skips the write when --dry-run is set, but still increments
     * the counter so the summary line reflects what *would* have been written.
     *
     * @param  string       $description  Human-readable alert message
     * @param  string       $moduleName   Affected module
     * @param  string|null  $ip           Source IP (optional)
     * @param  int|null     $userId       Offending user ID (optional)
     * @param  string|null  $username     Offending username/email (optional)
     */
    private function fireAlert(
        string $description,
        string $moduleName,
        ?string $ip = null,
        ?int $userId = null,
        ?string $username = null,
    ): void {
        $this->alertsWritten++;

        if ($this->option('verbose-output') || $this->dryRun) {
            $this->warn("[ALERT] {$description}");
        }

        if ($this->dryRun) {
            return;
        }

        try {
            AuditLog::create([
                'user_id'      => $userId,
                'username'     => $username ?? 'system',
                'user_role'    => $userId ? null : 'System',
                'log_type'     => AuditLog::TYPE_SECURITY,
                'log_category' => AuditLog::CATEGORY_AUTHENTICATION,
                'action_type'  => AuditLog::ACTION_ALERT,
                'module_name'  => $moduleName,
                'description'  => $description,
                'ip_address'   => $ip,
                'user_agent'   => null,
                'request_url'  => null,
                'session_id'   => null,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[DetectSuspiciousActivity] Failed to write alert: ' . $e->getMessage());
        }
    }

    /**
     * Return true if an ALERT entry with a description matching the given
     * $marker string already exists within the last $withinMinutes minutes.
     * This prevents the same alert from being written on every 15-min run.
     *
     * For IP-based alerts   → pass the IP as the marker.
     * For user-based alerts → pass "user_<id>" as the marker.
     * For system alerts     → pass a stable keyword like "off_hours_security".
     */
    private function alertAlreadyExists(string $marker, int $withinMinutes): bool
    {
        return AuditLog::where('action_type', AuditLog::ACTION_ALERT)
            ->where('created_at', '>=', now()->subMinutes($withinMinutes))
            ->where('description', 'like', '%' . $marker . '%')
            ->exists();
    }
}
