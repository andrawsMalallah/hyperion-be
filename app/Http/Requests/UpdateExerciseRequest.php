<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An admin's edit of a catalog exercise: the same fields and messages as a new
 * submission, except the exercise may keep its own name. Access is gated by the
 * `admin` middleware on the route.
 */
class UpdateExerciseRequest extends StoreExerciseRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'name' => $this->nameRules($this->route('exercise')),
        ];
    }
}
