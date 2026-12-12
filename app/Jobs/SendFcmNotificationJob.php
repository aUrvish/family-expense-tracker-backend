<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Throwable;

class SendFcmNotificationJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $userIds,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    /**
     * Dispatch a queued FCM notification to the given user IDs.
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public static function sendToUsers(array $userIds, string $title, string $body, array $data = []): void
    {
        $uniqueUserIds = array_values(array_unique(array_filter($userIds)));

        if ($uniqueUserIds === []) {
            return;
        }

        self::dispatch($uniqueUserIds, $title, $body, $data);
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $uniqueUserIds = array_values(array_unique(array_filter($this->userIds)));

        if ($uniqueUserIds === []) {
            return;
        }

        $tokens = DeviceToken::query()
            ->whereIn('user_id', $uniqueUserIds)
            ->pluck('token')
            ->unique()
            ->values()
            ->all();

        if ($tokens === []) {
            return;
        }

        $stringData = [];

        foreach ($this->data as $key => $value) {
            if (is_bool($value)) {
                $stringData[(string) $key] = $value ? 'true' : 'false';
            } elseif (is_scalar($value)) {
                $stringData[(string) $key] = (string) $value;
            } elseif ($value === null) {
                $stringData[(string) $key] = '';
            } else {
                $stringData[(string) $key] = (string) json_encode($value);
            }
        }

        $message = CloudMessage::new()
            ->withNotification(Notification::create($this->title, $this->body))
            ->withData($stringData);

        try {
            /** @var Messaging $messaging */
            $messaging = app(Messaging::class);
            $staleTokens = [];

            foreach (array_chunk($tokens, 500) as $tokenChunk) {
                $report = $messaging->sendMulticast($message, $tokenChunk);
                $staleTokens = array_merge(
                    $staleTokens,
                    $report->unknownTokens(),
                    $report->invalidTokens()
                );
            }

            $staleTokens = array_values(array_unique($staleTokens));

            if ($staleTokens !== []) {
                DeviceToken::whereIn('token', $staleTokens)->delete();
            }
        } catch (Throwable $e) {
            Log::warning('FCM notification delivery failed: '.$e->getMessage());
        }
    }
}
