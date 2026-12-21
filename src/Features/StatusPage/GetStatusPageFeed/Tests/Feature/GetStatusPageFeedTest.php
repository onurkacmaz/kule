<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeTime();
    config(['monitoring.status_page_cache_seconds' => 0, 'site.host' => 'kule.watch']);

    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create([
        'title' => 'Acme Status',
        'slug' => 'acme',
    ]);
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'API']);
    $this->page->monitors()->attach($this->monitor->id, ['sort_order' => 0]);
});

function statusFeedDocument(string $xml): SimpleXMLElement
{
    $document = simplexml_load_string($xml);
    expect($document)->not->toBeFalse();

    return $document->children('http://www.w3.org/2005/Atom');
}

it('feed lists incidents and maintenance', function (): void {
    $incident = Incident::factory()->forMonitor($this->monitor)->create([
        'title' => 'API & <offline> 🔥',
        'started_at' => now()->subHours(3),
        'created_at' => now()->subHours(3),
        'updated_at' => now()->subHours(3),
    ]);
    IncidentUpdate::factory()->forIncident($incident)->create([
        'message' => 'Investigating <failed> requests & retries 🔍',
        'created_at' => now()->subHours(2),
        'updated_at' => now()->subHours(2),
    ]);
    $maintenance = MaintenanceWindow::factory()->forOrganization($this->organization)->create([
        'title' => 'Database upgrade',
        'description' => 'A short read-only period.',
        'created_at' => now()->subHour(),
        'updated_at' => now()->subHour(),
    ]);
    $maintenance->monitors()->attach($this->monitor->id);

    $response = $this->get('/api/v1/public/status-pages/acme/feed.atom')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/atom+xml; charset=utf-8');

    $feed = statusFeedDocument($response->getContent());
    $titles = [];
    foreach ($feed->entry as $entry) {
        $titles[] = (string) $entry->title;
    }

    expect($feed->entry)->toHaveCount(3)
        ->and($titles)->toBe([
            'Scheduled maintenance: Database upgrade',
            'API & <offline> 🔥: Investigating',
            'API & <offline> 🔥 is having issues',
        ])
        ->and((string) $feed->entry[1]->summary)->toBe('Investigating <failed> requests & retries 🔍')
        ->and((string) $feed->entry[0]->id)->toBe("tag:kule.watch,2026:maintenance:{$maintenance->id}");
});

it('unlisted monitors are not leaked', function (): void {
    $otherMonitor = Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'Internal worker']);
    Incident::factory()->forMonitor($otherMonitor)->create(['title' => 'Unlisted secret incident']);
    $maintenance = MaintenanceWindow::factory()->forOrganization($this->organization)->create(['title' => 'Unlisted secret maintenance']);
    $maintenance->monitors()->attach($otherMonitor->id);
    Incident::factory()->forMonitor($this->monitor)->create(['title' => 'Visible incident']);

    $this->get('/api/v1/public/status-pages/acme/feed.atom')
        ->assertOk()
        ->assertSee('Visible incident')
        ->assertDontSee('Unlisted secret incident')
        ->assertDontSee('Unlisted secret maintenance')
        ->assertDontSee('Internal worker');
});

it('locked page returns 404', function (): void {
    $this->page->forceFill(['password' => 'secret'])->save();
    Incident::factory()->forMonitor($this->monitor)->create(['title' => 'Private incident']);

    $this->withHeader(PublicStatusPageAccess::TOKEN_HEADER, $this->page->accessToken())
        ->get('/api/v1/public/status-pages/acme/feed.atom')
        ->assertNotFound()
        ->assertDontSee('Private incident');
});

it('unknown slug 404', function (): void {
    $this->get('/api/v1/public/status-pages/missing/feed.atom')->assertNotFound();
});

it('postmortem is included only when published', function (): void {
    $incident = Incident::factory()->forMonitor($this->monitor)->create([
        'title' => 'Database incident',
        'postmortem' => 'The draft postmortem contains sensitive details.',
        'postmortem_published_at' => null,
    ]);

    $this->get('/api/v1/public/status-pages/acme/feed.atom')
        ->assertOk()
        ->assertDontSee('The draft postmortem contains sensitive details.');

    $incident->forceFill(['postmortem_published_at' => now()])->save();

    $this->get('/api/v1/public/status-pages/acme/feed.atom')
        ->assertOk()
        ->assertSee('The draft postmortem contains sensitive details.');
});

it('localized titles', function (): void {
    $this->page->forceFill(['language' => 'tr'])->save();
    $incident = Incident::factory()->forMonitor($this->monitor)->create(['title' => null]);
    IncidentUpdate::factory()->forIncident($incident)->create(['status' => 'investigating']);
    $maintenance = MaintenanceWindow::factory()->forOrganization($this->organization)->create(['title' => 'Veritabanı yükseltmesi']);
    $maintenance->monitors()->attach($this->monitor->id);

    $this->get('/api/v1/public/status-pages/acme/feed.atom')
        ->assertOk()
        ->assertSee('API sorun yaşıyor')
        ->assertSee('API: İnceleniyor')
        ->assertSee('Planlı bakım: Veritabanı yükseltmesi');
});

it('uses custom domain links in the feed', function (): void {
    $this->page->forceFill([
        'custom_domain' => 'status.example.com',
        'custom_domain_status' => CustomDomainStatus::ACTIVE,
    ])->save();
    Incident::factory()->forMonitor($this->monitor)->create(['title' => 'Visible incident']);

    $response = $this->get('/api/v1/public/status-pages/acme/feed.atom')->assertOk();
    $feed = statusFeedDocument($response->getContent());
    $feed->registerXPathNamespace('atom', 'http://www.w3.org/2005/Atom');
    $links = collect($feed->xpath('//atom:link'))->map(fn (SimpleXMLElement $link) => (string) $link['href']);

    expect($links)->not->toBeEmpty();
    foreach ($links as $link) {
        expect($link)->toStartWith('https://status.example.com');
    }
});

function statusFeedSelfLink(string $xml): string
{
    $feed = statusFeedDocument($xml);
    $feed->registerXPathNamespace('atom', 'http://www.w3.org/2005/Atom');

    return (string) $feed->xpath('/atom:feed/atom:link[@rel="self"]')[0]['href'];
}

it('points the feed to the public frontend, not the address the api was reached on', function (): void {
    // Behind the frontend proxy the API is reached on an internal host, and only /api/backend is served publicly.
    config(['app.frontend_url' => 'https://app.example.com/']);

    $response = $this->withServerVariables(['HTTP_HOST' => 'api.internal:8081'])
        ->get('/api/v1/public/status-pages/acme/feed.atom')->assertOk();

    expect(statusFeedSelfLink($response->getContent()))
        ->toBe('https://app.example.com/api/backend/public/status-pages/acme/feed.atom');
});

it('serves the feed of a custom domain through the proxy path of the frontend', function (): void {
    $this->page->forceFill([
        'custom_domain' => 'status.example.com',
        'custom_domain_status' => CustomDomainStatus::ACTIVE,
    ])->save();

    $response = $this->get('/api/v1/public/status-pages/acme/feed.atom')->assertOk();

    expect(statusFeedSelfLink($response->getContent()))
        ->toBe('https://status.example.com/api/backend/public/status-pages/acme/feed.atom');
});

it('falls back to the api route when there is no frontend', function (): void {
    config(['app.frontend_url' => null]);

    $response = $this->get('/api/v1/public/status-pages/acme/feed.atom')->assertOk();

    expect(statusFeedSelfLink($response->getContent()))
        ->toBe(route('api.v1.public.status-pages.feed', ['slug' => 'acme']));
});

it('tags entry ids with the host of the instance', function (): void {
    config(['site.host' => 'status.example.org']);
    $maintenance = MaintenanceWindow::factory()->forOrganization($this->organization)->create(['title' => 'Database upgrade']);
    $maintenance->monitors()->attach($this->monitor->id);

    $feed = statusFeedDocument($this->get('/api/v1/public/status-pages/acme/feed.atom')->assertOk()->getContent());

    expect((string) $feed->entry[0]->id)->toBe("tag:status.example.org,2026:maintenance:{$maintenance->id}");
});
