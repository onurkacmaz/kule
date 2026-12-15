<?php

namespace Features\Mcp\Operations;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

final class ReportExportLink
{
    public function __invoke(Organization $organization, User $actor, array $arguments): array
    {
        $data = Validator::make($arguments, [
            'format' => ['required', 'in:csv,pdf'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'tag' => ['sometimes', 'string', 'max:50'],
            'monitor' => ['sometimes', 'uuid'],
        ])->validate();

        $origin = rtrim((string) config('app.frontend_url'), '/');
        abort_if($origin === '', 503);

        return ['data' => [
            'download_url' => $origin.'/organizations/'.$organization->id.'/reports/export?'.http_build_query($data),
            'format' => $data['format'],
        ]];
    }
}
