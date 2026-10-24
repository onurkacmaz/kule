<?php

namespace Features\StatusPage\SetCustomDomain\Application;

use Closure;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SetCustomDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('domain'))) {
            $this->merge(['domain' => CustomDomainName::normalize($this->input('domain'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'domain' => [
                'required',
                'string',
                'max:253',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ($problem = CustomDomainName::problem($value))) {
                        $fail(__($problem));
                    }
                },
                // One page per domain, across organizations.
                Rule::unique('status_pages', 'custom_domain')->ignore($this->route('statusPage')),
            ],
        ];
    }
}
