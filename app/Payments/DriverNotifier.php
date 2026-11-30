<?php

namespace App\Payments;

use App\Jobs\SendPushNotificationDriver;
use App\Models\DriverDevice;
use App\Models\DriverNotification;
use Illuminate\Support\Facades\Log;

/** Notification in-app d'un chauffeur, doublée d'un push sur chacun de ses appareils. */
class DriverNotifier
{
    public static function notify(int $driverId, string $title, string $subtitle, string $type, int $dataId): void
    {
        $notification = DriverNotification::create([
            'driver_id' => $driverId,
            'title' => $title,
            'subtitle' => $subtitle,
            'data_id' => $dataId,
            'type' => $type,
            'is_read' => false,
            'is_received' => false,
        ]);

        foreach (DriverDevice::where('driver_id', $driverId)->get() as $device) {
            try {
                SendPushNotificationDriver::dispatch($device->firebase_id, $notification);
            } catch (\Throwable $e) {
                Log::error('Push chauffeur impossible', ['driver_id' => $driverId, 'type' => $type, 'error' => $e->getMessage()]);
            }
        }
    }
}
