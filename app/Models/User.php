<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'is_admin'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
        ];
    }

    /**
     * Save pending changes. A changed email address is unproven, so it has to be
     * verified like one given at sign-up: the app closes until it is.
     */
    public function saveAndReverifyEmail(): void
    {
        $emailChanged = $this->isDirty('email');
        if ($emailChanged) {
            $this->email_verified_at = null;
        }

        $this->save();

        if ($emailChanged) {
            $this->sendEmailVerificationNotification();
        }
    }

    public function programs()
    {
        return $this->hasMany(Program::class);
    }

    public function workoutLogs()
    {
        return $this->hasMany(WorkoutLog::class);
    }

    public function settings()
    {
        return $this->hasOne(UserSetting::class);
    }

    public function bodyMetrics()
    {
        return $this->hasMany(BodyMetric::class);
    }
}
