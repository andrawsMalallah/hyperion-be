<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Fixing a mistyped address from the verify screen, before the account is
 * verified. Verified accounts change their email from Profile instead.
 */
class CorrectEmailRequest extends UpdateProfileRequest
{
    public function authorize(): bool
    {
        return ! $this->user()->hasVerifiedEmail();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($this->user()->id)],
        ];
    }
}
