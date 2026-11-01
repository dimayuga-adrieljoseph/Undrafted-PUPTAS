<?php

namespace App\Services;

use App\Helpers\DataMaskingHelper;
use App\Models\AuditLog;
use App\Repositories\Contracts\AuditLogRepositoryInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;

/**
 * AuditLogService
 *
 * Centralised, reusable service for writing audit trail entries.
 * Use this class from controllers, listeners, or any service layer —
 * never write to audit_logs directly outside this class.
 */
class AuditLogService
{
    public function __construct(
        protected AuditLogRepositoryInterface $auditLogRepository,
    ) {}

    // ─── Role name map (mirrors UserService::getRoleDefinitions) ────

    private const ROLE_NAMES = [
        1 => 'Applicant',
        2 => 'Admin',
        3 => 'Document Evaluator',
        4 => 'Interviewer',
        5 => 'Medical',
        6 => 'Registrar',
        7 => 'Superadmin',
        8 => 'Grade Evaluator',
    ];

    // ─── Public helpers ─────────────────────────────────────────────

    /**
     * Record a LOGIN event for the given user.
     * Deduplicates within a 10-second window to handle Fortify firing
     * the Login event twice in a single request.
     */
    public function logLogin(Authenticatable $user): AuditLog
    {
        $id = $user->id ?? $user->idp_user_id;
        $isNumericId = is_numeric($id);

        $existing = $this->auditLogRepository->findRecentSecurityEvent(
            AuditLog::ACTION_LOGIN,
            $isNumericId ? (string) $id : null,
            $isNumericId ? null : ($user->email ?? 'system'),
        );

        if ($existing) {
            return $existing;
        }

        $loginEntry = $this->write([
            'user'         => $user,
            'log_type'     => AuditLog::TYPE_SECURITY,
            'action_type'  => AuditLog::ACTION_LOGIN,
            'log_category' => AuditLog::CATEGORY_AUTHENTICATION,
            'module_name'  => 'Authentication',
            'description'  => "User {$this->fullName($user)} logged in.",
            'login_time'   => now(),
        ]);

        // ── Multi-IP concurrent session detection ───────────────────────────
        // After writing the login entry, check whether this same user has
        // logged in from a *different* IP within the last 60 minutes.
        // A different-IP login that close together is a strong session-hijacking
        // / credential-sharing signal and warrants a SECURITY ALERT entry.
        $this->detectMultiIpLogin($user);

        return $loginEntry;
    }

    /**
     * Detect logins from a different IP within the last 60 minutes and write
     * a SECURITY ALERT entry if one is found.
     *
     * @param  \Illuminate\Contracts\Auth\Authenticatable  $user
     */
    private function detectMultiIpLogin(Authenticatable $user): void
    {
        try {
            $currentIp = request()?->ip();
            if (! $currentIp) {
                return;
            }

            $id          = $user->id ?? $user->idp_user_id;
            $isNumericId = is_numeric($id);

            $query = AuditLog::where('action_type', AuditLog::ACTION_LOGIN)
                ->where('created_at', '>=', now()->subHour())
                ->where('ip_address', '!=', $currentIp);

            if ($isNumericId) {
                $query->where('user_id', $id);
            } else {
                $query->where('username', $user->email ?? '');
            }

            if (! $query->exists()) {
                return;
            }

            // A prior login exists from a different IP within the last hour.
            $this->write([
                'user'         => $user,
                'log_type'     => AuditLog::TYPE_SECURITY,
                'action_type'  => AuditLog::ACTION_ALERT,
                'log_category' => AuditLog::CATEGORY_AUTHENTICATION,
                'module_name'  => 'Authentication',
                'description'  => "ALERT: {$this->fullName($user)} logged in from a new IP ({$currentIp}) within 1 hour of a login from a different IP. Possible session hijacking or credential sharing.",
            ]);
        } catch (\Throwable $e) {
            logger()->warning('[AuditLogService] Multi-IP detection failed: ' . $e->getMessage());
        }
    }

    /**
     * Record a LOGOUT event for the given user.
     * Stamps logout_time on the most-recent open LOGIN session (keeps action_type=LOGIN)
     * and also writes a discrete LOGOUT row for chronological clarity.
     */
    public function logLogout(Authenticatable $user): void
    {
        $id = $user->id ?? $user->idp_user_id;
        $isNumericId = is_numeric($id);

        if ($this->auditLogRepository->findRecentSecurityEvent(
            AuditLog::ACTION_LOGOUT,
            $isNumericId ? (string) $id : null,
            $isNumericId ? null : ($user->email ?? 'system'),
        )) {
            return;
        }

        $openLogin = $this->auditLogRepository->findOpenLogin(
            $isNumericId ? (string) $id : null,
            $isNumericId ? null : ($user->email ?? 'system'),
        );

        if ($openLogin) {
            $openLogin->update(['logout_time' => now()]);
        }

        // Write a discrete LOGOUT row
        $this->write([
            'user'         => $user,
            'log_type'     => AuditLog::TYPE_SECURITY,
            'action_type'  => AuditLog::ACTION_LOGOUT,
            'log_category' => AuditLog::CATEGORY_AUTHENTICATION,
            'module_name'  => 'Authentication',
            'description'  => "User {$this->fullName($user)} logged out.",
            'logout_time'  => now(),
        ]);
    }

    /**
     * Log a generic CRUD activity.
     *
     * @param string      $actionType   AuditLog::ACTION_CREATE | UPDATE | DELETE
     * @param string      $moduleName   e.g. 'Users', 'Programs'
     * @param string      $description  Human-readable description
     * @param Authenticatable|null   $actor        The acting user (falls back to Auth::user())
     * @param string|null $logCategory  AuditLog::CATEGORY_* constant
     */
    public function logActivity(
        string $actionType,
        string $moduleName,
        string $description,
        ?Authenticatable $actor = null,
        ?string $logCategory = null,
        ?array $oldValues = null,
        ?array $newValues = null
    ): AuditLog {
        $actor = $actor ?? Auth::user();
        $actorId = $actor ? ($actor->id ?? $actor->idp_user_id) : 'null';

        if ($oldValues !== null && $newValues !== null && strtoupper($actionType) === AuditLog::ACTION_UPDATE) {
            $changes = [];
            foreach ($newValues as $key => $newValue) {
                if (in_array($key, ['updated_at', 'created_at', 'id'])) {
                    continue;
                }
                
                $oldValue = $oldValues[$key] ?? null;
                if ($oldValue !== $newValue) {
                    $oldStr = is_array($oldValue) ? json_encode($oldValue) : (string)$oldValue;
                    $newStr = is_array($newValue) ? json_encode($newValue) : (string)$newValue;
                    $changes[] = "{$key}: '{$oldStr}' -> '{$newStr}'";
                }
            }
            if (!empty($changes)) {
                $description .= " [Changes: " . implode(', ', $changes) . "]";
            }
        }

        logger()->info('[AuditLog] ' . strtoupper($actionType) . ' | ' . $moduleName . ' | user=' . $actorId . ' | ' . $description);

        return $this->write([
            'user'         => $actor,
            'action_type'  => strtoupper($actionType),
            'log_category' => $logCategory ?? AuditLog::CATEGORY_SYSTEM_OPERATION,
            'log_type'     => $this->resolveLogType($actionType, $logCategory, $moduleName),
            'module_name'  => $moduleName,
            'description'  => $description,
            'old_values'   => $oldValues,
            'new_values'   => $newValues,
        ]);
    }

    /**
     * Log an activity synchronously within the current database transaction.
     * Used specifically where audit trail writes must be atomic with the database transaction.
     * Unlike logActivity(), this writes immediately via the repository and DOES NOT
     * swallow exceptions, allowing callers (like DB transactions) to catch errors and roll back.
     *
     * @throws \Throwable
     */
    public function logActivitySync(
        string $actionType,
        string $moduleName,
        string $description,
        ?Authenticatable $actor = null,
        ?string $logCategory = null,
        ?array $oldValues = null,
        ?array $newValues = null
    ): AuditLog {
        $actor = $actor ?? Auth::user();
        $actorId = $actor ? ($actor->id ?? $actor->idp_user_id) : 'null';

        if ($oldValues !== null && $newValues !== null && strtoupper($actionType) === AuditLog::ACTION_UPDATE) {
            $changes = [];
            foreach ($newValues as $key => $newValue) {
                if (in_array($key, ['updated_at', 'created_at', 'id'])) {
                    continue;
                }
                
                $oldValue = $oldValues[$key] ?? null;
                if ($oldValue !== $newValue) {
                    $oldStr = is_array($oldValue) ? json_encode($oldValue) : (string)$oldValue;
                    $newStr = is_array($newValue) ? json_encode($newValue) : (string)$newValue;
                    $changes[] = "{$key}: '{$oldStr}' -> '{$newStr}'";
                }
            }
            if (!empty($changes)) {
                $description .= " [Changes: " . implode(', ', $changes) . "]";
            }
        }

        logger()->info('[AuditLogSync] ' . strtoupper($actionType) . ' | ' . $moduleName . ' | user=' . $actorId . ' | ' . $description);

        $request = request();
        $sessionId = null;
        if ($request && method_exists($request, 'hasSession') && $request->hasSession()) {
            $sessionId = $request->session()->getId();
        }

        $id = $actor ? ($actor->id ?? $actor->idp_user_id) : null;
        $isNumericId = $id !== null && is_numeric($id);

        $logData = [
            'user_id'      => $isNumericId ? $id : null,
            'username'     => $actor?->email ?? 'system',
            'user_role'    => $this->resolveRole($actor),
            'log_type'     => $this->resolveLogType(
                (string) $actionType,
                $logCategory,
                (string) $moduleName
            ),
            'log_category' => $logCategory ?? AuditLog::CATEGORY_SYSTEM_OPERATION,
            'action_type'  => strtoupper($actionType),
            'module_name'  => $moduleName,
            'description'  => $description,
            'login_time'   => null,
            'logout_time'  => null,
            'ip_address'   => $request?->ip(),
            'user_agent'   => $this->truncate((string) ($request?->userAgent() ?? ''), 512),
            'request_url'  => $this->truncate((string) ($request?->url() ?? ''), 512),
            'session_id'   => $sessionId,
            'old_values'   => $oldValues,
            'new_values'   => $newValues,
        ];

        return $this->auditLogRepository->create($logData);
    }

    /**
     * Log a course change operation.
     * Records both successful and denied course change attempts for audit trail.
     *
     * @param Authenticatable $user          The user performing the course change
     * @param \App\Models\Application $application   The application being modified
     * @param int             $oldProgramId  The previous program ID
     * @param int             $newProgramId  The new program ID
     * @param bool            $success       Whether the operation succeeded
     * @param string|null     $reason        Reason for denial (if applicable)
     * @return AuditLog
     */
    public function logCourseChange(
        Authenticatable $user,
        \App\Models\Application $application,
        int $oldProgramId,
        int $newProgramId,
        bool $success,
        ?string $reason = null
    ): AuditLog {
        $userId = $application->user_id;
        
        if ($success) {
            $description = "Changed course for applicant {$userId} from program {$oldProgramId} to {$newProgramId}";
        } else {
            $description = "Denied course change: {$reason}";
        }

        return $this->write([
            'user'         => $user,
            'action_type'  => AuditLog::ACTION_UPDATE,
            'log_category' => AuditLog::CATEGORY_ADMISSION_DATA,
            'log_type'     => AuditLog::TYPE_AUDIT,
            'module_name'  => 'Applications',
            'description'  => $description,
        ]);
    }

    /**
     * Log a public admission status check attempt.
     * Records both successful matches and failed attempts for security monitoring.
     * Hashes sensitive personal information to protect privacy.
     *
     * @param string $referenceNumber  The reference number used in the check
     * @param string $firstName        The first name used (will be hashed)
     * @param string $lastName         The last name used (will be hashed)
     * @param bool   $matched          Whether a record was found
     * @param string|null $ipAddress   The IP address of the requester
     * @return AuditLog
     */
    public function logStatusCheck(
        string $referenceNumber,
        string $firstName,
        string $lastName,
        bool $matched,
        ?string $ipAddress = null
    ): AuditLog {
        $outcome = $matched ? 'matched' : 'not_matched';
        
        // Hash names for privacy (following existing pattern in controller)
        $firstNameHash = hash('sha256', strtolower(trim($firstName)));
        $lastNameHash = hash('sha256', strtolower(trim($lastName)));
        
        $maskedRef = DataMaskingHelper::maskReferenceForLog($referenceNumber);

        $description = sprintf(
            "Public status check: Reference=%s, Outcome=%s (IP: %s)",
            $maskedRef,
            $outcome,
            $ipAddress ?? 'unknown'
        );

        return $this->write([
            'user'         => null, // Public endpoint, no authenticated user
            'action_type'  => 'READ',
            'log_category' => AuditLog::CATEGORY_ADMISSION_DATA,
            'log_type'     => AuditLog::TYPE_SYSTEM,
            'module_name'  => 'Public Status Checker',
            'description'  => $description,
        ]);
    }

    // ─── Internal ───────────────────────────────────────────────────

    /**
     * Write a single audit log entry.
     * Swallows exceptions so logging never breaks the main flow.
     *
     * @param array{user: Authenticatable|null, action_type: string, module_name: string, description: string, login_time?: \Carbon\Carbon|null, logout_time?: \Carbon\Carbon|null} $data
     */
    private function write(array $data): AuditLog
    {
        try {
            $user = $data['user'] ?? null;
            $request = request();
            $sessionId = null;

            if ($request && method_exists($request, 'hasSession') && $request->hasSession()) {
                $sessionId = $request->session()->getId();
            }

            $id = $user ? ($user->id ?? $user->idp_user_id) : null;
            $isNumericId = $id !== null && is_numeric($id);

            $logData = [
                'user_id'      => $isNumericId ? $id : null,
                'username'     => $user?->email ?? 'system',
                'user_role'    => $this->resolveRole($user),
                'log_type'     => $data['log_type'] ?? $this->resolveLogType(
                    (string) ($data['action_type'] ?? ''),
                    $data['log_category'] ?? null,
                    (string) ($data['module_name'] ?? '')
                ),
                'log_category' => $data['log_category'] ?? null,
                'action_type'  => $data['action_type'],
                'module_name'  => $data['module_name'],
                'description'  => $data['description'],
                'login_time'   => $data['login_time'] ?? null,
                'logout_time'  => $data['logout_time'] ?? null,
                'ip_address'   => $request?->ip(),
                'user_agent'   => $this->truncate((string) ($request?->userAgent() ?? ''), 512),
                // Avoid storing sensitive query parameters (tokens/codes) in audit rows.
                'request_url'  => $this->truncate((string) ($request?->url() ?? ''), 512),
                'session_id'   => $sessionId,
                'old_values'   => $data['old_values'] ?? null,
                'new_values'   => $data['new_values'] ?? null,
            ];

            if (in_array($data['action_type'], [AuditLog::ACTION_LOGIN, AuditLog::ACTION_LOGOUT], true)) {
                return $this->auditLogRepository->create($logData);
            }

            \App\Jobs\ProcessAuditLog::dispatch($logData)->afterCommit();

            // Return unsaved model for backward compatibility with existing signatures
            return new AuditLog($logData);
        } catch (\Throwable $e) {
            logger()->error('[AuditLogService] Failed to write log', [
                'action_type' => $data['action_type'] ?? null,
                'module_name' => $data['module_name'] ?? null,
                'error'       => $e->getMessage(),
            ]);

            // Return an unsaved (empty) model so callers never break
            return new AuditLog();
        }
    }

    private function resolveRole(?Authenticatable $user): string
    {
        if (!$user) {
            return 'System';
        }

        return self::ROLE_NAMES[$user->role_id ?? 1] ?? "Role #" . ($user->role_id ?? 1);
    }

    private function fullName(Authenticatable $user): string
    {
        if (isset($user->name) && current(explode(' ', $user->name))) {
            return $user->name;
        }
        return trim(($user->firstname ?? '') . " " . ($user->lastname ?? '')) ?: ($user->email ?? 'Unknown User');
    }

    private function resolveLogType(string $actionType, ?string $logCategory, string $moduleName): string
    {
        $action = strtoupper($actionType);
        $category = strtoupper((string) $logCategory);
        $module = strtoupper($moduleName);

        if (in_array($action, [AuditLog::ACTION_LOGIN, AuditLog::ACTION_LOGOUT, AuditLog::ACTION_ALERT], true)
            || $category === AuditLog::CATEGORY_AUTHENTICATION
            || $module === 'AUTHENTICATION') {
            return AuditLog::TYPE_SECURITY;
        }

        if ($category === AuditLog::CATEGORY_SYSTEM_OPERATION || $category === 'SYSTEM_OPERATION'
            || $category === AuditLog::CATEGORY_SYSTEM_CHANGE || $category === 'SYSTEM_CHANGE') {
            return AuditLog::TYPE_SYSTEM;
        }

        return AuditLog::TYPE_AUDIT;
    }

    private function truncate(string $value, int $maxLength): string
    {
        if ($value === '' || strlen($value) <= $maxLength) {
            return $value;
        }

        return substr($value, 0, $maxLength);
    }
}

