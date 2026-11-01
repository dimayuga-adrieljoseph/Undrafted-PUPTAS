<?php

// Feature: real-time-updates, Property 3 and Property 4

/**
 * Broadcast Event Payload Property Tests — Real-Time Updates
 *
 * Property 3: Broadcast event payload round-trips constructor arguments
 *   For any valid ApplicantQueueUpdated(stage, pipeline_status, application_id)
 *   or ProgramSlotsUpdated(program_id, slots) instance, calling broadcastWith()
 *   returns an array that contains exactly those constructor arguments with their
 *   original values — no field is dropped, renamed, or mutated.
 *
 * Property 4: Broadcast events always target their designated channel
 *   For any ApplicantQueueUpdated event constructed with stage S, calling
 *   broadcastOn() returns a PrivateChannel whose name is exactly
 *   "applicant-queue.{S}". For any ProgramSlotsUpdated event, calling
 *   broadcastOn() always returns a PrivateChannel named exactly "program-slots".
 *
 * Validates: Requirements 4.1, 4.2, 4.3, 4.4, 4.5, 4.6
 */

use App\Events\ApplicantQueueUpdated;
use App\Events\ProgramSlotsUpdated;
use Illuminate\Broadcasting\PrivateChannel;

// ---------------------------------------------------------------------------
// Property 3 & 4: ApplicantQueueUpdated — payload round-trip and channel name
//
// Tests at least 10 (stage, pipeline_status, application_id) combinations to
// verify broadcastWith() returns the exact constructor values and broadcastOn()
// returns PrivateChannel("applicant-queue.{$stage}").
// ---------------------------------------------------------------------------

// **Validates: Requirements 4.1, 4.2, 4.5**
it('Property 3 & 4: ApplicantQueueUpdated broadcastWith() round-trips all constructor arguments and broadcastOn() returns the correct PrivateChannel', function () {
    // Varied (stage, pipeline_status, application_id) tuples — at least 10
    $tuples = [
        ['document_evaluator',  'for_evaluation',    1],
        ['grade_evaluator',     'for_grading',       2],
        ['interviewer',         'for_interview',     3],
        ['records',             'interview_passed',  4],
        ['document_evaluator',  'pending',           100],
        ['grade_evaluator',     'passed',            999],
        ['interviewer',         'failed',            42],
        ['records',             'enrolled',          777],
        ['document_evaluator',  'unknown',           5000],
        ['grade_evaluator',     'for_evaluation',    1],
        ['interviewer',         'pending',           2147483647],
        ['records',             'for_grading',       10],
    ];

    $iterations = 0;

    foreach ($tuples as [$stage, $pipelineStatus, $applicationId]) {
        $event = new ApplicantQueueUpdated($stage, $pipelineStatus, $applicationId);

        // --- Property 3: payload round-trip ---
        $payload = $event->broadcastWith();

        // Exactly the expected keys — no more, no fewer
        expect(array_keys($payload))->toBe(
            ['stage', 'pipeline_status', 'application_id'],
            "broadcastWith() key order/set mismatch for stage='{$stage}'"
        );

        // Values are unchanged
        expect($payload['stage'])->toBe(
            $stage,
            "broadcastWith() 'stage' mutated for input '{$stage}'"
        );
        expect($payload['pipeline_status'])->toBe(
            $pipelineStatus,
            "broadcastWith() 'pipeline_status' mutated for input '{$pipelineStatus}'"
        );
        expect($payload['application_id'])->toBe(
            $applicationId,
            "broadcastWith() 'application_id' mutated for input {$applicationId}"
        );

        // No extra keys leaked in
        expect(count($payload))->toBe(3,
            "broadcastWith() returned ".count($payload)." keys, expected exactly 3"
        );

        // --- Property 4: correct PrivateChannel ---
        $channels = $event->broadcastOn();

        expect($channels)->toBeArray();
        expect(count($channels))->toBe(1,
            "broadcastOn() should return exactly one channel"
        );

        $channel = $channels[0];
        expect($channel)->toBeInstanceOf(PrivateChannel::class,
            "broadcastOn() should return a PrivateChannel instance"
        );

        // PrivateChannel name is "private-{name}" internally; access the
        // public $name property which holds the raw name before prefixing.
        expect($channel->name)->toBe(
            "private-applicant-queue.{$stage}",
            "Channel name mismatch for stage='{$stage}'"
        );

        $iterations++;
    }

    // Guard: at least 10 combinations were exercised
    expect($iterations)->toBeGreaterThanOrEqual(10,
        "Expected at least 10 iterations but only ran {$iterations}"
    );
})->group('property');

// ---------------------------------------------------------------------------
// Property 3 & 4 supplementary: ApplicantQueueUpdated broadcast name
//
// Assert broadcastAs() (if defined) or the default class-name convention.
// ---------------------------------------------------------------------------

// **Validates: Requirements 4.5**
it('Property 3 supplement: ApplicantQueueUpdated broadcast name matches class name convention', function () {
    $event = new ApplicantQueueUpdated('records', 'for_evaluation', 1);

    // If a custom broadcastAs() is defined, it must return 'ApplicantQueueUpdated'
    // (the short class name per Laravel convention). If not defined, the default
    // is the fully-qualified class name; either way, the short name is acceptable.
    if (method_exists($event, 'broadcastAs')) {
        $name = $event->broadcastAs();
        expect($name)->toBe('ApplicantQueueUpdated',
            "broadcastAs() should return 'ApplicantQueueUpdated'"
        );
    } else {
        // Default: fully-qualified name — just confirm the class exists and is correct
        expect(class_exists(ApplicantQueueUpdated::class))->toBeTrue();
        expect(class_basename($event))->toBe('ApplicantQueueUpdated');
    }
})->group('property');

// ---------------------------------------------------------------------------
// Property 3 & 4 spot-checks: boundary values for ApplicantQueueUpdated
// ---------------------------------------------------------------------------

// **Validates: Requirements 4.1, 4.2**
it('Property 3 & 4 spot-check: ApplicantQueueUpdated with minimum application_id = 1', function () {
    $event = new ApplicantQueueUpdated('document_evaluator', 'for_evaluation', 1);

    expect($event->broadcastWith())->toBe([
        'stage'           => 'document_evaluator',
        'pipeline_status' => 'for_evaluation',
        'application_id'  => 1,
    ]);

    $channels = $event->broadcastOn();
    expect($channels[0])->toBeInstanceOf(PrivateChannel::class);
    expect($channels[0]->name)->toBe('private-applicant-queue.document_evaluator');
})->group('property');

// **Validates: Requirements 4.1, 4.2**
it('Property 3 & 4 spot-check: ApplicantQueueUpdated with large application_id', function () {
    $event = new ApplicantQueueUpdated('grade_evaluator', 'passed', 2147483647);

    expect($event->broadcastWith())->toBe([
        'stage'           => 'grade_evaluator',
        'pipeline_status' => 'passed',
        'application_id'  => 2147483647,
    ]);

    $channels = $event->broadcastOn();
    expect($channels[0]->name)->toBe('private-applicant-queue.grade_evaluator');
})->group('property');

// ---------------------------------------------------------------------------
// Property 3 & 4: ProgramSlotsUpdated — payload round-trip and channel name
//
// Tests at least 10 (program_id, slots) pairs to verify broadcastWith() returns
// the exact constructor values and broadcastOn() returns PrivateChannel('program-slots').
// ---------------------------------------------------------------------------

// **Validates: Requirements 4.3, 4.4, 4.6**
it('Property 3 & 4: ProgramSlotsUpdated broadcastWith() round-trips all constructor arguments and broadcastOn() returns the correct PrivateChannel', function () {
    // Varied (program_id, slots) pairs — at least 10
    $pairs = [
        [1,   0],
        [2,   1],
        [3,   50],
        [4,   100],
        [5,   999],
        [10,  0],
        [100, 25],
        [500, 10],
        [999, 75],
        [1,   1],
        [2147483647, 0],
        [42,  42],
    ];

    $iterations = 0;

    foreach ($pairs as [$programId, $slots]) {
        $event = new ProgramSlotsUpdated($programId, $slots);

        // --- Property 3: payload round-trip ---
        $payload = $event->broadcastWith();

        // Exactly the expected keys — no more, no fewer
        expect(array_keys($payload))->toBe(
            ['program_id', 'slots'],
            "broadcastWith() key order/set mismatch for program_id={$programId}"
        );

        // Values are unchanged
        expect($payload['program_id'])->toBe(
            $programId,
            "broadcastWith() 'program_id' mutated for input {$programId}"
        );
        expect($payload['slots'])->toBe(
            $slots,
            "broadcastWith() 'slots' mutated for input {$slots}"
        );

        // No extra keys leaked in
        expect(count($payload))->toBe(2,
            "broadcastWith() returned ".count($payload)." keys, expected exactly 2"
        );

        // --- Property 4: correct PrivateChannel ---
        $channels = $event->broadcastOn();

        expect($channels)->toBeArray();
        expect(count($channels))->toBe(1,
            "broadcastOn() should return exactly one channel"
        );

        $channel = $channels[0];
        expect($channel)->toBeInstanceOf(PrivateChannel::class,
            "broadcastOn() should return a PrivateChannel instance"
        );

        // Channel name is always 'program-slots' regardless of program_id
        expect($channel->name)->toBe(
            'private-program-slots',
            "Channel name should always be 'private-program-slots', got '{$channel->name}'"
        );

        $iterations++;
    }

    // Guard: at least 10 combinations were exercised
    expect($iterations)->toBeGreaterThanOrEqual(10,
        "Expected at least 10 iterations but only ran {$iterations}"
    );
})->group('property');

// ---------------------------------------------------------------------------
// Property 3 & 4 spot-checks: boundary values for ProgramSlotsUpdated
// ---------------------------------------------------------------------------

// **Validates: Requirements 4.3, 4.4**
it('Property 3 & 4 spot-check: ProgramSlotsUpdated with slots = 0 (fully booked)', function () {
    $event = new ProgramSlotsUpdated(7, 0);

    expect($event->broadcastWith())->toBe([
        'program_id' => 7,
        'slots'      => 0,
    ]);

    $channels = $event->broadcastOn();
    expect($channels[0])->toBeInstanceOf(PrivateChannel::class);
    expect($channels[0]->name)->toBe('private-program-slots');
})->group('property');

// **Validates: Requirements 4.3, 4.4**
it('Property 3 & 4 spot-check: ProgramSlotsUpdated channel is always program-slots regardless of program_id', function () {
    // Try several distinct program_ids to confirm the channel never changes
    $programIds = [1, 10, 100, 1000, 99999];

    foreach ($programIds as $programId) {
        $event    = new ProgramSlotsUpdated($programId, 5);
        $channels = $event->broadcastOn();

        expect($channels[0]->name)->toBe(
            'private-program-slots',
            "Channel should be 'private-program-slots' regardless of program_id={$programId}"
        );
    }
})->group('property');

// ---------------------------------------------------------------------------
// Combined: payload is exactly the constructor args — no extra fields injected
// by traits (SerializesModels, InteractsWithSockets, etc.)
// ---------------------------------------------------------------------------

// **Validates: Requirements 4.1, 4.3**
it('broadcastWith() payload contains no extra fields beyond the declared contract', function () {
    $aqEvent  = new ApplicantQueueUpdated('interviewer', 'for_interview', 99);
    $psEvent  = new ProgramSlotsUpdated(3, 20);

    $aqPayload = $aqEvent->broadcastWith();
    $psPayload = $psEvent->broadcastWith();

    // Strict key-set check
    expect(array_keys($aqPayload))->toBe(['stage', 'pipeline_status', 'application_id'],
        'ApplicantQueueUpdated broadcastWith() must have exactly the declared keys'
    );
    expect(array_keys($psPayload))->toBe(['program_id', 'slots'],
        'ProgramSlotsUpdated broadcastWith() must have exactly the declared keys'
    );
})->group('property');
