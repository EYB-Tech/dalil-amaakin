<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:255'], // email or phone
            'password' => ['required', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ];
    }
}
