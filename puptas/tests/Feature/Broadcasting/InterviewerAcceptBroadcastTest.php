<?php

// Feature: real-time-updates

/**
 * InterviewerDashboardController::accept() — ProgramSlotsUpdated broadcast tests
 *
 * Requirements: 4.4, 4.6, 4.7
 *
 * This file tests that:
 *  - A successful POST /interviewer-dashboard/accept/{userId} dispatches
 *    ProgramSlotsUpdated with the correct program_id and decremented slots.
 *  - A Reverb connection failure (event dispatch throws) does NOT cause the
 *    HTTP response to return a 5xx — the 200 response is still returned.
 *  - An unauthorised accept (interviewer not assigned to program) does NOT
 *    dispatch ProgramSlotsUpdated.
 *
 * ─── Setup required for a successful accept() ────────────────────────────────
 * The accept() method has the following hard dependencies:
 *  1. Authenticated user with role_id IN [2, 4, 7] (Admin/Interviewer/SuperAdmin)
 *  2. The interviewer must be assigned to the target program via program_user pivot
 *  3. An Application row for the applicant with status IN [submitted, returned, transferred]
 *  4. ApplicationProcess rows:
 *       - grade_evaluator  → status='completed', action='passed'   (prerequisite stage)
 *       - interviewer      → status='in_progress'                  (process to close)
 *  5. A Grade row for the applicant with math/science/english ≥ program requirements
 *  6. A Program row with slots > 0
 * ─────────────────────────────────────────────────────────────────────────────
 */

use App\Enums\RoleId;
use App\Events\ProgramSlotsUpdated;
use App\Models\Application;
use App\Models\ApplicationProcess;
use App\Models\Grade;
use App\Models\Program;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

// ─── Helpers ──────────────────────────────────────────────────────────────────

/**
 * Create a Program with slots > 0 and permissive grade requirements.
 */
function iab_program(int $slots = 5): Program
{
    return Program::create([
        'code'    => 'BSCS-' . uniqid(),
        'name'    => 'Bachelor of Science in Computer Science',
        'slots'   => $slots,
        'math'    => 70,
        'science' => 70,
        'english' => 70,
    ]);
}

/**
 * Create an interviewer User and attach them to the given program.
 */
function iab_interviewer(Program $program): User
{
    $interviewer = User::factory()->create(['role_id' => RoleId::Interviewer->value]);
    $interviewer->programs()->attach($program->id, ['role_id' => RoleId::Interviewer->value]);
    return $interviewer;
}

/**
 * Create a complete applicant ready for the interviewer accept action:
 *  - User account (role_id = Applicant)
 *  - Application with status='submitted' assigned to $program
 *  - grade_evaluator process completed/passed  (prerequisite)
 *  - interviewer process in_progress          (process to close)
 *  - Grade record meeting program requirements
 */
function iab_applicantAtInterviewerStage(Program $program): User
{
    $applicant = User::factory()->create(['role_id' => RoleId::Applicant->value]);

    $app = Application::create([
        'user_id'    => (string) $applicant->id,
        'program_id' => $program->id,
        'status'     => 'submitted',
    ]);

    ApplicationProcess::create([
        'application_id' => $app->id,
        'stage'          => 'document_evaluator',
        'status'         => 'completed',
        'action'         => 'passed',
    ]);

    ApplicationProcess::create([
        'application_id' => $app->id,
        'stage'          => 'grade_evaluator',
        'status'         => 'completed',
        'action'         => 'passed',
    ]);

    ApplicationProcess::create([
        'application_id' => $app->id,
        'stage'          => 'interviewer',
        'status'         => 'in_progress',
    ]);

    Grade::create([
        'user_id'     => (string) $applicant->id,
        'mathematics' => 90,
        'science'     => 90,
        'english'     => 90,
    ]);

    return $applicant;
}

// ─── Tests ────────────────────────────────────────────────────────────────────

/**
 * Requirement 4.4, 4.6 — Happy path: successful accept dispatches ProgramSlotsUpdated
 * with the correct program_id and the post-decrement slots value.
 */
test('successful accept dispatches ProgramSlotsUpdated with correct program_id and decremented slots', function () {
    Event::fake([ProgramSlotsUpdated::class]);

    $program     = iab_program(slots: 5);
    $interviewer = iab_interviewer($program);
    $applicant   = iab_applicantAtInterviewerStage($program);

    $response = $this->actingAs($interviewer)
        ->postJson("/interviewer-dashboard/accept/{$applicant->id}", [
            'program_id' => $program->id,
        ]);

    $response->assertStatus(200);

    Event::assertDispatched(
        ProgramSlotsUpdated::class,
        function (ProgramSlotsUpdated $event) use ($program): bool {
            return $event->program_id === $program->id
                && $event->slots === ($program->slots - 1);
        }
    );
});

/**
 * Requirement 4.7 — Resilience: a Reverb connection failure (event dispatch throws)
 * must NOT cause the HTTP response to return a 5xx.
 * The controller wraps the event() call in a try/catch that logs the error; the
 * enrollment transaction has already committed, so the 200 must still be returned.
 *
 * Strategy: bind a fake dispatcher that throws on ProgramSlotsUpdated, then assert
 * the response is still 200 (not 500).
 */
test('broadcast failure does not cause a 5xx response', function () {
    // Replace the event dispatcher with one that throws for ProgramSlotsUpdated.
    $originalDispatcher = app('events');

    app()->bind('events', function () use ($originalDispatcher) {
        return new class($originalDispatcher) extends \Illuminate\Events\Dispatcher {
            private $real;

            public function __construct($real)
            {
                $this->real = $real;
            }

            public function dispatch($event, $payload = [], $halt = false)
            {
                if (is_object($event) && $event instanceof ProgramSlotsUpdated) {
                    throw new \RuntimeException('Simulated Reverb connection failure');
                }
                return $this->real->dispatch($event, $payload, $halt);
            }

            // Proxy all other method calls to the real dispatcher.
            public function __call($name, $arguments)
            {
                return $this->real->$name(...$arguments);
            }
        };
    });

    $program     = iab_program(slots: 5);
    $interviewer = iab_interviewer($program);
    $applicant   = iab_applicantAtInterviewerStage($program);

    $response = $this->actingAs($interviewer)
        ->postJson("/interviewer-dashboard/accept/{$applicant->id}", [
            'program_id' => $program->id,
        ]);

    // Restore the real dispatcher after the test.
    app()->instance('events', $originalDispatcher);

    // The HTTP response must still be 200 despite the broadcast failure.
    $response->assertStatus(200);

    // Confirm the DB slot was decremented (the transaction committed successfully).
    $program->refresh();
    expect($program->slots)->toBe(4);
});

/**
 * Requirement 4.6, 4.7 — Unauthorised accept (interviewer not assigned to program)
 * returns 403 and does NOT dispatch ProgramSlotsUpdated.
 */
test('unauthorised accept returns 403 and does not dispatch ProgramSlotsUpdated', function () {
    Event::fake([ProgramSlotsUpdated::class]);

    $program    = iab_program(slots: 5);
    $applicant  = iab_applicantAtInterviewerStage($program);

    // Interviewer created WITHOUT being attached to the program.
    $unauthorisedInterviewer = User::factory()->create(['role_id' => RoleId::Interviewer->value]);

    $response = $this->actingAs($unauthorisedInterviewer)
        ->postJson("/interviewer-dashboard/accept/{$applicant->id}", [
            'program_id' => $program->id,
        ]);

    $response->assertStatus(403);

    Event::assertNotDispatched(ProgramSlotsUpdated::class);
});

/**
 * Requirement 4.4 — ProgramSlotsUpdated is dispatched exactly once per accept, not
 * on other workflow actions (start, cancel, reject).
 */
test('ProgramSlotsUpdated is dispatched exactly once on accept', function () {
    Event::fake([ProgramSlotsUpdated::class]);

    $program     = iab_program(slots: 5);
    $interviewer = iab_interviewer($program);
    $applicant   = iab_applicantAtInterviewerStage($program);

    $this->actingAs($interviewer)
        ->postJson("/interviewer-dashboard/accept/{$applicant->id}", [
            'program_id' => $program->id,
        ])
        ->assertStatus(200);

    Event::assertDispatchedTimes(ProgramSlotsUpdated::class, 1);
});
