<?php

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function mcpConnectionFor(User $user, Organization $organization): McpConnection
{
    return McpConnection::query()->create([
        'organization_id' => $organization->id,
        'user_id' => $user->id,
        'oauth_client_id' => 'internal-id',
        'client_name' => 'Test MCP client',
        'permissions' => ['reports.read', 'monitors.write'],
    ]);
}

it('requires a dashboard session', function () {
    $this->getJson('/api/v1/mcp/connections')->assertUnauthorized();
});

it('lists only connections owned by the current user in the selected organization', function () {
    [$user, $organization] = userInOrganization();
    [$other] = userInOrganization('member', $organization);
    [$owner, $secondOrganization, $role] = userInOrganization('owner');
    $secondOrganization->users()->attach($user->id, ['role_id' => $role->id]);
    $own = mcpConnectionFor($user, $organization);
    $foreign = mcpConnectionFor($user, $secondOrganization);
    $otherUsers = mcpConnectionFor($other, $organization);
    Sanctum::actingAs($user);
    $headers = ['X-Organization-Id' => $organization->id];

    $this->getJson('/api/v1/mcp/connections', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $own->id)
        ->assertJsonMissingPath('data.0.oauth_client_id');

    foreach ([$foreign, $otherUsers] as $connection) {
        $path = "/api/v1/mcp/connections/{$connection->id}";
        $this->getJson($path, $headers)->assertNotFound();
        $this->patchJson($path, ['permissions' => []], $headers)->assertNotFound();
        $this->deleteJson($path, [], $headers)->assertNotFound();
    }
});

it('can narrow or revoke a connection without restoring dropped permissions', function () {
    [$user, $organization] = userInOrganization();
    $connection = mcpConnectionFor($user, $organization);
    Sanctum::actingAs($user);
    $headers = ['X-Organization-Id' => $organization->id];
    $path = "/api/v1/mcp/connections/{$connection->id}";

    $this->patchJson($path, ['permissions' => ['reports.read']], $headers)
        ->assertOk()->assertJsonPath('data.permissions', ['reports.read']);

    $this->patchJson($path, ['permissions' => ['monitors.write']], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors('permissions');

    $this->patchJson($path, ['permissions' => []], $headers)
        ->assertOk()->assertJsonPath('data.permissions', []);

    $this->deleteJson($path, [], $headers)->assertNoContent();
    expect($connection->refresh()->revoked_at)->not->toBeNull();
    $this->deleteJson($path, [], $headers)->assertNoContent();
    $this->patchJson($path, ['permissions' => []], $headers)->assertConflict();
});

it('reports that an organization without a paid subscription is ineligible', function () {
    [$user, $organization] = userInOrganization();
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/mcp/eligibility', ['X-Organization-Id' => $organization->id])
        ->assertOk()->assertJsonPath('data.eligible', false)->assertJsonPath('data.available', false);
});
