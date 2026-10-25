<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->startOfHour());
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->alice = MonitoringFixtures::member($this->organization);
    $this->bob = MonitoringFixtures::member($this->organization);
    $this->carol = MonitoringFixtures::member($this->organization);
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
    // Daily shifts: Alice today, Bob tomorrow, then Alice again.
    $this->schedule = OnCallSchedule::query()->create([
        'organization_id' => $this->organization->id, 'name' => 'Primary', 'rotation' => 'daily',
        'starts_at' => now()->subHours(2), 'participants' => [$this->alice->id, $this->bob->id],
    ]);
    $this->overrides = "/api/v1/on-call-schedules/{$this->schedule->id}/overrides";
});

it('puts someone else on call for part of the shifts', function (): void {
    expect($this->schedule->currentUserId())->toBe($this->alice->id);

    // Carol covers the last two hours of Alice's shift and the first two of Bob's.
    $response = ($this->api)()->postJson($this->overrides, [
        'user_id' => $this->carol->id, 'starts_at' => now()->addHours(20)->toIso8601String(), 'ends_at' => now()->addHours(24)->toIso8601String(), 'note' => 'Swap',
    ])->assertCreated()
        ->assertJsonPath('data.overrides.0.user_id', $this->carol->id)
        ->assertJsonPath('data.overrides.0.note', 'Swap');

    $shifts = collect($response->json('data.shifts'))->take(4)->map(fn (array $shift) => [$shift['user_id'], $shift['override_id'] !== null])->all();
    expect($shifts)->toBe([[$this->alice->id, false], [$this->carol->id, true], [$this->bob->id, false], [$this->alice->id, false]])
        ->and($response->json('data.shifts.1.starts_at'))->toBe(now()->addHours(20)->toIso8601String())
        ->and($response->json('data.shifts.2.starts_at'))->toBe(now()->addHours(24)->toIso8601String());

    $this->travel(21)->hours();
    expect($this->schedule->fresh()->currentUserId())->toBe($this->carol->id);
    $this->travel(4)->hours();
    expect($this->schedule->fresh()->currentUserId())->toBe($this->bob->id);
});

it('takes over the shift running now', function (): void {
    $id = ($this->api)()->postJson($this->overrides, [
        'user_id' => $this->bob->id, 'starts_at' => now()->subHour()->toIso8601String(), 'ends_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()
        ->assertJsonPath('data.shifts.0.user_id', $this->bob->id)
        ->assertJsonPath('data.shifts.1.user_id', $this->alice->id)
        ->json('data.overrides.0.id');

    expect($this->schedule->fresh()->currentUserId())->toBe($this->bob->id);

    ($this->api)()->deleteJson("{$this->overrides}/{$id}")->assertNoContent();
    expect($this->schedule->fresh()->currentUserId())->toBe($this->alice->id);
});

it('validates overrides', function (): void {
    $at = fn (int $hours) => now()->addHours($hours)->toIso8601String();

    ($this->api)()->postJson($this->overrides, ['user_id' => $this->carol->id, 'starts_at' => $at(5), 'ends_at' => $at(4)])
        ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    ($this->api)()->postJson($this->overrides, ['user_id' => $this->carol->id, 'starts_at' => $at(-5), 'ends_at' => $at(-1)])
        ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    ($this->api)()->postJson($this->overrides, ['user_id' => $this->carol->id, 'starts_at' => $at(1), 'ends_at' => $at(24 * 100)])
        ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
    ($this->api)()->postJson($this->overrides, ['user_id' => MonitoringFixtures::member(MonitoringFixtures::organization()[1])->id, 'starts_at' => $at(1), 'ends_at' => $at(2)])
        ->assertUnprocessable()->assertJsonValidationErrors('user_id');

    ($this->api)()->postJson($this->overrides, ['user_id' => $this->carol->id, 'starts_at' => $at(1), 'ends_at' => $at(5)])->assertCreated();
    ($this->api)()->postJson($this->overrides, ['user_id' => $this->bob->id, 'starts_at' => $at(4), 'ends_at' => $at(6)])
        ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    ($this->api)()->postJson($this->overrides, ['user_id' => $this->bob->id, 'starts_at' => $at(5), 'ends_at' => $at(6)])->assertCreated();

    ($this->api)($this->alice)->postJson($this->overrides, ['user_id' => $this->carol->id, 'starts_at' => $at(10), 'ends_at' => $at(11)])->assertForbidden();
});

it('keeps overrides to the organization', function (): void {
    [$stranger, $other] = MonitoringFixtures::organization();
    $foreign = OnCallSchedule::query()->create([
        'organization_id' => $other->id, 'name' => 'Theirs', 'rotation' => 'daily', 'starts_at' => now(), 'participants' => [$stranger->id],
    ]);
    $override = $foreign->overrides()->create(['organization_id' => $other->id, 'user_id' => $stranger->id, 'starts_at' => now(), 'ends_at' => now()->addHour()]);

    ($this->api)()->postJson("/api/v1/on-call-schedules/{$foreign->id}/overrides", ['user_id' => $this->carol->id, 'starts_at' => now()->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String()])
        ->assertNotFound();
    ($this->api)()->deleteJson("{$this->overrides}/{$override->id}")->assertNotFound();
});
