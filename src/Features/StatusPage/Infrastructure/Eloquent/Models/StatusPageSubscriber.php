<?php

namespace Features\StatusPage\Infrastructure\Eloquent\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A visitor who asked to be told about the incidents and maintenance of a
 * status page: by e-mail (nothing is sent before the address is confirmed),
 * or through a Slack or generic webhook (confirmed right away).
 *
 * @property string $id
 * @property string $status_page_id
 * @property string $channel email, slack or webhook
 * @property string|null $email
 * @property string|null $webhook_url
 * @property string $token
 * @property Carbon|null $confirmed_at
 * @property Carbon $created_at
 */
class StatusPageSubscriber extends Model
{
    use HasUuids;

    public const array CHANNELS = ['email', 'slack', 'webhook'];

    protected $fillable = ['status_page_id', 'channel', 'email', 'webhook_url', 'webhook_hash', 'token', 'confirmed_at'];

    protected $hidden = ['token', 'webhook_url', 'webhook_hash'];

    protected $attributes = ['channel' => 'email'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'webhook_url' => 'encrypted'];
    }

    public static function hashUrl(string $url): string
    {
        return hash('sha256', $url);
    }

    /**
     * The webhook's host only: the full URL is a credential.
     */
    public function maskedWebhookUrl(): ?string
    {
        return $this->webhook_url ? 'https://'.parse_url($this->webhook_url, PHP_URL_HOST).'/…' : null;
    }

    public function statusPage(): BelongsTo
    {
        return $this->belongsTo(StatusPage::class)->withoutGlobalScopes();
    }
}
