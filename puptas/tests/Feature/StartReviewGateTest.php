<?php

/**
 * StartReviewGateTest
 *
 * Verifies that pass / fail / tag action endpoints return HTTP 403
 * when the evaluator has NOT clicked "Start Review" first (i.e. the
 * ApplicationProcess row has started_at = null), and HTTP 200 (or the
 * expected success code) once started_at is set.
 *
 * Rule under test (added to all workflow action controllers):
 *   "You must start the review before [passing|rejecting|flagging|accepting|
 *    tagging] an application."
 *
 * Roles covered:
 *   1. Document Evaluator  (role 3) — pass, reject
 *   2. Grade Evaluator     (role 8) — pass, reject
 *   3. Interviewer         (role 4) — accept, reject
 *   4. Records / Registrar (role 6) — tag (enroll)
 *   5. Admin               (role 2) — evaluator pass/reject + tag
 *   6. SuperAdmin          (role 7) — evaluator pass/reject + interviewer accept
 */

use App\Enums\RoleId;
use App\Models\Application;
use App\Models\ApplicationProcess;
use App\Models\Grade;
use App\Models\Program;
use App\Models\User;
use App\Models\UserFile;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// ── Shared helpers ────────────────────────────────────────────────────────────

/** Create (or reuse) a test program with comfortable grade floors. */
function srg_program(string $code = 'BSIT'): Program
{
    return Program::firstOrCreate(
        ['code' => $code],
        [
            'name'     => $code . ' Program',
            'capacity' => 50,
            'slots'    => 20,
            'math'     => 70,
            'science'  => 70,
            'english'  => 70,
        ]
    );
}

/**
 * Scaffold an applicant whose application is in_progress at the given
 * evaluation stage (document_evaluator or grade_evaluator).
 * Returns the applicant User and the ApplicationProcess.
 */
function srg_atEvaluatorStage(string $stage, ?Program $program = null): array
{
    $program ??= srg_program();
    $applicant  = User::factory()->create(['role_id' => RoleId::Applicant->value]);

    $app = Application::create([
        'user_id'    => (string) $applicant->id,
        'program_id' => $program->id,
        'status'     => 'submitted',
    ]);

    if ($stage === 'grade_evaluator') {
        ApplicationProcess::create([
            'application_id' => $app->id,
            'stage'          => 'document_evaluator',
            'status'         => 'completed',
            'action'         => 'passed',
        ]);
    }

    $process = ApplicationProcess::create([
        'application_id' => $app->id,
        'stage'          => $stage,
        'status'         => 'in_progress',
    ]);

    return ['applicant' => $applicant, 'application' => $app, 'program' => $program, 'process' => $process];
}

/**
 * Scaffold an applicant whose application is in_progress at the interviewer
 * stage (document_evaluator + grade_evaluator already completed).
 */
function srg_atInterviewerStage(?Program $program = null): array
{
    $program ??= srg_program();
    $applicant  = User::factory()->create(['role_id' => RoleId::Applicant->value]);

    $app = Application::create([
        'user_id'    => (string) $applicant->id,
        'program_id' => $program->id,
        'status'     => 'submitted',
    ]);

    ApplicationProcess::create(['application_id' => $app->id, 'stage' => 'document_evaluator', 'status' => 'completed', 'action' => 'passed']);
    ApplicationProcess::create(['application_id' => $app->id, 'stage' => 'grade_evaluator',    'status' => 'completed', 'action' => 'passed']);

    $process = ApplicationProcess::create([
        'application_id' => $app->id,
        'stage'          => 'interviewer',
        'status'         => 'in_progress',
    ]);

    Grade::create(['user_id' => (string) $applicant->id, 'mathematics' => 90, 'science' => 90, 'english' => 90]);

    return ['applicant' => $applicant, 'application' => $app, 'program' => $program, 'process' => $process];
}

/**
 * Scaffold an applicant cleared for records-stage enrollment.
 * Creates COR files so the tag() validation passes.
 */
function srg_atRecordsStage(?Program $program = null): array
{
    $program ??= srg_program();
    $applicant  = User::factory()->create(['role_id' => RoleId::Applicant->value]);

    $app = Application::create([
        'user_id'           => (string) $applicant->id,
        'program_id'        => $program->id,
        'status'            => 'accepted',
        'enrollment_status' => 'temporary',
    ]);

    ApplicationProcess::create(['application_id' => $app->id, 'stage' => 'medical', 'status' => 'completed']);

    $process = ApplicationProcess::create([
        'application_id' => $app->id,
        'stage'          => 'records',
        'status'         => 'in_progress',
    ]);

    // COR files required by tag()
    UserFile::create(['user_id' => (string) $applicant->id, 'type' => 'cor_front', 'file_path' => 'cor/front.jpg', 'status' => 'pending']);
    UserFile::create(['user_id' => (string) $applicant->id, 'type' => 'cor_back',  'file_path' => 'cor/back.jpg',  'status' => 'pending']);

    return ['applicant' => $applicant, 'application' => $app, 'program' => $program, 'process' => $process];
}

// ── 1. Document Evaluator ─────────────────────────────────────────────────────

describe('Document Evaluator — Start Review gate', function () {

    test('pass returns 403 when started_at is null', function () {
        $program   = srg_program('DOC-GATE-PASS');
        $data      = srg_atEvaluatorStage('document_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::DocumentEvaluator->value]);
        $evaluator->programs()->attach($program->id, ['role_id' => RoleId::DocumentEvaluator->value]);

        // started_at is null → must be blocked
        $this->actingAs($evaluator)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}", ['note' => ''])
            ->assertStatus(403);
    });

    test('pass returns 200 after started_at is set', function () {
        $program   = srg_program('DOC-GATE-PASS2');
        $data      = srg_atEvaluatorStage('document_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::DocumentEvaluator->value]);
        $evaluator->programs()->attach($program->id, ['role_id' => RoleId::DocumentEvaluator->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $evaluator->id]);

        $this->actingAs($evaluator)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}", ['note' => ''])
            ->assertStatus(200);
    });

    test('reject returns 403 when started_at is null', function () {
        $program   = srg_program('DOC-GATE-REJ');
        $data      = srg_atEvaluatorStage('document_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::DocumentEvaluator->value]);
        $evaluator->programs()->attach($program->id, ['role_id' => RoleId::DocumentEvaluator->value]);

        $this->actingAs($evaluator)
            ->postJson("/evaluator/reject-application/{$data['applicant']->id}", ['note' => ''])
            ->assertStatus(403);
    });

    test('reject returns 200 after started_at is set', function () {
        $program   = srg_program('DOC-GATE-REJ2');
        $data      = srg_atEvaluatorStage('document_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::DocumentEvaluator->value]);
        $evaluator->programs()->attach($program->id, ['role_id' => RoleId::DocumentEvaluator->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $evaluator->id]);

        $this->actingAs($evaluator)
            ->postJson("/evaluator/reject-application/{$data['applicant']->id}", ['note' => ''])
            ->assertStatus(200);
    });

});

// ── 2. Grade Evaluator ────────────────────────────────────────────────────────

describe('Grade Evaluator — Start Review gate', function () {

    test('pass returns 403 when started_at is null', function () {
        $program   = srg_program('GRD-GATE-PASS');
        $data      = srg_atEvaluatorStage('grade_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::GradeEvaluator->value]);
        // Grade evaluators are not program-scoped — no attach needed

        $this->actingAs($evaluator)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}?stage=grade_evaluator", ['note' => ''])
            ->assertStatus(403);
    });

    test('pass returns 200 after started_at is set', function () {
        $program   = srg_program('GRD-GATE-PASS2');
        $data      = srg_atEvaluatorStage('grade_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::GradeEvaluator->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $evaluator->id]);

        $this->actingAs($evaluator)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}?stage=grade_evaluator", ['note' => ''])
            ->assertStatus(200);
    });

    test('reject returns 403 when started_at is null', function () {
        $program   = srg_program('GRD-GATE-REJ');
        $data      = srg_atEvaluatorStage('grade_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::GradeEvaluator->value]);

        $this->actingAs($evaluator)
            ->postJson("/evaluator/reject-application/{$data['applicant']->id}?stage=grade_evaluator", ['note' => ''])
            ->assertStatus(403);
    });

    test('reject returns 200 after started_at is set', function () {
        $program   = srg_program('GRD-GATE-REJ2');
        $data      = srg_atEvaluatorStage('grade_evaluator', $program);
        $evaluator = User::factory()->create(['role_id' => RoleId::GradeEvaluator->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $evaluator->id]);

        $this->actingAs($evaluator)
            ->postJson("/evaluator/reject-application/{$data['applicant']->id}?stage=grade_evaluator", ['note' => ''])
            ->assertStatus(200);
    });

});

// ── 3. Interviewer ────────────────────────────────────────────────────────────

describe('Interviewer — Start Review gate', function () {

    test('accept returns 403 when started_at is null', function () {
        $program     = srg_program('INT-GATE-ACC');
        $data        = srg_atInterviewerStage($program);
        $interviewer = User::factory()->create(['role_id' => RoleId::Interviewer->value]);
        $interviewer->programs()->attach($program->id, ['role_id' => RoleId::Interviewer->value]);

        $this->actingAs($interviewer)
            ->postJson("/interviewer-dashboard/accept/{$data['applicant']->id}", ['program_id' => $program->id, 'notes' => ''])
            ->assertStatus(403);
    });

    test('accept returns 200 after started_at is set', function () {
        $program     = srg_program('INT-GATE-ACC2');
        $data        = srg_atInterviewerStage($program);
        $interviewer = User::factory()->create(['role_id' => RoleId::Interviewer->value]);
        $interviewer->programs()->attach($program->id, ['role_id' => RoleId::Interviewer->value]);

        $data['process']->update(['started_at' => now(), 'performed_by' => $interviewer->id]);

        $this->actingAs($interviewer)
            ->postJson("/interviewer-dashboard/accept/{$data['applicant']->id}", ['program_id' => $program->id, 'notes' => ''])
            ->assertStatus(200);
    });

    test('reject returns 403 when started_at is null', function () {
        $program     = srg_program('INT-GATE-REJ');
        $data        = srg_atInterviewerStage($program);
        $interviewer = User::factory()->create(['role_id' => RoleId::Interviewer->value]);
        $interviewer->programs()->attach($program->id, ['role_id' => RoleId::Interviewer->value]);

        $this->actingAs($interviewer)
            ->postJson("/interviewer-dashboard/reject/{$data['applicant']->id}", ['program_id' => $program->id, 'notes' => ''])
            ->assertStatus(403);
    });

    test('reject returns 200 after started_at is set', function () {
        $program     = srg_program('INT-GATE-REJ2');
        $data        = srg_atInterviewerStage($program);
        $interviewer = User::factory()->create(['role_id' => RoleId::Interviewer->value]);
        $interviewer->programs()->attach($program->id, ['role_id' => RoleId::Interviewer->value]);

        $data['process']->update(['started_at' => now(), 'performed_by' => $interviewer->id]);

        $this->actingAs($interviewer)
            ->postJson("/interviewer-dashboard/reject/{$data['applicant']->id}", ['program_id' => $program->id, 'notes' => ''])
            ->assertStatus(200);
    });

});

// ── 4. Records / Registrar ────────────────────────────────────────────────────

describe('Records Staff — Start Review gate', function () {

    test('tag (enroll) returns 403 when started_at is null', function () {
        $data    = srg_atRecordsStage();
        $records = User::factory()->create(['role_id' => RoleId::Registrar->value]);

        $this->actingAs($records)
            ->postJson("/record-dashboard/tag/{$data['applicant']->id}", ['reason' => 'Test enrollment'])
            ->assertStatus(403);
    });

    test('tag (enroll) returns 200 after started_at is set', function () {
        $data    = srg_atRecordsStage();
        $records = User::factory()->create(['role_id' => RoleId::Registrar->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $records->id]);

        $this->actingAs($records)
            ->postJson("/record-dashboard/tag/{$data['applicant']->id}", ['reason' => 'Test enrollment'])
            ->assertStatus(200);
    });

});

// ── 5. Admin ──────────────────────────────────────────────────────────────────

describe('Admin — Start Review gate', function () {

    test('evaluator pass returns 403 when started_at is null', function () {
        $program = srg_program('ADM-GATE-PASS');
        $data    = srg_atEvaluatorStage('document_evaluator', $program);
        $admin   = User::factory()->create(['role_id' => RoleId::Admin->value]);

        $this->actingAs($admin)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}?stage=document_evaluator", ['note' => ''])
            ->assertStatus(403);
    });

    test('evaluator pass returns 200 after started_at is set', function () {
        $program = srg_program('ADM-GATE-PASS2');
        $data    = srg_atEvaluatorStage('document_evaluator', $program);
        $admin   = User::factory()->create(['role_id' => RoleId::Admin->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $admin->id]);

        $this->actingAs($admin)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}?stage=document_evaluator", ['note' => ''])
            ->assertStatus(200);
    });

    test('evaluator reject returns 403 when started_at is null', function () {
        $program = srg_program('ADM-GATE-REJ');
        $data    = srg_atEvaluatorStage('document_evaluator', $program);
        $admin   = User::factory()->create(['role_id' => RoleId::Admin->value]);

        $this->actingAs($admin)
            ->postJson("/evaluator/reject-application/{$data['applicant']->id}?stage=document_evaluator", ['note' => ''])
            ->assertStatus(403);
    });

    test('evaluator reject returns 200 after started_at is set', function () {
        $program = srg_program('ADM-GATE-REJ2');
        $data    = srg_atEvaluatorStage('document_evaluator', $program);
        $admin   = User::factory()->create(['role_id' => RoleId::Admin->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $admin->id]);

        $this->actingAs($admin)
            ->postJson("/evaluator/reject-application/{$data['applicant']->id}?stage=document_evaluator", ['note' => ''])
            ->assertStatus(200);
    });

    test('records tag returns 403 when started_at is null', function () {
        $data  = srg_atRecordsStage();
        $admin = User::factory()->create(['role_id' => RoleId::Admin->value]);

        $this->actingAs($admin)
            ->postJson("/admin/records/tag/{$data['applicant']->id}", ['reason' => 'Admin enroll'])
            ->assertStatus(403);
    });

    test('records tag returns 200 after started_at is set', function () {
        $data  = srg_atRecordsStage();
        $admin = User::factory()->create(['role_id' => RoleId::Admin->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $admin->id]);

        $this->actingAs($admin)
            ->postJson("/admin/records/tag/{$data['applicant']->id}", ['reason' => 'Admin enroll'])
            ->assertStatus(200);
    });

});

// ── 6. SuperAdmin ─────────────────────────────────────────────────────────────

describe('SuperAdmin — Start Review gate', function () {

    test('evaluator pass returns 403 when started_at is null', function () {
        $program    = srg_program('SA-GATE-PASS');
        $data       = srg_atEvaluatorStage('document_evaluator', $program);
        $superAdmin = User::factory()->create(['role_id' => RoleId::SuperAdmin->value]);

        $this->actingAs($superAdmin)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}?stage=document_evaluator", ['note' => ''])
            ->assertStatus(403);
    });

    test('evaluator pass returns 200 after started_at is set', function () {
        $program    = srg_program('SA-GATE-PASS2');
        $data       = srg_atEvaluatorStage('document_evaluator', $program);
        $superAdmin = User::factory()->create(['role_id' => RoleId::SuperAdmin->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $superAdmin->id]);

        $this->actingAs($superAdmin)
            ->postJson("/evaluator/pass-application/{$data['applicant']->id}?stage=document_evaluator", ['note' => ''])
            ->assertStatus(200);
    });

    test('interviewer accept returns 403 when started_at is null', function () {
        $program    = srg_program('SA-GATE-INT');
        $data       = srg_atInterviewerStage($program);
        $superAdmin = User::factory()->create(['role_id' => RoleId::SuperAdmin->value]);

        $this->actingAs($superAdmin)
            ->postJson("/interviewer-dashboard/accept/{$data['applicant']->id}", ['program_id' => $program->id, 'notes' => ''])
            ->assertStatus(403);
    });

    test('interviewer accept returns 200 after started_at is set (grade override applies)', function () {
        $program    = srg_program('SA-GATE-INT2');
        $data       = srg_atInterviewerStage($program);
        $superAdmin = User::factory()->create(['role_id' => RoleId::SuperAdmin->value]);

        $data['process']->update(['started_at' => now(), 'performed_by' => $superAdmin->id]);

        $this->actingAs($superAdmin)
            ->postJson("/interviewer-dashboard/accept/{$data['applicant']->id}", ['program_id' => $program->id, 'notes' => ''])
            ->assertStatus(200);
    });

    test('records tag returns 403 when started_at is null', function () {
        $data       = srg_atRecordsStage();
        $superAdmin = User::factory()->create(['role_id' => RoleId::SuperAdmin->value]);

        $this->actingAs($superAdmin)
            ->postJson("/admin/records/tag/{$data['applicant']->id}", ['reason' => 'SA enroll'])
            ->assertStatus(403);
    });

    test('records tag returns 200 after started_at is set', function () {
        $data       = srg_atRecordsStage();
        $superAdmin = User::factory()->create(['role_id' => RoleId::SuperAdmin->value]);

        $data['process']->update(['started_at' => now(), 'reviewed_by' => $superAdmin->id]);

        $this->actingAs($superAdmin)
            ->postJson("/admin/records/tag/{$data['applicant']->id}", ['reason' => 'SA enroll'])
            ->assertStatus(200);
    });

});
