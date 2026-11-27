<?php

namespace Features\Monitoring\Shared\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class GenerateWebPushKeys extends Command
{
    protected $signature = 'webpush:keys';

    protected $description = 'Generate the VAPID key pair the web push notifications are signed with';

    public function handle(): int
    {
        $vapid = VAPID::createVapidKeys();

        $this->info('WEBPUSH_VAPID_PUBLIC_KEY='.$vapid['publicKey']);
        $this->info('WEBPUSH_VAPID_PRIVATE_KEY='.$vapid['privateKey']);
        $this->info('WEBPUSH_SUBJECT='.config('monitoring.webpush.subject'));

        return self::SUCCESS;
    }
}
