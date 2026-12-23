<?php

namespace App\Http\Controllers;

use App\Http\Requests\RejectExerciseRequest;
use App\Http\Requests\UpdateExerciseRequest;
use App\Http\Resources\ExerciseResource;
use App\Models\Exercise;
use App\Models\SetLog;
use App\Notifications\ExerciseApproved;
use App\Notifications\ExerciseRejected;
use App\Notifications\ExerciseUpdated;
use Illuminate\Http\Request;

class AdminExerciseController extends Controller
{
    /**
     * All exercises for the admin dashboard, newest first, with optional
     * filters: status, target_muscle_group, name search, and contributor.
     */
    public function index(Request $request)
    {
        $query = Exercise::query()->with('contributor:id,name');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($muscleGroup = $request->query('target_muscle_group')) {
            $query->where('target_muscle_group', $muscleGroup);
        }

        if ($search = $request->query('search')) {
            $query->whereLike('name', '%'.$search.'%');
        }

        if ($createdBy = $request->query('created_by')) {
            $query->where('created_by', $createdBy);
        }

        // id is a deterministic tiebreaker: many seeded rows share the same
        // created_at, and without it LIMIT/OFFSET pagination is unstable and can
        // repeat/skip rows across pages.
        $query->orderByDesc('created_at')->orderByDesc('id');

        return ExerciseResource::collection($query->paginate(30)->withQueryString());
    }

    /**
     * The pending-review queue: contributions awaiting a decision, oldest first
     * so the longest-waiting submission is reviewed first.
     */
    public function pending(Request $request)
    {
        $query = Exercise::query()
            ->with('contributor:id,name')
            ->where('status', 'pending')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc');

        return ExerciseResource::collection($query->paginate(30));
    }

    /**
     * Correct an exercise's catalog details and tell its contributor what changed.
     * The contributor and review status are not editable here.
     *
     * The measurement type is locked once sets are logged against the exercise:
     * stats and history read the type from the exercise, not the set, so changing
     * it would silently reinterpret everyone's past sets.
     */
    public function update(UpdateExerciseRequest $request, Exercise $exercise)
    {
        $exercise->fill($request->validated());

        if ($exercise->isDirty('measurement_type') && SetLog::where('exercise_id', $exercise->id)->exists()) {
            abort(422, 'Sets have already been logged for this exercise, so how it is measured can no longer be changed.');
        }

        $changes = [];
        foreach ($exercise->getDirty() as $field => $newValue) {
            $changes[$field] = [$exercise->getOriginal($field), $newValue];
        }

        if ($changes !== []) {
            $exercise->save();
            $exercise->contributor?->notify(new ExerciseUpdated($exercise, $changes));
        }

        return new ExerciseResource($exercise->load('contributor:id,name'));
    }

    /**
     * Approve a pending contribution and notify its contributor.
     */
    public function approve(Request $request, Exercise $exercise)
    {
        $exercise->update([
            'status' => 'approved',
            'rejection_reason' => null,
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ]);

        // De-identified/seeded rows have no contributor to notify.
        $exercise->contributor?->notify(new ExerciseApproved($exercise));

        return new ExerciseResource($exercise->load('contributor:id,name'));
    }

    /**
     * Reject a pending contribution (with an optional reason) and notify its
     * contributor.
     *
     * An already-APPROVED exercise cannot be rejected: it's a shared catalog row
     * that other members' programs may already reference, and flipping it out of
     * the catalog would break their program's export/import (a file naming it
     * would no longer resolve — see ProgramImporter). Re-rejecting an already
     * rejected one is allowed, so a reason can still be corrected.
     */
    public function reject(RejectExerciseRequest $request, Exercise $exercise)
    {
        if ($exercise->status === 'approved') {
            abort(422, 'This exercise is already approved and in the shared catalog, so it can no longer be rejected.');
        }

        $exercise->update([
            'status' => 'rejected',
            'rejection_reason' => $request->validated('reason'),
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ]);

        $exercise->contributor?->notify(new ExerciseRejected($exercise));

        return new ExerciseResource($exercise->load('contributor:id,name'));
    }
}
