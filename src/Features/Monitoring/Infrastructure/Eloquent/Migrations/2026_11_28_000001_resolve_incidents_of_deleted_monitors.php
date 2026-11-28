<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Incidents that were left open when their monitor was deleted: nothing checks that
     * monitor any more, so they would stay ongoing for good. They end when it was deleted.
     */
    public function up(): void
    {
        DB::update(
            'update incidents
                set status = ?,
                    resolved_at = (select deleted_at from monitors where monitors.id = incidents.monitor_id),
                    updated_at = ?
              where status = ?
                and monitor_id in (select id from monitors where deleted_at is not null)',
            ['resolved', now(), 'open'],
        );
    }

    /**
     * The incidents were open only by neglect: there is nothing to put back.
     */
    public function down(): void {}
};
