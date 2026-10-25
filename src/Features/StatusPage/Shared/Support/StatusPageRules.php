<?php

namespace Features\StatusPage\Shared\Support;

use Illuminate\Validation\Rule;

final class StatusPageRules
{
    /**
     * The languages the public pages are written in.
     */
    public const array LANGUAGES = ['en', 'tr'];

    /**
     * Validation rules shared by the create and update requests.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $creating, ?string $ignoreId = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:255'],
            // Slugs are public addresses: unique across organizations, deleted pages included.
            'slug' => [$required, 'string', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('status_pages', 'slug')->ignore($ignoreId)],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_public' => ['sometimes', 'boolean'],
            // Null: the organization's language.
            'language' => ['sometimes', 'nullable', Rule::in(self::LANGUAGES)],
            'monitor_ids' => ['sometimes', 'array', 'max:100'],
            'monitor_ids.*' => ['required', 'uuid', 'distinct'],
            // Instead of monitor_ids: the monitors in named groups, in order.
            'groups' => ['sometimes', 'array', 'max:20', 'prohibits:monitor_ids'],
            'groups.*.name' => ['present', 'nullable', 'string', 'max:100'],
            'groups.*.monitor_ids' => ['present', 'array', 'max:100'],
            'groups.*.monitor_ids.*' => ['required', 'uuid'],
            // Null makes the page open again.
            'password' => ['sometimes', 'nullable', 'string', 'min:6', 'max:100'],
            'branding' => ['sometimes', 'nullable', 'array:logo_url,accent_color'],
            'branding.logo_url' => ['sometimes', 'nullable', 'string', 'url:https', 'max:2048'],
            'branding.accent_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ];
    }
}
