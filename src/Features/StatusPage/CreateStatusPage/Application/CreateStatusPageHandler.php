<?php

namespace Features\StatusPage\CreateStatusPage\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\StatusPageEditor;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreateStatusPageHandler
{
    public function __construct(
        private readonly StatusPageEditor $editor
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(CreateStatusPage $command): StatusPage
    {
        return DB::transaction(fn () => $this->editor->apply($command->organization, new StatusPage, $command->data));
    }
}
