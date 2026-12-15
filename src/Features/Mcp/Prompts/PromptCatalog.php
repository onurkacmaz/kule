<?php

namespace Features\Mcp\Prompts;

final class PromptCatalog
{
    /**
     * @return list<class-string<KulePrompt>>
     */
    public static function all(): array
    {
        return [
            DailyHealthCheckPrompt::class,
            WeeklyReliabilityReportPrompt::class,
            MonthlySlaReviewPrompt::class,
            InvestigateIncidentPrompt::class,
            AnalyzePerformancePrompt::class,
            PreparePostmortemPrompt::class,
            AuditMonitoringCoveragePrompt::class,
            VerifyDeploymentPrompt::class,
            ReviewAlertingConfigurationPrompt::class,
        ];
    }
}
