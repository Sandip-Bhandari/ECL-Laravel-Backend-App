<?php

namespace App\Services;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;

class FcmPushService
{
    public function sendToUser(int $userId, string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('user_id', $userId)->pluck('device_token');
        if ($tokens->isEmpty()) {
            return;
        }

        $stringData = array_map('strval', $data);
        foreach ($tokens as $token) {
            try {
                $messaging = app('firebase.messaging');
                $message = CloudMessage::new()
                    ->withToken($token)
                    ->withNotification(['title' => $title, 'body' => $body])
                    ->withData($stringData);

                $messaging->send($message);
            } catch (Throwable $exception) {
                Log::error('FCM push delivery failed.', [
                    'user_id' => $userId,
                    'device_token_hash' => hash('sha256', $token),
                    'error_type' => $exception::class,
                    'error_code' => $exception->getCode(),
                ]);
            }
        }
    }
}
