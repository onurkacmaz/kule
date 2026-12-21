<?php

namespace Features\StatusPage\GetStatusPageFeed\Application;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\AtomFeedWriter;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Features\StatusPage\Shared\Support\StatusPageCache;
use Features\StatusPage\Shared\Support\StatusPageHistory;
use Illuminate\Support\Collection;
use Infrastructure\Localization\Support\SupportedLocales;

class GetStatusPageFeedHandler
{
    private const int ENTRY_LIMIT = 50;

    public function __invoke(GetStatusPageFeed $command): string
    {
        $page = PublicStatusPageAccess::bySlug($command->slug);

        if ($page->isPrivate()) {
            PublicStatusPageAccess::notFound();
        }

        return StatusPageCache::rememberFeed($page, fn (): string => $this->render($page));
    }

    private function render(StatusPage $page): string
    {
        $organization = Organization::query()->findOrFail($page->organization_id);
        $locale = SupportedLocales::orDefault($page->language ?? (new OrganizationPreferences($organization))->locale());
        $siteUrl = $page->publicUrl();
        // Readers can only reach the public frontend, which serves the API under /api/backend. The API's own
        // route is only the address when there is no frontend, since it is reached on an internal host otherwise.
        $origin = $page->hasActiveCustomDomain() ? $siteUrl : rtrim((string) config('app.frontend_url'), '/');
        $selfUrl = $origin !== ''
            ? $origin.'/api/backend/public/status-pages/'.$page->slug.'/feed.atom'
            : route('api.v1.public.status-pages.feed', ['slug' => $page->slug]);
        $names = StatusPageHistory::monitorNames($page);
        $incidents = StatusPageHistory::incidents($page, $names)->limit(self::ENTRY_LIMIT)->get();
        $entries = $incidents->flatMap(fn (Incident $incident): array => $this->incidentEntries($incident, $names, $siteUrl, $locale));
        $maintenances = MaintenanceWindow::query()
            ->withoutOrganization()
            ->whereHas('monitors', fn ($query) => $query->withoutOrganization()->whereIn('monitors.id', $names->keys()))
            ->latest('updated_at')
            ->limit(self::ENTRY_LIMIT)
            ->get();

        foreach ($maintenances as $window) {
            $entries->push($this->maintenanceEntry($window, $siteUrl, $locale));
        }

        $entries = $entries
            ->sortByDesc(fn (array $entry): int => $entry['updated']->getTimestamp())
            ->take(self::ENTRY_LIMIT)
            ->values();

        return AtomFeedWriter::render($page->title, $selfUrl, $siteUrl, $entries);
    }

    /**
     * @param  Collection<string, string>  $names
     * @return list<array{id: string, title: string, url: string, updated: CarbonImmutable, published: ?CarbonImmutable, summary: string}>
     */
    private function incidentEntries(Incident $incident, Collection $names, string $siteUrl, string $locale): array
    {
        $name = $incident->title ?? $names[$incident->monitor_id];
        $title = $incident->resolved_at !== null
            ? __('Resolved: :name', ['name' => $name], $locale)
            : __(':name is having issues', ['name' => $name], $locale);
        $entries = [[
            'id' => $this->id('incident', $incident->id),
            'title' => $title,
            'url' => $siteUrl.'#incident-'.$incident->id,
            'updated' => CarbonImmutable::instance($incident->updated_at),
            'published' => CarbonImmutable::instance($incident->started_at),
            'summary' => $incident->postmortem_published_at !== null ? (string) $incident->postmortem : '',
        ]];

        foreach ($incident->updates as $update) {
            $entries[] = $this->updateEntry($update, $name, $siteUrl, $locale);
        }

        return $entries;
    }

    /**
     * @return array{id: string, title: string, url: string, updated: CarbonImmutable, published: ?CarbonImmutable, summary: string}
     */
    private function updateEntry(IncidentUpdate $update, string $incidentName, string $siteUrl, string $locale): array
    {
        return [
            'id' => $this->id('incident-update', $update->id),
            'title' => __(':name: :status', [
                'name' => $incidentName,
                'status' => __(ucfirst($update->status->value), [], $locale),
            ], $locale),
            'url' => $siteUrl.'#incident-update-'.$update->id,
            'updated' => CarbonImmutable::instance($update->updated_at),
            'published' => CarbonImmutable::instance($update->created_at),
            'summary' => $update->message,
        ];
    }

    /**
     * @return array{id: string, title: string, url: string, updated: CarbonImmutable, published: ?CarbonImmutable, summary: string}
     */
    private function maintenanceEntry(MaintenanceWindow $window, string $siteUrl, string $locale): array
    {
        return [
            'id' => $this->id('maintenance', $window->id),
            'title' => __('Scheduled maintenance: :title', ['title' => $window->title], $locale),
            'url' => $siteUrl.'#maintenance-'.$window->id,
            'updated' => CarbonImmutable::instance($window->updated_at),
            'published' => CarbonImmutable::instance($window->created_at),
            'summary' => (string) $window->description,
        ];
    }

    private function id(string $type, string $id): string
    {
        return 'tag:'.config('site.host').",2026:{$type}:{$id}";
    }
}
