<?php

namespace App\Http\Requests;

use App\Models\Agent;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(Agent::class)->ignore($this->user()->id),
            ],
            // Named as the sender in every text and on the consent wording (CASL).
            'brokerage_name' => ['required', 'string', 'max:255'],
            'brokerage_address' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            // Shown to visitors as a button, so https only.
            'google_review_url' => ['nullable', 'url:https', 'max:2000'],
        ];
    }
}
