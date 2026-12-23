<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * An edit of an existing program: every rule, message and group check a new one
 * gets, except the name is optional and each day may carry the id it already has.
 */
class UpdateProgramRequest extends StoreProgramRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'name' => 'sometimes|string|max:255',
            'days.*.id' => [
                'nullable',
                'integer',
                Rule::exists('program_days', 'id')->where('program_id', $this->route('program')?->id),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'days.*.id.exists' => 'The selected day does not belong to this program.',
        ];
    }
}
