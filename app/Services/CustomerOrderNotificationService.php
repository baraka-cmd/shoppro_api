<?php

namespace App\Services;

use App\Models\Order\Order;
use App\Models\Support\Notification as UserNotification;
use App\Models\User;
use App\Notifications\OrderStatusChangedNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Throwable;

class CustomerOrderNotificationService
{
    public function notify(
        Order $order,
        string $event,
        ?int $sellerId = null,
        array $extra = [],
    ): void {
        try {
            $customer = $order->user;
            if (!$customer) {
                return;
            }

            $shipment = null;
            if ($sellerId !== null) {
                $shipment = $order->shipments()
                    ->where('fulfillment_type', 'seller')
                    ->where('seller_id', $sellerId)
                    ->first();
            }

            $sellerName = $sellerId === null
                ? 'ShopPro'
                : User::query()
                    ->with('sellerProfile')
                    ->find($sellerId)
                    ?->sellerProfile
                    ?->shop_name ?? 'votre vendeur';

            $extra['shipment_id'] ??= $shipment?->id;
            $extra['seller_name'] ??= $sellerName;
            $extra['items_count'] ??= $shipment?->items()->count() ?? 0;
        } catch (Throwable $exception) {
            Log::warning('Order notification context could not be loaded', [
                'order_id' => $order->id,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
            return;
        }

        $notification = new OrderStatusChangedNotification(
            order: $order,
            event: $event,
            sellerId: $sellerId,
            extra: $extra,
        );
        $payload = $notification->toArray($customer);

        try {
            UserNotification::query()->create([
                'user_id' => $customer->id,
                'title' => $payload['title'],
                'body' => $payload['message'],
                'icon' => $payload['icon'],
                'type' => 'order',
                'target_type' => 'order',
                'target_id' => (string) $order->id,
                'received_at' => now(),
                'is_active' => true,
            ]);
        } catch (Throwable $exception) {
            Log::warning('In-app order notification could not be saved', [
                'order_id' => $order->id,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }

        try {
            LaravelNotification::send($customer, $notification);
        } catch (Throwable $exception) {
            Log::warning('Email order notification could not be queued', [
                'order_id' => $order->id,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
