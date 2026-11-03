<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\Log;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\Application;
use App\Models\UserFile;
use App\Models\ApplicationProcess;
use App\Helpers\FileMapper;
use App\Helpers\DataMaskingHelper;
use App\Http\Traits\ManagesApplicationFiles;
use App\Services\ApplicationService;
use App\Services\ApplicationProcessService;
use App\Services\AuditLogService;
use App\Services\DashboardService;
use App\Services\UserService;
use App\Enums\RoleId;

class EvaluatorDashboardController extends Controller
{
    use ManagesApplicationFiles;

    protected ApplicationService $applicationService;
    protected ApplicationProcessService $processService;
    protected DashboardService $dashboardService;
    protected UserService $userService;
    protected AuditLogService $auditLogService;

    public function __construct(
        ApplicationService $applicationService,
        ApplicationProcessService $processService,
        DashboardService $dashboardService,
        UserService $userService,
        AuditLogService $auditLogService
    ) {
        $this->applicationService = $applicationService;
        $this->processService = $processService;
        $this->dashboardService = $dashboardService;
        $this->userService = $userService;
        $this->auditLogService = $auditLogService;
    }

    public function index(Request $request)
    {
        $user = Auth::user();

        if (!$this->dashboardService->verifyRoleAccess($user, $this->getRoleId())) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $shouldMask = DataMaskingHelper::resolveForRequest($request, $user, 'Evaluator Queue');
        $dashboardData = $this->dashboardService->getEvaluatorDashboardData($this->getCurrentStage(), $shouldMask);

        return Inertia::render('Dashboard/Evaluator', [
            'user' => $user ? $user->only(['id', 'firstname', 'lastname', 'email', 'role_id']) : null,
            'pendingUsers' => $dashboardData['pendingUsers'],
            'summary' => $dashboardData['summary'],
            'chartData' => $dashboardData['chartData'],
            'filters' => $dashboardData['chartData']['filters'],
            'stage' => $this->getCurrentStage(),
        ]);
    }

    protected function getCurrentStage(): string
    {
        if (request()->routeIs('document_evaluator.dashboard') || request('stage') === 'document_evaluator') {
            return 'document_evaluator';
        }
        
        $user = Auth::user();
        if (!$user) {
            return 'grade_evaluator';
        }
        if (in_array($user->role_id, [RoleId::Admin->value, RoleId::SuperAdmin->value])) {
            return request('stage', 'grade_evaluator');
        }
        return $user->role_id == RoleId::DocumentEvaluator->value ? 'document_evaluator' : 'grade_evaluator';
    }

    protected function getRoleId(): array
    {
        return [
            RoleId::Admin->value,
            RoleId::DocumentEvaluator->value,
            RoleId::SuperAdmin->value,
            RoleId::GradeEvaluator->value,
        ];
    }

    // returnFiles() method provided by ManagesApplicationFiles trait

    // returnApplication() method provided by ManagesApplicationFiles trait

    public function getUsers(Request $request)
    {
        // Ensure user has evaluator role
        $this->ensureRole($this->getRoleId());

        $user = Auth::user();
        $shouldMask = DataMaskingHelper::resolveForRequest($request, $user, 'Evaluator Queue');
        
        // Resolve this evaluator's assigned program IDs from the pivot table
        $programIds = $user->programs()->pluck('programs.id')->toArray();

        // Admin bypass: Admins can evaluate all programs
        if ($user->role_id == RoleId::Admin->value || $user->role_id == RoleId::SuperAdmin->value || $user->role_id == RoleId::GradeEvaluator->value) {
            $programIds = \App\Models\Program::pluck('id')->toArray();
        }

        Log::info('EvaluatorDashboard::getUsers', [
            'user_id'     => $user->id,
            'program_ids' => $programIds,
        ]);

        // If the evaluator has no assigned programs, return an empty list.
        if (empty($programIds)) {
            return response()->json([]);
        }

        $search = trim((string) ($request->input('search') ?? $request->input('q') ?? ''));

        $results = $this->userService->getAllApplicantsByStage(
            $this->getCurrentStage(),
            $programIds,
            $shouldMask,
            $search !== '' ? $search : null
        );

        Log::info('EvaluatorDashboard::getUsers results', ['count' => count($results)]);

        // Return applicants at evaluator stage, scoped to assigned courses only
        return response()->json($results);
    }

    public function passApplication(Request $request, $userId)
    {
        $request->validate([
            'note' => 'nullable|string|max:1000',
        ]);

        $this->ensureRole($this->getRoleId());

        $application = $this->applicationService->getApplicationByUserId($userId);
        $user = Auth::user();

        $assignedProgramIds = $user->programs()->pluck('programs.id')->toArray();
        if ($user->role_id == RoleId::Admin->value || $user->role_id == RoleId::SuperAdmin->value || $user->role_id == RoleId::GradeEvaluator->value) {
            $assignedProgramIds = \App\Models\Program::pluck('id')->toArray();
        }
        
        if (!in_array($application->program_id, $assignedProgramIds)) {
            return response()->json([
                'message' => 'You are not authorized to evaluate applicants for this program.',
            ], 403);
        }

        $evaluatorProcess = ApplicationProcess::where('application_id', $application->id)
            ->where('stage', $this->getCurrentStage())
            ->whereIn('status', ['in_progress', 'returned'])
            ->first();

        if (!$evaluatorProcess) {
            return response()->json([
                'message' => 'This action has already been completed or is not available.',
            ], 409);
        }

        if (!$evaluatorProcess->started_at) {
            return response()->json([
                'message' => 'You must start the review before passing an application.',
            ], 403);
        }

        try {
            DB::transaction(function () use ($application, $evaluatorProcess, $userId, $request) {
                // Re-fetch and lock the process row to guard against parallel requests
                $freshProcess = ApplicationProcess::lockForUpdate()
                    ->where('id', $evaluatorProcess->id)
                    ->whereIn('status', ['in_progress', 'returned'])
                    ->first();

                if (!$freshProcess) {
                    abort(409, 'This action has already been completed or is not available.');
                }

                $freshProcess->update([
                    'status' => 'completed',
                    'action' => 'passed',
                    'reviewer_notes' => $request->note,
                    'performed_by' => auth()->id(),
                ]);

                // Update file statuses from 'returned' to 'approved' when passing the application
                $updatedCount = UserFile::where('user_id', (string) $userId)
                    ->where('status', 'returned')
                    ->update(['status' => 'approved', 'comment' => null]);

                Log::info("Updated {$updatedCount} files from 'returned' to 'approved' for user {$userId}");

                // Clear office flags if passing
                $application->requires_guidance_office = false;
                $application->requires_admission_office = false;
                $application->save();

                // Update application status back to submitted
                $application->status = 'submitted';
                $application->save();

                Log::info("Updated application status to 'submitted' for application {$application->id}");

                // Create next stage process only if none exists yet
                $nextStage = $this->getCurrentStage() === 'document_evaluator' ? 'grade_evaluator' : 'interviewer';
                $nextExists = ApplicationProcess::where('application_id', $application->id)
                    ->where('stage', $nextStage)
                    ->where('status', 'in_progress')
                    ->exists();

                if (!$nextExists) {
                    ApplicationProcess::create([
                        'application_id' => $application->id,
                        'stage' => $nextStage,
                        'status' => 'in_progress',
                        'performed_by' => null,
                    ]);
                }
            });

            $this->auditLogService->logActivity('UPDATE', 'Applications', "Evaluator passed application for applicant ID {$userId} to interviewer stage.", null, 'ADMISSION_DATA');

            return response()->json([
                'message' => 'Application successfully passed to the next step.',
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error("Pass failed: " . $e->getMessage());
            return response()->json([
                'message' => 'An error occurred while passing the application: ' . $e->getMessage()
            ], 500);
        }
    }

    public function rejectApplication(Request $request, $userId)
    {
        $this->ensureRole($this->getRoleId());

        $request->validate([
            'note' => 'nullable|string|max:1000',
        ]);

        $application = $this->applicationService->getApplicationByUserId($userId);

        if (!$application) {
            return response()->json(['message' => 'Application not found'], 404);
        }

        $user = Auth::user();
        $assignedProgramIds = $user->programs()->pluck('programs.id')->toArray();
        if ($user->role_id == RoleId::Admin->value || $user->role_id == RoleId::SuperAdmin->value || $user->role_id == RoleId::GradeEvaluator->value) {
            $assignedProgramIds = \App\Models\Program::pluck('id')->toArray();
        }

        if (!in_array($application->program_id, $assignedProgramIds)) {
            return response()->json([
                'message' => 'You are not authorized to evaluate applicants for this program.',
            ], 403);
        }

        $inProgress = ApplicationProcess::where('application_id', $application->id)
            ->where('stage', $this->getCurrentStage())
            ->whereIn('status', ['in_progress', 'returned'])
            ->first();

        if (!$inProgress) {
            return response()->json([
                'message' => 'This action has already been completed or is not available.',
            ], 409);
        }

        if (!$inProgress->started_at) {
            return response()->json([
                'message' => 'You must start the review before rejecting an application.',
            ], 403);
        }

        try {
            DB::transaction(function () use ($application, $inProgress, $request, $userId) {
                // Re-fetch and lock the process row to guard against parallel requests
                $freshProcess = ApplicationProcess::lockForUpdate()
                    ->where('id', $inProgress->id)
                    ->whereIn('status', ['in_progress', 'returned'])
                    ->first();

                if (!$freshProcess) {
                    abort(409, 'This action has already been completed or is not available.');
                }

                $application->status = 'rejected';
                $application->save();

                $freshProcess->update([
                    'status' => 'completed',
                    'action' => 'rejected',
                    'reviewer_notes' => $request->note,
                    'performed_by' => auth()->id(),
                ]);
            });

            $this->auditLogService->logActivity('UPDATE', 'Applications', "Application rejected for applicant ID {$userId}.", null, 'ADMISSION_DATA');

            return response()->json(['message' => 'Application successfully rejected.']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error("Reject failed: " . $e->getMessage());
            return response()->json(['message' => 'An error occurred while rejecting the application.'], 500);
        }
    }

    public function flagApplication(Request $request, $userId)
    {
        $this->ensureRole($this->getRoleId());

        $request->validate([
            'note' => 'nullable|string|max:1000',
            'requires_guidance_office' => 'nullable|boolean',
            'requires_admission_office' => 'nullable|boolean',
        ]);

        $application = $this->applicationService->getApplicationByUserId($userId);

        if (!$application) {
            return response()->json(['message' => 'Application not found'], 404);
        }

        $user = Auth::user();
        $assignedProgramIds = $user->programs()->pluck('programs.id')->toArray();
        if ($user->role_id == RoleId::Admin->value || $user->role_id == RoleId::SuperAdmin->value || $user->role_id == RoleId::GradeEvaluator->value) {
            $assignedProgramIds = \App\Models\Program::pluck('id')->toArray();
        }

        if (!in_array($application->program_id, $assignedProgramIds)) {
            return response()->json([
                'message' => 'You are not authorized to evaluate applicants for this program.',
            ], 403);
        }

        $inProgress = ApplicationProcess::where('application_id', $application->id)
            ->where('stage', $this->getCurrentStage())
            ->whereIn('status', ['in_progress', 'returned'])
            ->first();

        if (!$inProgress) {
            return response()->json([
                'message' => 'This action has already been completed or is not available.',
            ], 409);
        }

        if (!$inProgress->started_at) {
            return response()->json([
                'message' => 'You must start the review before flagging an application.',
            ], 403);
        }

        try {
            DB::transaction(function () use ($application, $inProgress, $request, $userId) {
                if ($request->has('requires_guidance_office')) {
                    $application->requires_guidance_office = (bool) $request->requires_guidance_office;
                }
                if ($request->has('requires_admission_office')) {
                    $application->requires_admission_office = (bool) $request->requires_admission_office;
                }
                $application->save();

                // Keep status in_progress but log reviewer notes
                $inProgress->update([
                    'reviewer_notes' => $request->note,
                    'performed_by' => auth()->id(),
                    'started_at'   => null,
                ]);
            });

            $this->auditLogService->logActivity('UPDATE', 'Applications', "Application flagged for applicant ID {$userId}.", null, 'ADMISSION_DATA');

            return response()->json(['message' => 'Application successfully flagged.']);
        } catch (\Throwable $e) {
            Log::error("Flagging failed: " . $e->getMessage());
            return response()->json(['message' => 'An error occurred while flagging the application.'], 500);
        }
    }

    public function startReview(ApplicationProcess $applicationProcess)
    {
        $this->ensureRole($this->getRoleId());

        // Program scoping for role 3 (Document Evaluator) only.
        // Roles 2 (Admin), 7 (SuperAdmin), 8 (Grade Evaluator) are exempt.
        $authUser = auth()->user();
        if ($authUser && $authUser->role_id === RoleId::DocumentEvaluator->value) {
            $applicationProcess->loadMissing('application');
            $application = $applicationProcess->application;
            $assignedProgramIds = $authUser->programs()->pluck('programs.id')->toArray();

            if (!$application || !in_array($application->program_id, $assignedProgramIds)) {
                return response()->json([
                    'message' => 'You are not authorized to evaluate applicants for this program.',
                ], 403);
            }
        }

        if ($applicationProcess->started_at !== null) {
            return response()->json(['message' => 'Review already started.'], 409);
        }

        $now = now();
        $applicationProcess->update([
            'started_at'  => $now,
            'reviewed_by' => auth()->id(),
        ]);

        return response()->json(['started_at' => $now]);
    }

    public function cancelReview(ApplicationProcess $applicationProcess)
    {
        $this->ensureRole($this->getRoleId());

        if ($applicationProcess->status !== 'in_progress' && $applicationProcess->status !== 'returned') {
            return response()->json(['message' => 'Cannot cancel a review that is already completed.'], 400);
        }

        if ($applicationProcess->reviewed_by === null) {
            return response()->json(['message' => 'Review has not been started yet.'], 400);
        }

        $applicationProcess->update([
            'started_at'  => null,
            'reviewed_by' => null,
        ]);

        return response()->json(['message' => 'Review cancelled successfully.']);
    }

    private function ensureRole(int|array $roleId): void
    {
        $roleIds = is_array($roleId) ? $roleId : [$roleId];
        if (!Auth::user() || !in_array(Auth::user()->role_id, $roleIds)) {
            abort(403, 'Unauthorized access.');
        }
    }
}
