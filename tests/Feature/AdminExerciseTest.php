<?php

namespace Tests\Feature;

use App\Models\Exercise;
use App\Models\User;
use App\Notifications\ExerciseApproved;
use App\Notifications\ExerciseRejected;
use App\Notifications\ExerciseUpdated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Tests\TestCase;

class AdminExerciseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Passport's auth:api guard loads the OAuth signing keys when it
        // resolves — even under Passport::actingAs(). This class sorts before
        // AuthTest (which generates them in CI), so provision them here too when
        // the key files are missing, or these tests fail with "Invalid key
        // supplied" on a fresh CI checkout.
        if (! file_exists(storage_path('oauth-private.key'))) {
            $this->artisan('passport:keys');
        }
    }

    private function pendingExercise(User $contributor, string $name = 'My Special Curl'): Exercise
    {
        return Exercise::create([
            'name' => $name,
            'target_muscle_group' => 'Biceps',
            'mechanics_type' => 'Isolation',
            'created_by' => $contributor->id,
            'status' => 'pending',
        ]);
    }

    public function test_non_admin_cannot_access_admin_routes()
    {
        $user = User::factory()->create();
        Passport::actingAs($user);

        $this->getJson('/api/admin/exercises')->assertStatus(403);
        $this->getJson('/api/admin/exercises/pending')->assertStatus(403);
    }

    public function test_admin_can_list_all_exercises_with_filters()
    {
        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();

        Exercise::create(['name' => 'Barbell Squat', 'target_muscle_group' => 'Legs', 'mechanics_type' => 'Compound', 'status' => 'approved']);
        Exercise::create(['name' => 'Bench Press', 'target_muscle_group' => 'Chest', 'mechanics_type' => 'Compound', 'status' => 'approved']);
        $this->pendingExercise($contributor);

        Passport::actingAs($admin);

        // Unfiltered lists everything.
        $this->getJson('/api/admin/exercises')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');

        // Status filter.
        $this->getJson('/api/admin/exercises?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'My Special Curl')
            ->assertJsonPath('data.0.contributor.name', $contributor->name);

        // Muscle-group filter.
        $this->getJson('/api/admin/exercises?target_muscle_group=Chest')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bench Press');

        // Name search.
        $this->getJson('/api/admin/exercises?search=squat')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Barbell Squat');

        // Contributor filter.
        $this->getJson('/api/admin/exercises?created_by='.$contributor->id)
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'My Special Curl');
    }

    public function test_admin_pending_queue_only_returns_pending()
    {
        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();

        $this->pendingExercise($contributor);
        Exercise::create(['name' => 'Approved One', 'target_muscle_group' => 'Back', 'mechanics_type' => 'Compound', 'status' => 'approved']);

        Passport::actingAs($admin);

        $this->getJson('/api/admin/exercises/pending')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'pending');
    }

    public function test_admin_can_approve_and_contributor_is_notified()
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();
        $exercise = $this->pendingExercise($contributor);

        Passport::actingAs($admin);

        $this->postJson('/api/admin/exercises/'.$exercise->id.'/approve')
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'status' => 'approved',
            'reviewed_by' => $admin->id,
        ]);

        Notification::assertSentTo($contributor, ExerciseApproved::class);
    }

    public function test_admin_can_reject_with_reason_and_contributor_is_notified()
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();
        $exercise = $this->pendingExercise($contributor);

        Passport::actingAs($admin);

        $this->postJson('/api/admin/exercises/'.$exercise->id.'/reject', [
            'reason' => 'Duplicate of Barbell Curl.',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Duplicate of Barbell Curl.');

        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'status' => 'rejected',
            'rejection_reason' => 'Duplicate of Barbell Curl.',
            'reviewed_by' => $admin->id,
        ]);

        Notification::assertSentTo($contributor, ExerciseRejected::class);
    }

    /**
     * Once approved, an exercise is a shared catalog row other members' programs
     * may reference — flipping it to rejected would pull it out of the catalog
     * and break export/import for every program using it (ProgramImporter
     * resolves names against approved rows only).
     */
    public function test_an_approved_exercise_cannot_be_rejected()
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();
        $exercise = $this->pendingExercise($contributor);
        $exercise->update(['status' => 'approved']);

        Passport::actingAs($admin);

        $this->postJson('/api/admin/exercises/'.$exercise->id.'/reject', [
            'reason' => 'Changed my mind.',
        ])->assertStatus(422);

        $this->assertDatabaseHas('exercises', ['id' => $exercise->id, 'status' => 'approved']);
        Notification::assertNothingSent();
    }

    public function test_a_rejected_exercise_can_be_rejected_again_to_fix_the_reason()
    {
        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();
        $exercise = $this->pendingExercise($contributor);

        Passport::actingAs($admin);

        $this->postJson('/api/admin/exercises/'.$exercise->id.'/reject', ['reason' => 'Typo here.'])
            ->assertStatus(200);
        $this->postJson('/api/admin/exercises/'.$exercise->id.'/reject', ['reason' => 'Duplicate of Barbell Curl.'])
            ->assertStatus(200)
            ->assertJsonPath('data.rejection_reason', 'Duplicate of Barbell Curl.');
    }

    public function test_reject_reason_is_optional_but_capped()
    {
        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();
        $exercise = $this->pendingExercise($contributor);

        Passport::actingAs($admin);

        // Blank reason is allowed.
        $this->postJson('/api/admin/exercises/'.$exercise->id.'/reject')
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');

        // Over-long reason is rejected.
        $second = $this->pendingExercise($contributor, 'Another Curl');
        $this->postJson('/api/admin/exercises/'.$second->id.'/reject', [
            'reason' => str_repeat('a', 501),
        ])->assertStatus(422);
    }

    public function test_contributor_can_list_their_own_exercises_across_statuses()
    {
        $contributor = User::factory()->create();
        $other = User::factory()->create();

        Exercise::create(['name' => 'Mine Pending', 'target_muscle_group' => 'Biceps', 'mechanics_type' => 'Isolation', 'created_by' => $contributor->id, 'status' => 'pending']);
        Exercise::create(['name' => 'Mine Rejected', 'target_muscle_group' => 'Biceps', 'mechanics_type' => 'Isolation', 'created_by' => $contributor->id, 'status' => 'rejected', 'rejection_reason' => 'Nope']);
        Exercise::create(['name' => 'Someone Elses', 'target_muscle_group' => 'Legs', 'mechanics_type' => 'Compound', 'created_by' => $other->id, 'status' => 'pending']);

        Passport::actingAs($contributor);

        $this->getJson('/api/exercises/mine')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        // Search narrows to one and exposes the rejection reason.
        $this->getJson('/api/exercises/mine?search=Rejected')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.rejection_reason', 'Nope');

        // Status filter narrows to only the requested state.
        $this->getJson('/api/exercises/mine?status=rejected')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Mine Rejected');

        $this->getJson('/api/exercises/mine?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Mine Pending');
    }

    private function approvedExercise(?User $contributor = null, string $name = 'Cable Curl'): Exercise
    {
        return Exercise::create([
            'name' => $name,
            'target_muscle_group' => 'Biceps',
            'mechanics_type' => 'Isolation',
            'measurement_type' => 'weighted',
            'created_by' => $contributor?->id,
            'status' => 'approved',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(array $overrides = []): array
    {
        return [
            'name' => 'Cable Curl',
            'target_muscle_group' => 'Biceps',
            'mechanics_type' => 'Isolation',
            'measurement_type' => 'weighted',
            ...$overrides,
        ];
    }

    private function logSetFor(Exercise $exercise): void
    {
        $log = User::factory()->create()->workoutLogs()->create(['date_timestamp' => now()]);
        $log->sets()->create(['exercise_id' => $exercise->id, 'weight' => 20, 'reps' => 8, 'set_order' => 0]);
    }

    public function test_admin_can_edit_an_exercise_and_the_contributor_is_emailed_what_changed()
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $contributor = User::factory()->create();
        $exercise = $this->approvedExercise($contributor);

        Passport::actingAs($admin);

        $this->putJson('/api/admin/exercises/'.$exercise->id, $this->editPayload([
            'name' => 'Rope Curl',
            'target_muscle_group' => 'Forearms',
            'mechanics_type' => 'Compound',
            'measurement_type' => 'bodyweight',
            // Neither of these is editable, so both must be ignored.
            'created_by' => $admin->id,
            'status' => 'rejected',
        ]))->assertStatus(200)
            ->assertJsonPath('data.name', 'Rope Curl')
            ->assertJsonPath('data.contributor.id', $contributor->id);

        $this->assertDatabaseHas('exercises', [
            'id' => $exercise->id,
            'name' => 'Rope Curl',
            'target_muscle_group' => 'Forearms',
            'mechanics_type' => 'Compound',
            'measurement_type' => 'bodyweight',
            'created_by' => $contributor->id,
            'status' => 'approved',
        ]);

        Notification::assertSentTo($contributor, ExerciseUpdated::class, function (ExerciseUpdated $notification) use ($contributor) {
            $lines = $notification->toMail($contributor)->introLines;

            return in_array('Name: Cable Curl → Rope Curl', $lines, true)
                && in_array('Muscle group: Biceps → Forearms', $lines, true)
                && in_array('Mechanics: Isolation → Compound', $lines, true)
                && in_array('Measured: weighted → bodyweight', $lines, true);
        });
    }

    public function test_saving_an_exercise_without_changes_sends_no_email()
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $exercise = $this->approvedExercise(User::factory()->create());

        Passport::actingAs($admin);

        $this->putJson('/api/admin/exercises/'.$exercise->id, $this->editPayload())->assertStatus(200);

        Notification::assertNothingSent();
    }

    public function test_editing_an_exercise_without_a_contributor_sends_no_email()
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $exercise = $this->approvedExercise();

        Passport::actingAs($admin);

        $this->putJson('/api/admin/exercises/'.$exercise->id, $this->editPayload(['name' => 'Rope Curl']))
            ->assertStatus(200);

        Notification::assertNothingSent();
    }

    public function test_an_exercise_cannot_be_renamed_to_a_name_already_taken()
    {
        $admin = User::factory()->admin()->create();
        $exercise = $this->approvedExercise();
        $this->approvedExercise(null, 'Hammer Curl');

        Passport::actingAs($admin);

        $this->putJson('/api/admin/exercises/'.$exercise->id, $this->editPayload(['name' => 'Hammer Curl']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    /**
     * Stats and history read the exercise's type, so retyping one with history
     * would silently reinterpret everyone's past sets.
     */
    public function test_measurement_is_locked_once_sets_are_logged_but_other_fields_stay_editable()
    {
        $admin = User::factory()->admin()->create();
        $exercise = $this->approvedExercise();
        $this->logSetFor($exercise);

        Passport::actingAs($admin);

        $this->putJson('/api/admin/exercises/'.$exercise->id, $this->editPayload(['measurement_type' => 'timed']))
            ->assertStatus(422);
        $this->assertDatabaseHas('exercises', ['id' => $exercise->id, 'measurement_type' => 'weighted']);

        $this->putJson('/api/admin/exercises/'.$exercise->id, $this->editPayload(['name' => 'Rope Curl']))
            ->assertStatus(200);
        $this->assertDatabaseHas('exercises', ['id' => $exercise->id, 'name' => 'Rope Curl']);
    }

    public function test_non_admin_cannot_edit_an_exercise()
    {
        $exercise = $this->approvedExercise();

        Passport::actingAs(User::factory()->create());

        $this->putJson('/api/admin/exercises/'.$exercise->id, $this->editPayload(['name' => 'Rope Curl']))
            ->assertStatus(403);
        $this->assertDatabaseHas('exercises', ['id' => $exercise->id, 'name' => 'Cable Curl']);
    }
}
