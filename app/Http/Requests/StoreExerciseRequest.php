<?php

namespace App\Http\Requests;

use App\Models\Exercise;
use App\Services\ExerciseMeasurement;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StoreExerciseRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => $this->nameRules(),
            'target_muscle_group' => 'required|string|max:255',
            'mechanics_type' => 'required|string|in:Compound,Isolation',
            'measurement_type' => ['required', 'string', Rule::in(ExerciseMeasurement::allTypes())],
        ];
    }

    /**
     * Names are unique regardless of letter case, because ProgramImporter
     * resolves them that way: "Squat" and "squat" would be one name to it.
     *
     * @return array<int, mixed>
     */
    protected function nameRules(?Exercise $current = null): array
    {
        return [
            'bail',
            'required',
            'string',
            'max:255',
            function (string $attribute, mixed $value, Closure $fail) use ($current) {
                // An edit that leaves the name alone is never blocked by it.
                if ($current?->name === $value) {
                    return;
                }

                $taken = Exercise::query()
                    ->when($current, fn ($query) => $query->whereKeyNot($current->getKey()))
                    ->where(DB::raw('lower(name)'), mb_strtolower($value))
                    ->exists();

                if ($taken) {
                    $fail('An exercise with this name already exists.');
                }
            },
        ];
    }

    /**
     * Get custom human-readable error messages.
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Please provide a name for the exercise.',
            'name.max' => 'The exercise name cannot exceed 255 characters.',
            'target_muscle_group.required' => 'Please select a target muscle group.',
            'mechanics_type.required' => 'Please select a mechanics type.',
            'mechanics_type.in' => 'Mechanics type must be either Compound or Isolation.',
            'measurement_type.required' => 'Please choose how this exercise is measured.',
            'measurement_type.in' => 'Measurement type must be weighted, bodyweight or timed.',
        ];
    }
}
