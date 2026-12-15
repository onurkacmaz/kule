<?php

use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function mcpHttpKeys(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $privateKey);

    return [$privateKey, openssl_pkey_get_details($key)['key']];
}

beforeEach(function () {
    [$privateKey, $publicKey] = mcpHttpKeys();
    config([
        'kule-mcp.enabled' => true,
        'app.frontend_url' => 'https://kule.watch',
        'passport.private_key' => $privateKey,
        'passport.public_key' => $publicKey,
        'billing.provider' => 'stripe',
    ]);

    [$this->actor, $this->organization] = userInOrganization();
    $plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->organization->subscriptions()->create([
        'name' => 'default', 'plan_id' => $plan->id, 'stripe_id' => 'sub_mcp_http', 'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record($this->organization, 'stripe', 'sub_mcp_http', 'inv_mcp_http', 2900);
});

it('discovers OAuth and carries one paid connection from PKCE through a report and revocation', function () {
    $origin = 'https://mcp.kule.watch';
    $redirectUri = 'https://chatgpt.com/connector/oauth/callback';

    $this->getJson($origin.'/.well-known/oauth-protected-resource/mcp')->assertOk()
        ->assertJsonPath('resource', $origin.'/mcp');
    $this->getJson($origin.'/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('token_endpoint', $origin.'/oauth/token');

    $register = $this->postJson($origin.'/oauth/register', [
        'client_name' => 'MCP HTTP test', 'redirect_uris' => [$redirectUri],
    ])->assertCreated();
    $client = $register->json('client_id');

    $verifier = str_repeat('v', 55);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $params = [
        'client_id' => $client,
        'response_type' => 'code',
        'redirect_uri' => $redirectUri,
        'code_challenge_method' => 'S256',
        'code_challenge' => $challenge,
        'state' => 'mcp-state',
        'resource' => $origin.'/mcp',
    ];
    $started = $this->get($origin.'/oauth/authorize?'.http_build_query($params))->assertRedirect();
    $authorizationUrl = $started->headers->get('Location');
    parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $next);
    $transaction = $next['transaction'];

    Sanctum::actingAs($this->actor);
    $consent = "/api/v1/mcp/oauth/transactions/{$transaction}";
    $this->getJson($consent)->assertOk()
        ->assertJsonPath('data.organizations.0.id', $this->organization->id);
    $ticket = $this->postJson($consent.'/consent', [
        'decision' => 'approve',
        'organization_id' => $this->organization->id,
        'permissions' => ['reports.read'],
    ])->assertOk()->json('data.ticket');

    Auth::forgetGuards();
    $completion = ['transaction' => $transaction, 'ticket' => $ticket];
    $this->post($origin.'/oauth/mcp/complete', $completion, ['Origin' => 'https://kule.watch'])->assertForbidden();
    $cookie = $started->getCookie('kule_mcp_oauth_'.$transaction, decrypt: false);
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
        ->post($origin.'/oauth/mcp/complete', $completion, ['Origin' => 'https://unrelated.example'])->assertForbidden();

    $completed = $this->post($origin.'/oauth/mcp/complete', $completion, ['Origin' => 'https://kule.watch'])->assertRedirect();
    parse_str((string) parse_url($completed->headers->get('Location'), PHP_URL_QUERY), $callback);
    expect($callback['state'])->toBe('mcp-state');
    $this->post($origin.'/oauth/mcp/complete', $completion, ['Origin' => 'https://kule.watch'])->assertConflict();

    $exchange = [
        'grant_type' => 'authorization_code',
        'client_id' => $client,
        'code' => $callback['code'],
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
        'resource' => $origin.'/mcp',
    ];
    $this->postJson($origin.'/oauth/token', [...$exchange, 'resource' => 'https://another.example/mcp'])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_request');
    $token = $this->postJson($origin.'/oauth/token', $exchange)->assertOk()->json();

    $headers = [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => 'Bearer '.$token['access_token'],
    ];

    $tools = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
    ], $headers)->assertOk()->json('result.tools');
    expect(array_column($tools, 'name'))->toContain('get_report_overview', 'get_sla_report', 'get_capabilities')
        ->not->toContain('list_monitors', 'create_monitor', 'update_role');

    $resources = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list',
    ], $headers)->assertOk()->json('result.resources');
    expect(array_column($resources, 'name'))->toBe(['capabilities', 'reports-summary']);

    $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/templates/list',
    ], $headers)->assertOk()->assertJsonPath('result.resourceTemplates', []);

    $capabilities = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/read',
        'params' => ['uri' => 'kule://capabilities'],
    ], $headers)->assertOk()->json('result.contents.0.text');
    $capabilityData = json_decode($capabilities, true, flags: JSON_THROW_ON_ERROR);
    expect($capabilityData['connection']['permissions'])->toBe(['reports.read'])
        ->and(array_column($capabilityData['resources'], 'name'))->toBe(['capabilities', 'reports-summary'])
        ->and(array_column($capabilityData['prompts'], 'name'))->toBe(['weekly_reliability_report', 'monthly_sla_review'])
        ->and($capabilities)->not->toContain($token['access_token']);

    $summary = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/read',
        'params' => ['uri' => 'kule://reports/summary'],
    ], $headers)->assertOk()->json('result.contents.0.text');
    expect(json_decode($summary, true, flags: JSON_THROW_ON_ERROR))
        ->toHaveKeys(['range', 'totals', 'monitors', 'causes', 'noisiest', 'responders']);

    $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 6, 'method' => 'resources/read',
        'params' => ['uri' => 'kule://monitors'],
    ], $headers)->assertStatus(400)->assertJsonPath('error.code', -32602);

    $prompts = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 7, 'method' => 'prompts/list',
    ], $headers)->assertOk()->json('result.prompts');
    expect(array_column($prompts, 'name'))->toBe(['weekly_reliability_report', 'monthly_sla_review']);

    $prompt = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 8, 'method' => 'prompts/get',
        'params' => ['name' => 'weekly_reliability_report'],
    ], $headers)->assertOk()->json('result');
    expect($prompt['messages'][0]['role'])->toBe('user')
        ->and($prompt['messages'][0]['content']['text'])->toContain('get_report_overview');

    $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 9, 'method' => 'prompts/get',
        'params' => ['name' => 'daily_health_check'],
    ], $headers)->assertStatus(400)->assertJsonPath('error.code', -32602);

    $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 10, 'method' => 'tools/call',
        'params' => ['name' => 'get_capabilities', 'arguments' => []],
    ], $headers)->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.data.connection.permissions', ['reports.read']);

    McpConnection::query()->sole()->update(['permissions' => ['reports.read', 'monitors.read']]);

    $templates = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 11, 'method' => 'resources/templates/list',
    ], $headers)->assertOk()->json('result.resourceTemplates');
    expect($templates)->toHaveCount(1)
        ->and($templates[0]['uriTemplate'])->toBe('kule://monitors/{monitor_id}');

    $expanded = $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 12, 'method' => 'resources/read',
        'params' => ['uri' => 'kule://monitors/22222222-2222-4222-8222-222222222222'],
    ], $headers)->assertStatus(500);
    expect($expanded->json('error.message'))->toContain('resource_not_found');

    $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 13, 'method' => 'tools/call',
        'params' => ['name' => 'get_sla_report', 'arguments' => ['month' => now()->format('Y-m')]],
    ], $headers)->assertOk()->assertJsonPath('result.isError', false);

    $refresh = $this->postJson($origin.'/oauth/token', [
        'grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $token['refresh_token'],
    ])->assertOk()->json();

    $connection = McpConnection::query()->sole();
    Sanctum::actingAs($this->actor);
    $this->deleteJson('/api/v1/mcp/connections/'.$connection->id, [], [
        'X-Organization-Id' => $this->organization->id,
    ])->assertNoContent();
    Auth::forgetGuards();

    $this->postJson($origin.'/mcp', [
        'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list',
    ], [...$headers, 'Authorization' => 'Bearer '.$refresh['access_token']])->assertUnauthorized();

    $this->postJson($origin.'/oauth/token', [
        'grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $refresh['refresh_token'],
    ])->assertBadRequest();
});

it('keeps OAuth and MCP disabled until explicitly enabled', function () {
    config(['kule-mcp.enabled' => false]);

    $this->getJson('https://mcp.kule.watch/.well-known/oauth-authorization-server')->assertNotFound();
    $this->postJson('https://mcp.kule.watch/oauth/register')->assertNotFound();
    $this->postJson('/oauth/token')->assertNotFound();
});
