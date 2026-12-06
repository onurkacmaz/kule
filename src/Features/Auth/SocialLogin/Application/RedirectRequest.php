<?php

namespace Features\Auth\SocialLogin\Application;

use Features\Auth\SocialLogin\Infrastructure\SocialProviders;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RedirectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Only callbacks listed in config('social.redirect_uris'), so a code is never sent elsewhere.
            'redirect_uri' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail) {
                if (! app(SocialProviders::class)->isAllowedRedirectUri((string) $value)) {
                    $fail(__('This redirect URI is not allowed.'));
                }
            }],
            'intent' => ['sometimes', 'string', Rule::in(['login', 'connect'])],
        ];
    }

    public function intent(): string
    {
        return (string) $this->input('intent', 'login');
    }
}
