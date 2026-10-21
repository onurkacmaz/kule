<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Notifications\MonitorDownNotification;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn (string $language = 'tr') => $this->actingAs($this->owner, 'sanctum')->withHeaders([
        'X-Organization-Id' => $this->organization->id,
        'Accept-Language' => $language,
    ]);
});

it('answers monitoring requests in the requested language', function (): void {
    ($this->api)()->getJson('/api/v1/monitors')->assertOk()->assertJsonPath('message', 'Monitörler getirildi');
    ($this->api)('en')->getJson('/api/v1/monitors')->assertOk()->assertJsonPath('message', 'Monitors fetched successfully');
});

it('translates monitoring errors', function (): void {
    $incident = Incident::factory()->forMonitor(Monitor::factory()->forOrganization($this->organization)->create())->create([
        'acknowledged_at' => now(),
    ]);

    ($this->api)()->postJson("/api/v1/incidents/{$incident->id}/acknowledge")
        ->assertStatus(409)
        ->assertJsonPath('message', 'Olay zaten üstlenilmiş.');
});

it('names monitors in the plan limit error', function (): void {
    Monitor::factory()->count(3)->forOrganization($this->organization)->create();

    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'One too many',
        'type' => 'http',
        'url' => 'https://example.com',
    ])->assertStatus(429)->assertJsonPath('message', 'monitör sınırına ulaştınız.');
});

it('writes monitor alerts in the language of each recipient', function (): void {
    Notification::fake();
    $this->owner->forceFill(['locale' => 'tr'])->save();
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Checkout']);
    $incident = Incident::factory()->forMonitor($monitor)->create(['cause' => 'HTTP 503']);

    $this->owner->notify(new MonitorDownNotification($monitor, $incident, '2026-10-21 10:46:51'));

    Notification::assertSentTo($this->owner, MonitorDownNotification::class, function ($notification, $channels, $notifiable, $locale) {
        app()->setLocale($locale);
        $mail = $notification->toMail($notifiable);

        return $locale === 'tr'
            && $mail->subject === '[Çalışmıyor] Checkout'
            && in_array('**Checkout** monitörünüz çalışmıyor.', $mail->introLines, true)
            && in_array('Neden: HTTP 503', $mail->introLines, true);
    });
});
