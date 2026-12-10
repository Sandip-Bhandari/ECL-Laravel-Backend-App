<?php

namespace App\Services;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;

class FcmPushService
{
    public function sendToUser(int $userId, string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('user_id', $userId)->get(['device_token', 'platform']);
        if ($tokens->isEmpty()) {
            return;
        }

        $stringData = array_map('strval', $data);
        foreach ($tokens as $deviceToken) {
            try {
                $messaging = app('firebase.messaging');
                $message = CloudMessage::new()->withToken($deviceToken->device_token);
                if ($deviceToken->platform === 'android') {
                    $message = $message
                        ->withData(array_merge($stringData, ['title' => $title, 'body' => $body]))
                        ->withAndroidConfig(AndroidConfig::new()->withHighMessagePriority());
                } else {
                    $message = $message
                        ->withNotification(['title' => $title, 'body' => $body])
                        ->withData($stringData);
                }

                $messaging->send($message);
            } catch (Throwable $exception) {
                Log::error('FCM push delivery failed.', [
                    'user_id' => $userId,
                    'device_token_hash' => hash('sha256', $deviceToken->device_token),
                    'error_type' => $exception::class,
                    'error_code' => $exception->getCode(),
                ]);
            }
        }
    }
}
