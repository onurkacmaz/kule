<?php

use App\Models\OrganizationSetting;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDelivery;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Notifications\ChannelAlertMail;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Checkout', 'url' => 'https://shop.example.com/health']);
    $this->incident = Incident::factory()->forMonitor($this->monitor)->create(['cause' => 'Unexpected HTTP status 503.']);
    $this->down = Alert::forMonitor(AlertKind::MONITOR_DOWN, $this->monitor, $this->incident, '2026-10-25 09:00:00 UTC', ['cause' => 'Unexpected HTTP status 503.']);
    $this->up = Alert::forMonitor(AlertKind::MONITOR_UP, $this->monitor, $this->incident, '2026-10-25 09:05:00 UTC', ['downtime_seconds' => 300]);
    $this->channel = fn (NotificationChannelType $type, array $config) => NotificationChannel::factory()->forOrganization($this->organization)->ofType($type, $config)->create();
    $this->deliver = fn (NotificationChannel $channel, Alert $alert) => app(AlertDelivery::class)->deliver($channel, $alert);
});

it('posts slack attachments in the severity colour', function (): void {
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);

    ($this->deliver)(($this->channel)(NotificationChannelType::SLACK, ['webhook_url' => 'https://hooks.slack.com/services/T/B/x']), $this->down);

    Http::assertSent(function (Request $request) {
        $attachment = $request['attachments'][0];

        return $request['text'] === '[Down] Checkout: Checkout is down.'
            && $attachment['color'] === '#E5484D'
            && str_contains($attachment['blocks'][0]['text']['text'], '/incidents/'.$this->incident->id.'|[Down] Checkout>*')
            && $attachment['blocks'][1]['fields'][1]['text'] === "*Cause*\nUnexpected HTTP status 503.";
    });
});

it('posts discord embeds without mentions', function (): void {
    Http::fake(['discord.com/*' => Http::response(null, 204)]);

    ($this->deliver)(($this->channel)(NotificationChannelType::DISCORD, ['webhook_url' => 'https://discord.com/api/webhooks/1/x']), $this->up);

    Http::assertSent(fn (Request $request) => $request['embeds'][0]['title'] === '[Up] Checkout'
        && $request['embeds'][0]['color'] === 0x30A46C
        && $request['embeds'][0]['fields'][2] === ['name' => 'Downtime', 'value' => '5 minutes', 'inline' => true]
        && $request['allowed_mentions'] === ['parse' => []]);
});

it('posts teams adaptive cards', function (): void {
    Http::fake(['*.webhook.office.com/*' => Http::response('1')]);

    ($this->deliver)(($this->channel)(NotificationChannelType::TEAMS, ['webhook_url' => 'https://contoso.webhook.office.com/webhookb2/x']), $this->down);

    Http::assertSent(function (Request $request) {
        $card = $request['attachments'][0]['content'];

        return $request['attachments'][0]['contentType'] === 'application/vnd.microsoft.card.adaptive'
            && $card['body'][0]['color'] === 'Attention'
            && $card['body'][2]['facts'][0] === ['title' => 'Target', 'value' => 'https://shop.example.com/health']
            && $card['actions'][0]['title'] === 'Acknowledge'
            && str_contains($card['actions'][0]['url'], '/acknowledge/'.$this->incident->id.'.')
            && $card['actions'][1]['title'] === 'View incident';
    });
});

it('sends telegram messages as escaped html', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    $this->monitor->forceFill(['name' => '<Shop & Co>'])->save();
    $alert = Alert::forMonitor(AlertKind::MONITOR_DOWN, $this->monitor, $this->incident, 'now', ['cause' => 'Timeout']);

    ($this->deliver)(($this->channel)(NotificationChannelType::TELEGRAM, ['bot_token' => '123456:'.str_repeat('T', 35), 'chat_id' => '-100200']), $alert);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/bot123456:'.str_repeat('T', 35).'/sendMessage'
        && $request['chat_id'] === '-100200'
        && $request['parse_mode'] === 'HTML'
        && str_starts_with($request['text'], '<b>[Down] &lt;Shop &amp; Co&gt;</b>'));
});

it('triggers and resolves pagerduty incidents with the same dedup key', function (): void {
    Http::fake(['events.pagerduty.com/*' => Http::response(['status' => 'success'], 202)]);
    $channel = ($this->channel)(NotificationChannelType::PAGERDUTY, ['routing_key' => str_repeat('p', 32)]);

    ($this->deliver)($channel, $this->down);
    ($this->deliver)($channel, $this->up);

    $events = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data())->all();

    expect($events[0])->toMatchArray(['routing_key' => str_repeat('p', 32), 'event_action' => 'trigger', 'dedup_key' => 'incident:'.$this->incident->id])
        ->and($events[0]['payload'])->toMatchArray(['summary' => '[Down] Checkout: Checkout is down.', 'severity' => 'critical'])
        ->and($events[1])->toBe(['routing_key' => str_repeat('p', 32), 'event_action' => 'resolve', 'dedup_key' => 'incident:'.$this->incident->id]);
});

it('creates and closes opsgenie alerts in the chosen region', function (): void {
    Http::fake(['api.eu.opsgenie.com/*' => Http::response(['result' => 'Request will be processed'], 202)]);
    $channel = ($this->channel)(NotificationChannelType::OPSGENIE, ['api_key' => str_repeat('o', 36), 'region' => 'eu']);

    ($this->deliver)($channel, $this->down);
    ($this->deliver)($channel, $this->up);

    $requests = collect(Http::recorded())->map(fn ($pair) => $pair[0]);

    expect($requests[0]->url())->toBe('https://api.eu.opsgenie.com/v2/alerts')
        ->and($requests[0]->header('Authorization'))->toBe(['GenieKey '.str_repeat('o', 36)])
        ->and($requests[0]['priority'])->toBe('P1')
        ->and($requests[0]['alias'])->toBe('incident:'.$this->incident->id)
        ->and($requests[1]->url())->toBe('https://api.eu.opsgenie.com/v2/alerts/'.rawurlencode('incident:'.$this->incident->id).'/close?identifierType=alias');
});

it('texts every number through twilio and reports the ones that failed', function (): void {
    Http::fake([
        'api.twilio.com/*' => Http::sequence()->push(['sid' => 'SM1'], 201)->push(['message' => 'Invalid number'], 400),
    ]);
    $channel = ($this->channel)(NotificationChannelType::SMS, [
        'account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => str_repeat('t', 32), 'from' => 'Kule', 'to' => ['+905551112233', '+15005550001'],
    ]);

    expect(fn () => ($this->deliver)($channel, $this->down))
        ->toThrow(ChannelDeliveryFailed::class, '+15005550001: HTTP 400');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC'.str_repeat('a', 32).'/Messages.json'
        && $request['To'] === '+905551112233'
        && $request['From'] === 'Kule'
        && str_starts_with($request['Body'], '[Down] Checkout: Checkout is down.'));
    expect($channel->fresh()->last_delivery_status)->toBe('failed');
});

it('calls every number through twilio for outages only', function (): void {
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'CA1'], 201)]);
    $channel = ($this->channel)(NotificationChannelType::VOICE, [
        'account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => str_repeat('t', 32), 'from' => '+15005550006', 'to' => ['+905551112233', '+15005550001'],
    ]);

    ($this->deliver)($channel, $this->down);
    ($this->deliver)($channel, $this->up);

    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]);
    expect($requests)->toHaveCount(2)
        ->and($requests[0]->url())->toBe('https://api.twilio.com/2010-04-01/Accounts/AC'.str_repeat('a', 32).'/Calls.json')
        ->and($requests[0]['To'])->toBe('+905551112233')
        ->and($requests[1]['To'])->toBe('+15005550001')
        ->and($requests[0]['From'])->toBe('+15005550006')
        ->and($requests[0]['Twiml'])->toContain('<Say language="en-US" voice="Polly.Joanna">Checkout is down.</Say><Pause length="1"/>');
    expect($channel->fresh()->last_delivery_status)->toBe('success');
});

it('reads voice alerts out in the organization language', function (): void {
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'CA1'], 201)]);
    OrganizationSetting::factory()->create(['organization_id' => $this->organization->id, 'locale' => 'tr']);
    $this->monitor->update(['name' => 'Ödeme & <API>']);
    $alert = Alert::forMonitor(AlertKind::MONITOR_DOWN, $this->monitor->fresh(), $this->incident, '2026-10-25 09:00:00 UTC', ['cause' => 'Timeout']);

    ($this->deliver)(($this->channel)(NotificationChannelType::VOICE, [
        'account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => str_repeat('t', 32), 'from' => '+15005550006', 'to' => ['+905551112233'],
    ]), $alert);

    Http::assertSent(fn (Request $request) => str_contains($request['Twiml'], '<Say language="tr-TR" voice="Polly.Filiz">')
        && str_contains($request['Twiml'], 'Ödeme &amp; &lt;API&gt;'));
});

it('e-mails the addresses of e-mail channels', function (): void {
    Notification::fake();

    ($this->deliver)(($this->channel)(NotificationChannelType::EMAIL, ['addresses' => ['ops@example.com', 'cto@example.com']]), $this->down);

    Notification::assertSentTo(new AnonymousNotifiable, ChannelAlertMail::class, function (ChannelAlertMail $notification, array $channels, AnonymousNotifiable $notifiable) {
        $mail = $notification->toMail($notifiable);

        return in_array($notifiable->routes['mail'], ['ops@example.com', 'cto@example.com'], true)
            && $mail->subject === '[Down] Checkout'
            && in_array('Cause: Unexpected HTTP status 503.', $mail->introLines, true)
            && $mail->actionUrl === rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/incidents/'.$this->incident->id;
    });
    Notification::assertSentTimes(ChannelAlertMail::class, 2);
});

it('refuses channel types the plan no longer includes', function (): void {
    Http::fake();
    $channel = ($this->channel)(NotificationChannelType::PAGERDUTY, ['routing_key' => str_repeat('p', 32)]);
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');

    expect(fn () => ($this->deliver)($channel, $this->down))->toThrow(ChannelDeliveryFailed::class);
    Http::assertNothingSent();
});

it('refuses webhook urls that resolve to private networks', function (): void {
    Http::fake();
    $channel = ($this->channel)(NotificationChannelType::SLACK, ['webhook_url' => 'https://127.0.0.1/services/x']);

    expect(fn () => ($this->deliver)($channel, $this->down))->toThrow(ChannelDeliveryFailed::class, 'The URL is not a public http(s) address.');
    Http::assertNothingSent();
});
