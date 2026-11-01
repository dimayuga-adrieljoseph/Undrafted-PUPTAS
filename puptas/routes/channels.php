<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channel Authentication
|--------------------------------------------------------------------------
|
| Register the broadcast authentication route so the Echo client can
| authenticate private channel subscriptions. The 'web' and 'auth'
| middleware ensure only authenticated session users can reach this
| endpoint and that CSRF verification is applied (Requirement 11.1, 11.5).
|
*/

Broadcast::routes(['middleware' => ['web', 'auth']]);

/*
|--------------------------------------------------------------------------
| Default User Model Channel
|--------------------------------------------------------------------------
*/

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

/*
|--------------------------------------------------------------------------
| Applicant Queue Channel — role-and-stage scoped (Requirements 3.1–3.4)
|--------------------------------------------------------------------------
|
| Each staff role is mapped to exactly one stage. Admin (2) and SuperAdmin (7)
| may subscribe to any of the four recognised stages. Any unrecognised stage
| string or any unmapped role_id returns false (Requirement 3.4).
|
| Recognised stages: document_evaluator, grade_evaluator, interviewer, records
| Role mapping:
|   role_id 3  → document_evaluator
|   role_id 8  → grade_evaluator
|   role_id 4  → interviewer
|   role_id 6  → records
|   role_id 2  → all four stages (Admin)
|   role_id 7  → all four stages (SuperAdmin)
|
*/

Broadcast::channel('applicant-queue.{stage}', function ($user, string $stage): bool {
    // Unauthenticated callers are never passed a $user object by Laravel;
    // guard defensively in case the closure is reached without a user.
    if (! $user) {
        return false;
    }

    $recognisedStages = [
        'document_evaluator',
        'grade_evaluator',
        'interviewer',
        'records',
    ];

    // Reject any stage that is not in the recognised set (Requirement 3.4).
    if (! in_array($stage, $recognisedStages, true)) {
        return false;
    }

    // Map each single-stage role to its permitted stage.
    $roleToStage = [
        3 => 'document_evaluator',
        8 => 'grade_evaluator',
        4 => 'interviewer',
        6 => 'records',
    ];

    // Admin and SuperAdmin may access all recognised stages.
    $allStagesRoles = [2, 7];

    $roleId = (int) $user->role_id;

    if (in_array($roleId, $allStagesRoles, true)) {
        return true;
    }

    if (array_key_exists($roleId, $roleToStage)) {
        return $roleToStage[$roleId] === $stage;
    }

    // Any other role_id (including 0, 1, 5, 9, etc.) is denied.
    return false;
});
