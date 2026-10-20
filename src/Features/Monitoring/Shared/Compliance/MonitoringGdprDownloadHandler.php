<?php

namespace Features\Monitoring\Shared\Compliance;

use Features\Compliance\GdprDownload\Application\GdprDownload;
use Features\Compliance\GdprDownload\Application\GdprDownloadHandler;
use Features\Compliance\Shared\Support\UserDataExporter;

/**
 * See MonitoringGdprExportHandler.
 */
class MonitoringGdprDownloadHandler extends GdprDownloadHandler
{
    public function __construct(
        UserDataExporter $exporter,
        private readonly MonitoringDataExporter $monitoringExporter,
    ) {
        parent::__construct($exporter);
    }

    public function __invoke(GdprDownload $command): array
    {
        return [
            ...parent::__invoke($command),
            'monitoring' => $this->monitoringExporter->export($command->user),
        ];
    }
}
