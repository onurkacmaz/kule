<?php

namespace Features\StatusPage\Shared\Listeners;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Monitoring\Shared\Events\SuppressedOutageReleased;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPageSubscriber;
use Features\StatusPage\Shared\Jobs\DeliverSubscriberWebhookJob;
use Features\StatusPage\Shared\Notifications\StatusPageUpdateMail;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Infrastructure\Localization\Support\SupportedLocales;

/**
 * Tells the confirmed subscribers of the public status pages showing the
 * monitors concerned, by e-mail or webhook, in the page's language.
 */
class NotifyStatusPageSubscribers
{
    public function subscribe(Dispatcher $events): array
    {
        return [
            MonitorWentDown::class => 'handleDown',
            MonitorRecovered::class => 'handleRecovered',
            SuppressedOutageReleased::class => 'handleReleased',
        ];
    }

    public function handleDown(MonitorWentDown $event): void
    {
        // A flapping monitor is announced once it settles down.
        if ($event->incident->suppressed_reason === 'flapping') {
            return;
        }

        $this->notify([$event->monitor->id], fn (string $locale, OrganizationPreferences $preferences) => [
            __(':name is having issues', ['name' => $this->title($event->incident, $event->monitor)], $locale),
            [
                __('We are looking into an issue affecting :monitor.', ['monitor' => $event->monitor->name], $locale),
                __('Started at: :time', ['time' => $preferences->formatDateTime($event->incident->started_at)], $locale),
            ],
        ]);
    }

    public function handleRecovered(MonitorRecovered $event): void
    {
        if (! $event->incident || $event->incident->suppressed_reason === 'flapping') {
            return;
        }

        $this->notify([$event->monitor->id], fn (string $locale, OrganizationPreferences $preferences) => [
            __('Resolved: :name', ['name' => $this->title($event->incident, $event->monitor)], $locale),
            [
                __(':monitor is operational again.', ['monitor' => $event->monitor->name], $locale),
                __('Recovered at: :time', ['time' => $preferences->formatDateTime($event->incident->resolved_at ?? now())], $locale),
            ],
        ]);
    }

    public function handleReleased(SuppressedOutageReleased $event): void
    {
        $this->handleDown(new MonitorWentDown($event->monitor, $event->incident));
    }

    public function handleUpdate(IncidentUpdate $update): void
    {
        $incident = Incident::query()->withoutOrganization()->find($update->incident_id);
        $monitor = $incident ? Monitor::query()->withoutOrganization()->withTrashed()->find($incident->monitor_id) : null;

        if (! $incident || ! $monitor) {
            return;
        }

        $this->notify([$monitor->id], fn (string $locale) => [
            __(':name: :status', [
                'name' => $this->title($incident, $monitor),
                'status' => __(ucfirst($update->status->value), [], $locale),
            ], $locale),
            [$update->message],
        ]);
    }

    public function handleMaintenance(MaintenanceWindow $window): void
    {
        $monitorIds = $window->monitors()->withoutOrganization()->pluck('monitors.id')->all();

        $this->notify($monitorIds, fn (string $locale, OrganizationPreferences $preferences) => [
            __('Scheduled maintenance: :title', ['title' => $window->title], $locale),
            array_values(array_filter([
                __('From :start to :end.', ['start' => $preferences->formatDateTime($window->starts_at), 'end' => $preferences->formatDateTime($window->ends_at)], $locale),
                $window->description,
            ])),
        ]);
    }

    /**
     * @param  list<string>  $monitorIds
     * @param  callable(string, OrganizationPreferences): array{0: string, 1: list<string>}  $message
     */
    private function notify(array $monitorIds, callable $message): void
    {
        $this->pages($monitorIds)->each(function (StatusPage $page) use ($message): void {
            $organization = Organization::query()->find($page->organization_id);

            if (! $organization || ! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_SUBSCRIBERS)) {
                return;
            }

            $preferences = new OrganizationPreferences($organization);
            $locale = SupportedLocales::orDefault($page->language ?? $preferences->locale());
            [$subject, $lines] = $message($locale, $preferences);

            StatusPageSubscriber::query()
                ->where('status_page_id', $page->id)
                ->whereNotNull('confirmed_at')
                ->each(fn (StatusPageSubscriber $subscriber) => $subscriber->channel === 'email'
                    ? Notification::route('mail', $subscriber->email)
                        ->notify((new StatusPageUpdateMail($page, $subject, $lines, $subscriber->token))->locale($locale))
                    : DeliverSubscriberWebhookJob::dispatch($subscriber->id, $subject, $lines));
        });
    }

    /**
     * @param  list<string>  $monitorIds
     * @return Collection<int, StatusPage>
     */
    private function pages(array $monitorIds): Collection
    {
        return StatusPage::query()
            ->withoutOrganization()
            ->where('is_public', true)
            ->whereHas('monitors', fn ($query) => $query->withoutOrganization()->whereIn('monitors.id', $monitorIds))
            ->get();
    }

    private function title(Incident $incident, Monitor $monitor): string
    {
        return $incident->title ?? $monitor->name;
    }
}
