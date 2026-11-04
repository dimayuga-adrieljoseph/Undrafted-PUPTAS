<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\Application;
use App\Models\Program;
use App\Models\ApplicantProfile;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\ApplicantsExport;
use App\Services\ApplicationStatusService;
use App\Helpers\DataMaskingHelper;
use App\Http\Controllers\AdmissionLogbookController;
use App\Http\Controllers\ControlListController;

class ReportController extends Controller
{
    protected ApplicationStatusService $statusService;

    public function __construct(ApplicationStatusService $statusService)
    {
        $this->statusService = $statusService;
    }

    public function index(Request $request)
    {
        $programs = Program::all(['id', 'code', 'name']);

        // Resolve logbook params
        $step = (int) $request->input('step', 1);
        if ($step < 1 || $step > 3) $step = 1;
        $date = $request->input('date', today()->toDateString());

        // Resolve control list params
        $programId = $request->input('program_id');

        // Resolve initial tab
        $validTabs = ['applicant', 'sis', 'logbook', 'control-list', 'kpi'];
        $initialTab = in_array($request->input('tab'), $validTabs)
            ? $request->input('tab')
            : 'applicant';

        // Logbook entries (initial load for Logbook tab)
        $logbookController = app(AdmissionLogbookController::class);
        $logbookEntries = $logbookController->getEntriesPaginated($step, $date);

        // Control list applicants (initial load for Control List tab)
        $controlListApplicants = null;
        if ($programId) {
            $controlListController = app(ControlListController::class);
            $controlListApplicants = $controlListController->getApplicantsPaginated($programId);
        }

        return Inertia::render('Reports/Index', [
            'programs'                     => $programs,
            'logbookEntries'               => $logbookEntries,
            'logbookCurrentStep'           => $step,
            'logbookCurrentDate'           => $date,
            'controlListApplicants'        => $controlListApplicants,
            'controlListSelectedProgramId' => $programId ?? '',
            'initialTab'                   => $initialTab,
        ]);
    }

    public function getReportData(Request $request)
    {
        $shouldMask = DataMaskingHelper::resolveForRequest($request, $request->user(), 'Applicant Reports');

        $query = $this->buildReportQuery($request);
        $paginator = $query->with(['user.testPasser', 'program', 'processes'])->paginate(15);

        $paginator->getCollection()->transform(function ($app) use ($shouldMask) {
            $interviewerProcess = $app->processes->where('stage', 'interviewer')->first();
            $hasMedicalOrRecords = $app->processes->whereIn('stage', ['medical', 'records'])->isNotEmpty();
            $isPulledOut = $interviewerProcess
                && $interviewerProcess->status === 'in_progress'
                && $interviewerProcess->action === null
                && !$hasMedicalOrRecords
                && ($interviewerProcess->decision_reason !== null || $interviewerProcess->reviewer_notes !== null);

            $refNumber = $app->user->testPasser->reference_number ?? 'N/A';
            $name      = trim(($app->user->firstname ?? '') . ' ' . ($app->user->lastname ?? ''));
            $email     = $app->user->email ?? 'N/A';

            if ($shouldMask) {
                if ($refNumber !== 'N/A') {
                    $refNumber = DataMaskingHelper::maskReferenceNumber($refNumber);
                }
                if (!empty($name)) {
                    $name = DataMaskingHelper::maskName($name);
                }
                if ($email !== 'N/A') {
                    $email = DataMaskingHelper::maskEmail($email);
                }
            }

            return [
                'id'               => $app->id,
                'user_id'          => $app->user_id,
                'reference_number' => $refNumber,
                'name'             => $name,
                'email'            => $email,
                'is_masked'        => $shouldMask,
                'program'          => $app->program->code ?? 'N/A',
                'status'           => $isPulledOut ? 'Pulled Out' : $this->statusService->determineStatus($app),
                'pullout_notes'    => $isPulledOut ? ($interviewerProcess->decision_reason ?? $interviewerProcess->reviewer_notes ?? '—') : null,
                'date'             => $app->updated_at->format('Y-m-d')
            ];
        });

        return response()->json($paginator);
    }

    public function exportPdf(Request $request)
    {
        $shouldMask = DataMaskingHelper::resolveForRequest($request, $request->user(), 'Applicant Reports Export');

        $query = $this->buildReportQuery($request);
        // Limit PDF export to prevent memory exhaustion and extremely slow generation
        $applicants = $query->with(['user.testPasser', 'program', 'processes'])->limit(1000)->get();

        $data = $applicants->map(function ($app) use ($shouldMask) {
            $interviewerProcess = $app->processes->where('stage', 'interviewer')->first();
            $hasMedicalOrRecords = $app->processes->whereIn('stage', ['medical', 'records'])->isNotEmpty();
            $isPulledOut = $interviewerProcess
                && $interviewerProcess->status === 'in_progress'
                && $interviewerProcess->action === null
                && !$hasMedicalOrRecords
                && ($interviewerProcess->decision_reason !== null || $interviewerProcess->reviewer_notes !== null);
                
            $refNumber = $app->user->testPasser->reference_number ?? 'N/A';
            $name      = trim(($app->user->firstname ?? '') . ' ' . ($app->user->lastname ?? ''));

            if ($shouldMask) {
                if ($refNumber !== 'N/A') {
                    $refNumber = DataMaskingHelper::maskReferenceNumber($refNumber);
                }
                if (!empty($name)) {
                    $name = DataMaskingHelper::maskName($name);
                }
            }

            return [
                'reference_number' => $refNumber,
                'name' => $name,
                'program' => $app->program->code ?? 'N/A',
                'status' => $isPulledOut ? 'Pulled Out' : $this->statusService->determineStatus($app),
                'pullout_notes'  => $isPulledOut ? ($interviewerProcess->decision_reason ?? $interviewerProcess->reviewer_notes ?? '—') : null,
                'date' => $app->updated_at->format('Y-m-d')
            ];
        });

        $pdf = Pdf::loadView('reports.applicants', ['applicants' => $data, 'reportType' => $request->type]);
        return $pdf->download('applicant_report.pdf');
    }

    public function exportExcel(Request $request)
    {
        $shouldMask = DataMaskingHelper::resolveForRequest($request, $request->user(), 'Applicant Reports Export');

        $query = $this->buildReportQuery($request);
        // Pass the builder instance to the export class for chunked query execution
        $query->with(['user.testPasser', 'program', 'processes']);

        return Excel::download(new ApplicantsExport($query, $this->statusService, $request->type, $shouldMask), 'applicant_report.xlsx');
    }

    private function sanitizeExcelValue($value)
    {
        if (is_string($value) && in_array(substr($value, 0, 1), ['=', '+', '-', '@'])) {
            return "'" . $value;
        }
        return $value;
    }

    private function buildReportQuery(Request $request)
    {
        // Scope to the latest application per user
        $query = Application::query()
            ->whereIn('id', function ($sub) {
                $sub->selectRaw('MAX(id)')
                    ->from('applications')
                    ->whereNull('deleted_at')
                    ->groupBy('user_id');
            });

        // Filter by type
        $type = $request->input('type');
        if ($type === 'interview') {
            $query->whereHas('processes', function ($q) {
                $q->where('stage', 'interviewer')
                  ->where('status', 'completed')
                  ->whereIn('action', ['passed', 'transferred']);
            })
            ->whereDoesntHave('processes', function ($q) {
                $q->where('stage', 'medical')->where('status', 'completed');
            })
            ->where(function($q) {
                $q->where('enrollment_status', '!=', 'officially_enrolled')
                  ->orWhereNull('enrollment_status');
            });
        } elseif ($type === 'medical') {
            $query->whereHas('processes', function ($q) {
                $q->where('stage', 'medical')->where('status', 'completed');
            })
            ->where(function($q) {
                $q->where('enrollment_status', '!=', 'officially_enrolled')
                  ->orWhereNull('enrollment_status');
            });
        } elseif ($type === 'enrollment') {
            $query->where('enrollment_status', 'officially_enrolled');
        } elseif ($type === 'pulled_out') {
            // A pulled-out applicant has an interviewer process that is in_progress
            // with no action set, has notes (decision_reason or reviewer_notes),
            // and has NO medical/records processes (they were reverted back).
            $query->whereHas('processes', function ($q) {
                $q->where('stage', 'interviewer')
                  ->where('status', 'in_progress')
                  ->whereNull('action')
                  ->where(function($q2) {
                      $q2->whereNotNull('decision_reason')
                         ->orWhereNotNull('reviewer_notes');
                  });
            })
            ->whereDoesntHave('processes', function ($q) {
                $q->whereIn('stage', ['medical', 'records']);
            });
        }

        // Filter by Program
        if ($request->filled('program_id')) {
            $query->where('program_id', $request->program_id);
        }

        // Filter by Date
        if ($request->filled('date_filter')) {
            $dateFilter = $request->date_filter; // e.g., '2023-10-15'
            $query->whereDate('updated_at', $dateFilter);
        }

        // Filter by Month
        if ($request->filled('month_filter')) {
            $monthFilter = $request->month_filter; // e.g., '2023-10'
            $year = substr($monthFilter, 0, 4);
            $month = substr($monthFilter, 5, 2);
            $query->whereYear('updated_at', $year)
                  ->whereMonth('updated_at', $month);
        }

        return $query;
    }
}
