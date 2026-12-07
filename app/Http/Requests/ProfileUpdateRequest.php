<?php

namespace App\Http\Requests;

use App\Models\User;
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
        $user = $this->user();
        $isOwner = $user?->isVenueOwner() ?? false;
        $isOwnerBusinessSubmit = $isOwner && $this->has('business_name') && ! $this->has('email');

        $phoneRule = $isOwner
            ? [
                $this->has('business_name') ? 'required' : 'nullable',
                'string',
                'max:30',
                'regex:/^\+?[0-9][0-9 ()-]{7,29}$/',
                'regex:/^(?:\D*\d){8,}\D*$/',
            ]
            : ['nullable', 'string', 'max:30', 'regex:/^01[3-9]\d{8}$/'];

        return [
            'name' => [$isOwnerBusinessSubmit ? 'sometimes' : 'required', 'string', 'max:255'],
            'email' => [
                $isOwnerBusinessSubmit ? 'sometimes' : 'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($user->id),
            ],
            'phone' => $phoneRule,
            'gender' => ['nullable', 'in:female,male,other'],
            'city' => ['nullable', 'string', 'max:60'],
            'telegram_chat_id' => ['nullable', 'regex:/^-?\d{5,20}$/'],
            'is_adult_confirmed' => ['nullable', 'boolean'],
        ];
    }
}
