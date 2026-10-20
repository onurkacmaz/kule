<?php

namespace Features\StatusPage\UpdateStatusPage\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\StatusPageEditor;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UpdateStatusPageHandler
{
    public function __construct(
        private readonly StatusPageEditor $editor
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(UpdateStatusPage $command): StatusPage
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()->forOrganization($command->organization->id)->findOrFail($command->statusPageId);

        return DB::transaction(fn () => $this->editor->apply($command->organization, $page, $command->data));
    }
}
