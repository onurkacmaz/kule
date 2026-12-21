<?php

namespace Features\Auth\Register\Application;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        if (config('auth.registration') !== 'invite-only') {
            return true;
        }

        $email = $this->input('email');

        return ! User::query()->exists()
            || (is_string($email) && Invitation::query()->open()->where('email', $email)->exists());
    }

    protected function failedAuthorization(): never
    {
        throw new AuthorizationException(__('Sign-up on this instance is by invitation only.'));
    }

    /**
     * E-mails are stored lower-cased, so they must be validated (unique rule)
     * in the same form.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => User::normalizeEmail($this->input('email'))]);
        }

        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8), 'max:255', 'confirmed'],
        ];
    }
}
