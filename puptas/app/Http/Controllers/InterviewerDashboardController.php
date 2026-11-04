<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\Log;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use App\Models\ApplicationProcess;
use App\Models\Program;
use App\Models\Grade;
use Illuminate\Support\Facades\DB;
use App\Helpers\FileMapper;
use App\Helpers\DataMaskingHelper;
use App\Http\Traits\ManagesApplicationFiles;
use App\Services\ApplicationService;
use App\Services\ApplicationProcessService;
use App\Services\AuditLogService;
use App\Services\DashboardService;
use App\Services\UserService;
use App\Enums\RoleId;
use App\Events\ProgramSlotsUpdated;

class InterviewerDashboardController extends Controller
{
    use ManagesApplicationFiles, AuthorizesRequests;

    protected ApplicationService $applicationService;
    protected ApplicationProcessService $processService;
    protected DashboardService $dashboardService;
    protected UserService $userService;
    protected AuditLogService $auditLogService;
    protected \App\Services\LogbookService $logbookService;

    public function __construct(
        ApplicationService $applicationService,
        ApplicationProcessService $processService,
        DashboardService $dashboardService,
        UserService $userService,
        AuditLogService $auditLogService,
        \App\Services\LogbookService $logbookService
    ) {
        $this->applicationService = $applicationService;
        $this->processService = $processService;
        $this->dashboardService = $dashboardService;
        $this->userService = $userService;
        $this->auditLogService = $auditLogService;
        $this->logbookService = $logbookService;
    }

    public function index(Request $request)
    {
        $user = Auth::user();

        if (!$this->dashboardService->verifyRoleAccess($user, [RoleId::Admin->value, RoleId::Interviewer->value, RoleId::SuperAdmin->value])) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $shouldMask = DataMaskingHelper::resolveForRequest($request, $user, 'Interviewer Queue');
        $dashboardData = $this->dashboardService->getInterviewerDashboardData($shouldMask);

        // Get interviewer's assigned programs
        if (in_array($user->role_id, [RoleId::Admin->value, RoleId::SuperAdmin->value])) {
            $assignedPrograms = Program::get(['id', 'code', 'name', 'slots']);
        } else {
            $assignedPrograms = $user->programs()->get(['id', 'code', 'name', 'slots']);
        }

        return Inertia::render('Dashboard/Interviewer', [
            'user' => $user ? $user->only(['id', 'firstname', 'lastname', 'email', 'role_id']) : null,
            'pendingUsers' => $dashboardData['pendingUsers'],
            'summary' => $dashboardData['summary'],
            'chartData' => $dashboardData['chartData'],
            'filters' => $dashboardData['chartData']['filters'],
            'assignedPrograms' => $assignedPrograms,
        ]);
    }

    protected function getCurrentStage(): string
    {
        return 'interviewer';
    }

    protected function getRoleId(): array
    {
        return [RoleId::Admin->value, RoleId::Interviewer->value, RoleId::SuperAdmin->value];
    }

    protected function checkPrerequisiteStage($application)
    {
        // Check if evaluator stage is completed
        $this->applicationService->ensureStageCompleted(
            $application,
            'grade_evaluator',
            "Cannot proceed - prerequisite verification not completed."
        );
    }

    // getUserFiles() method provided by ManagesApplicationFiles trait

    public function getUsers(Request $request)
    {
        // Ensure user has interviewer role
        $this->ensureRole($this->getRoleId());

        $user = Auth::user();
        $shouldMask = DataMaskingHelper::resolveForRequest($request, $user, 'Interviewer Queue');
        $search = trim((string) ($request->input('search') ?? $request->input('q') ?? ''));

        // Interviewers see ALL applicants at interviewer stage (global access)
        $results = $this->userService->getAllApplicantsByStage('interviewer', null, $shouldMask, $search !== '' ? $search : null);

        Log::info('InterviewerDashboard::getUsers (global)', [
            'user_id' => $user->id,
            'count' => count($results),
        ]);

        return response()->json($results);
    }

    public function start(Request $request, $userId)
    {
        $this->ensureRole($this->getRoleId());

        $application = $this->applicationService->getApplicationByUserId($userId);

        // Ensure evaluator stage is completed
        $this->applicationService->ensureStageCompleted(
            $application,
            'grade_evaluator',
            "Cannot start interview - evaluator stage not completed."
        );

        $interviewerInProgress = $application->processes()
            ->where('stage', 'interviewer')
            ->where('status', 'in_progress')
            ->latest()
            ->first();

        if (!$interviewerInProgress) {
            return response()->json([
                'message' => 'Interview process is not available or already completed.',
            ], 409);
        }

        // Only start if not already started
        $now = now();
        if (!$interviewerInProgress->started_at) {
            $interviewerInProgress->update([
                'started_at' => $now,
                'performed_by' => auth()->id(),
            ]);
        }

        return response()->json([
            'message' => 'Interview started successfully.',
            'started_at' => $interviewerInProgress->started_at ?? $now
        ]);
    }

    public function cancel(Request $request, $userId)
    {
        $this->ensureRole($this->getRoleId());

        $application = $this->applicationService->getApplicationByUserId($userId);

        $interviewerInProgress = $application->processes()
            ->where('stage', 'interviewer')
            ->where('status', 'in_progress')
            ->latest()
            ->first();

        if (!$interviewerInProgress) {
            return response()->json([
                'message' => 'Cannot cancel an interview that is not in progress.',
            ], 400);
        }

        if ($interviewerInProgress->performed_by === null) {
            return response()->json([
                'message' => 'Interview has not been started yet.',
            ], 400);
        }

        $interviewerInProgress->update([
            'started_at' => null,
            'performed_by' => null,
        ]);

        return response()->json([
            'message' => 'Interview cancelled successfully.',
        ]);
    }

    public function accept(Request $request, $userId)
    {
        $this->ensureRole($this->getRoleId());

        // Validate that program_id is provided and start_time
        $validated = $request->validate([
            'program_id' => 'required|exists:programs,id',
            'start_time' => 'nullable|date',
            'notes'      => 'nullable|string|max:1000',
        ]);

        $programId = $validated['program_id'];
        $startTime = $validated['start_time'] ?? null;
        $customNotes = $validated['notes'] ?? '';

        // Check if interviewer is assigned to this program
        if (in_array(Auth::user()->role_id, [RoleId::Admin->value, RoleId::SuperAdmin->value])) {
            $assignedProgramIds = \App\Models\Program::pluck('id')->toArray();
        } else {
            $assignedProgramIds = Auth::user()->programs()->pluck('programs.id')->toArray();
        }
        
        if (!in_array($programId, $assignedProgramIds)) {
            return response()->json([
                'message' => 'You are not authorized to accept applicants for this program.',
            ], 403);
        }

        $application = $this->applicationService->getApplicationByUserId($userId);

        // Check if evaluator stage is completed
        $this->applicationService->ensureStageCompleted(
            $application,
            'grade_evaluator',
            "Cannot accept - evaluator stage not completed."
        );

        // Block repeat accepts or already-finalized applications
        if (!in_array($application->status, ['submitted', 'returned', 'transferred'], true)) {
            return response()->json([
                'message' => 'Application is no longer available for interviewer approval.',
            ], 409);
        }

        // Ensure there is an interviewer in-progress record to close
        $interviewerInProgress = $application->processes()
            ->where('stage', 'interviewer')
            ->where('status', 'in_progress')
            ->latest()
            ->first();

        if (!$interviewerInProgress) {
            return response()->json([
                'message' => 'This action has already been completed or is not available.',
            ], 409);
        }

        if (!$interviewerInProgress->started_at) {
            return response()->json([
                'message' => 'You must start the interview before accepting an application.',
            ], 403);
        }

        $grades = Grade::where('user_id', (string) $userId)->first();

        if (!$grades) {
            return response()->json(['message' => 'User has no grades recorded.'], 400);
        }

        try {
            $gradeOverrideApplied = false;

            DB::transaction(function () use ($application, $grades, $userId, $interviewerInProgress, $programId, $startTime, $customNotes, &$gradeOverrideApplied, &$program) {
                // Lock application row first (consistent lock order: application → program)
                $freshApplication = \App\Models\Application::lockForUpdate()->findOrFail($application->id);

                // Re-check application status on the freshly locked row
                if (!in_array($freshApplication->status, ['submitted', 'returned', 'transferred'], true)) {
                    abort(409, 'Application is no longer available for interviewer approval.');
                }

                // Re-check that the in-progress process row still exists
                $freshProcess = ApplicationProcess::lockForUpdate()
                    ->where('id', $interviewerInProgress->id)
                    ->where('status', 'in_progress')
                    ->first();

                if (!$freshProcess) {
                    abort(409, 'This action has already been completed or is not available.');
                }

                // Lock program second
                $program = Program::lockForUpdate()->findOrFail($programId);

                if ($program->slots <= 0) {
                    Log::warning("No slots left in program {$program->id}");
                    abort(400, 'No available slots in the selected program.');
                }

                $isSuperAdmin = Auth::user()->role_id === RoleId::SuperAdmin->value;
                $belowGradeRequirements = (
                    $grades->mathematics < $program->math ||
                    $grades->science < $program->science ||
                    $grades->english < $program->english
                );

                if (!$isSuperAdmin && $belowGradeRequirements) {
                    Log::warning("User {$userId} does not meet grade requirements for program {$program->id}");
                    abort(400, 'User does not meet the grade requirements for this program.');
                }

                $gradeOverrideApplied = $isSuperAdmin && $belowGradeRequirements;

                // Update application to the interviewer's assigned program
                $freshApplication->program_id = $programId;
                $freshApplication->save();

                // Decrement new program slots
                $program->slots -= 1;
                $program->save();

                $notes = "Accepted by interviewer for program: {$program->code}";
                if ($customNotes) {
                    $notes .= " - Notes: " . $customNotes;
                }

                // Close current interviewer in-progress process
                $freshProcess->update([
                    'status' => 'completed',
                    'action' => 'passed',
                    'reviewer_notes' => $notes,
                    'performed_by' => auth()->id(),
                ]);

                // Create next stage (medical) only if none exists yet
                $medicalExists = ApplicationProcess::where('application_id', $freshApplication->id)
                    ->where('stage', 'medical')
                    ->exists();

                if (!$medicalExists) {
                    ApplicationProcess::create([
                        'application_id' => $freshApplication->id,
                        'stage' => 'medical',
                        'status' => 'in_progress',
                        'performed_by' => null,
                    ]);
                }
            });

            $auditDescription = "Interviewer accepted application for applicant ID {$userId} into program ID {$programId}.";
            if ($gradeOverrideApplied) {
                $auditDescription .= ' (grade requirement override by SuperAdmin)';
            }

            $this->auditLogService->logActivity('UPDATE', 'Applications', $auditDescription, null, 'ADMISSION_DATA');

            try {
                event(new ProgramSlotsUpdated($programId, $program->slots));
            } catch (\Throwable $e) {
                Log::error('ProgramSlotsUpdated broadcast failed', [
                    'program_id' => $programId,
                    'error'      => $e->getMessage(),
                ]);
            }

            return response()->json(['message' => 'Application accepted.']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error("Accept failed: " . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function reject(Request $request, $userId)
    {
        $this->ensureRole($this->getRoleId());

        // Validate that program_id is provided
        $validated = $request->validate([
            'program_id' => 'required|exists:programs,id',
            'start_time' => 'nullable|date',
            'notes'      => 'nullable|string|max:1000',
        ]);

        $programId = $validated['program_id'];
        $startTime = $validated['start_time'] ?? null;
        $customNotes = $validated['notes'] ?? '';

        // Check if interviewer is assigned to this program
        if (in_array(Auth::user()->role_id, [RoleId::Admin->value, RoleId::SuperAdmin->value])) {
            $assignedProgramIds = \App\Models\Program::pluck('id')->toArray();
        } else {
            $assignedProgramIds = Auth::user()->programs()->pluck('programs.id')->toArray();
        }
        
        if (!in_array($programId, $assignedProgramIds)) {
            return response()->json([
                'message' => 'You are not authorized to reject applicants for this program.',
            ], 403);
        }

        $application = $this->applicationService->getApplicationByUserId($userId);

        // Check if evaluator stage is completed
        $this->applicationService->ensureStageCompleted(
            $application,
            'grade_evaluator',
            "Cannot reject - evaluator stage not completed."
        );

        // Block repeat actions or already-finalized applications
        if (!in_array($application->status, ['submitted', 'returned', 'transferred'], true)) {
            return response()->json([
                'message' => 'Application is no longer available for interviewer action.',
            ], 409);
        }

        // Ensure there is an interviewer in-progress record to close
        $interviewerInProgress = $application->processes()
            ->where('stage', 'interviewer')
            ->where('status', 'in_progress')
            ->latest()
            ->first();

        if (!$interviewerInProgress) {
            return response()->json([
                'message' => 'This action has already been completed or is not available.',
            ], 409);
        }

        if (!$interviewerInProgress->started_at) {
            return response()->json([
                'message' => 'You must start the interview before rejecting an application.',
            ], 403);
        }

        try {
            DB::transaction(function () use ($application, $interviewerInProgress, $userId, $programId, $startTime, $customNotes) {
                // Lock application row first (consistent lock order: application → program)
                $freshApplication = \App\Models\Application::lockForUpdate()->findOrFail($application->id);

                // Re-check application status on the freshly locked row
                if (!in_array($freshApplication->status, ['submitted', 'returned', 'transferred'], true)) {
                    abort(409, 'Application is no longer available for interviewer action.');
                }

                // Re-check that the in-progress process row still exists
                $freshProcess = ApplicationProcess::lockForUpdate()
                    ->where('id', $interviewerInProgress->id)
                    ->where('status', 'in_progress')
                    ->first();

                if (!$freshProcess) {
                    abort(409, 'This action has already been completed or is not available.');
                }

                $program = Program::findOrFail($programId);

                $notes = "Rejected by interviewer (ID: " . auth()->id() . ") for program: {$program->code}";
                if ($customNotes) {
                    $notes .= " - Notes: " . $customNotes;
                }

                // Record the rejection but keep the interviewer process in_progress
                // so the applicant can still be interviewed by another interviewer
                // for a different program.
                $freshProcess->update([
                    'reviewer_notes' => $notes,
                    'started_at'     => null,
                ]);
            });

            $this->auditLogService->logActivity('UPDATE', 'Applications', "Interviewer rejected application for applicant ID {$userId} for program ID {$programId}. Applicant remains available for other interviewers.", null, 'ADMISSION_DATA');

            return response()->json(['message' => 'Application rejected for this program. Applicant can still be interviewed for other programs.']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error("Reject failed: " . $e->getMessage());
            return response()->json(['message' => 'An error occurred while rejecting the application.'], 400);
        }
    }

    private function ensureRole(int|array $roleId): void
    {
        $roleIds = is_array($roleId) ? $roleId : [$roleId];
        if (!Auth::user() || !in_array(Auth::user()->role_id, $roleIds)) {
            abort(403, 'Unauthorized access.');
        }
    }
}
