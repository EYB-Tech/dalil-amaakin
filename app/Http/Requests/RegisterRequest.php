<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone')) && $this->input('phone') !== '') {
            $this->merge(['phone' => Phone::normalize($this->input('phone')) ?? $this->input('phone')]);
        }
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['nullable', 'required_without:phone', 'email:rfc', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'required_without:email', 'regex:/^\+201[0125]\d{8}$/', 'unique:users,phone'],
            'password' => ['required', 'string', Password::min(10)->letters()->numbers()->max(128)],
            'account_type' => ['sometimes', Rule::in(array_map(fn (UserRole $r) => $r->value, UserRole::selfAssignable()))],
            'business_name' => ['nullable', 'string', 'max:160'],
        ];
    }

    public function messages(): array
    {
        return ['phone.regex' => 'The phone must be an Egyptian mobile number.'];
    }
}
