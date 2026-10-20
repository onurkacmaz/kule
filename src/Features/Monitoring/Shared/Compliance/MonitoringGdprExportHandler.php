<?php

namespace Features\Monitoring\Shared\Compliance;

use Features\Compliance\GdprExport\Application\GdprExport;
use Features\Compliance\GdprExport\Application\GdprExportHandler;
use Features\Compliance\Shared\Support\UserDataExporter;

/**
 * The boilerplate's exporter is final and has no extension point, so the
 * handler is swapped in the container to append the monitoring data.
 */
class MonitoringGdprExportHandler extends GdprExportHandler
{
    public function __construct(
        UserDataExporter $exporter,
        private readonly MonitoringDataExporter $monitoringExporter,
    ) {
        parent::__construct($exporter);
    }

    public function __invoke(GdprExport $command): array
    {
        return [
            ...parent::__invoke($command),
            'monitoring' => $this->monitoringExporter->export($command->user),
        ];
    }
}
