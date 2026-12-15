<?php

namespace Features\Mcp\Resources;

final class ResourceCatalog
{
    /**
     * @return list<class-string<KuleResource>>
     */
    public static function all(): array
    {
        return [
            OrganizationResource::class,
            CapabilitiesResource::class,
            DashboardResource::class,
            MonitorsResource::class,
            MonitorResource::class,
            OpenIncidentsResource::class,
            ReportsSummaryResource::class,
            SubscriptionResource::class,
            OnCallCurrentResource::class,
        ];
    }
}
