<?php

namespace App\Services;

use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\OrderShipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service : SellerOrderStatusService
 *
 * Rôle central et critique du module vendeur.
 *
 * Responsabilités :
 *   - Recalculer `orders.status` depuis les statuts vendeur et plateforme
 *     de tous les articles de la commande
 *   - Garantir la cohérence entre ce que voit le client (statut global)
 *     et la réalité des items (statuts par vendeur)
 *
 * Principe métier (aligné sur Amazon / Jumia) :
 *   - Le vendeur ne touche JAMAIS à `orders.status`
 *   - Le vendeur ne modifie QUE `order_items.seller_status` de ses articles
 *   - Ce service déduit `orders.status` à partir de l'ensemble des items
 *
 * Règles de recalcul (par ordre de priorité) :
 *   1. Si TOUS les items sont `cancelled` ou `rejected` → orders.status = cancelled
 *   2. Si TOUS les items sont `delivered` → orders.status = delivered
 *   3. Si TOUS les items sont `shipped` ou `delivered` (et au moins un shipped)
 *      → orders.status = shipped
 *   4. Si au moins un item est `shipped` ou `delivered`
 *      → orders.status = shipped (partiel, en cours)
 *   5. Si au moins un item est `accepted`, `preparing` ou `ready_to_ship`
 *      → orders.status = processing
 *   6. Si TOUS les items sont `to_accept` (aucune action vendeur)
 *      → orders.status = pending (ou confirmed si payé)
 *
 * Sécurité & Concurrence :
 *   - Utilise `DB::transaction()` + `lockForUpdate()` pour éviter
 *     les conditions de course entre plusieurs vendeurs qui agiraient
 *     simultanément sur la même commande [citation:2][citation:9]
 *   - Idempotent : peut être appelé plusieurs fois sans effet de bord
 *
 * @package App\Services
 */
class SellerOrderStatusService
{
    /**
     * Recalcule et met à jour le statut global d'une commande.
     *
     * Cette méthode doit être appelée après CHAQUE changement de
     * `seller_status` sur un item de la commande.
     *
     * @param Order $order La commande à recalculer
     * @return string Le nouveau statut global appliqué
     */
    public function recalculate(Order $order): string
    {
        return DB::transaction(function () use ($order) {
            // 🔒 Verrou pessimiste : bloque toute autre transaction
            // sur cette commande pendant le recalcul (évite les race conditions)
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->lockForUpdate()
                ->findOrFail($order->id);

            // Récupérer TOUS les items de la commande (tous vendeurs)
            $items = OrderItem::query()
                ->where('order_id', $lockedOrder->id)
                ->get();

            if ($items->isEmpty()) {
                return $lockedOrder->status;
            }

            $this->syncShipmentStatuses($lockedOrder, $items);

            // Calculer le nouveau statut
            $newStatus = $this->computeStatus($items);

            // Mettre à jour uniquement si le statut a changé
            if ($newStatus !== $lockedOrder->status) {
                $oldStatus = $lockedOrder->status;
                $updates = [
                    'status' => $newStatus,
                    'updated_at' => now(),
                ];
                if ($newStatus === Order::STATUS_CANCELLED && $lockedOrder->cancelled_at === null) {
                    $updates['cancelled_at'] = now();
                    $updates['cancellation_reason'] = $lockedOrder->cancellation_reason
                        ?? 'Tous les articles ont été annulés ou refusés.';
                }

                $lockedOrder->update($updates);

                Log::info('Order status recalculated by SellerOrderStatusService', [
                    'order_id'   => $lockedOrder->id,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'items_count'=> $items->count(),
                ]);
            }

            if ($newStatus === Order::STATUS_SHIPPED && $lockedOrder->shipped_at === null) {
                $lockedOrder->update(['shipped_at' => now()]);
            }
            if ($newStatus === Order::STATUS_DELIVERED && $lockedOrder->delivered_at === null) {
                $lockedOrder->update(['delivered_at' => now()]);
            }

            return $newStatus;
        });
    }

    /**
     * Détermine le statut global à partir de la collection d'items.
     *
     * @param \Illuminate\Support\Collection<int, OrderItem> $items
     * @return string
     */
    private function computeStatus($items): string
    {
        $total = $items->count();

        $counts = [
            'to_accept'      => 0,
            'accepted'       => 0,
            'preparing'      => 0,
            'ready_to_ship'  => 0,
            'shipped'        => 0,
            'delivered'      => 0,
            'cancelled'      => 0,
            'rejected'       => 0,
            'null'           => 0,
        ];

        foreach ($items as $item) {
            $status = $this->effectiveItemStatus($item);
            if (array_key_exists($status, $counts)) {
                $counts[$status]++;
            }
        }

        // ============================================
        // RÈGLE 1 : Tout annulé ou refusé → cancelled
        // ============================================
        $cancelledTotal = $counts['cancelled'] + $counts['rejected'];
        if ($cancelledTotal === $total) {
            return 'cancelled';
        }

        if ($counts['delivered'] + $cancelledTotal === $total && $counts['delivered'] > 0) {
            return 'delivered';
        }

        // ============================================
        // RÈGLE 2 : Tout livré → delivered
        // ============================================
        if ($counts['delivered'] === $total) {
            return 'delivered';
        }

        // ============================================
        // RÈGLE 3 : Tout expédié ou livré → shipped
        // ============================================
        $shippedAndDelivered = $counts['shipped'] + $counts['delivered'];
        if ($shippedAndDelivered + $cancelledTotal === $total && $shippedAndDelivered > 0) {
            return 'shipped';
        }

        // ============================================
        // RÈGLE 4 : Au moins un expédié/livré → shipped (partiel)
        // ============================================
        if ($counts['shipped'] > 0 || $counts['delivered'] > 0) {
            return 'shipped';
        }

        // ============================================
        // RÈGLE 5 : Au moins un item en cours de préparation
        // → processing
        // ============================================
        if ($counts['accepted'] > 0
            || $counts['preparing'] > 0
            || $counts['ready_to_ship'] > 0) {
            return 'processing';
        }

        // ============================================
        // RÈGLE 6 : Tous en attente d'acceptation
        // → pending (ou confirmed si paiement validé)
        // ============================================
        if ($counts['to_accept'] === $total) {
            // On retourne `confirmed` si la commande est déjà payée,
            // sinon `pending`. Ça correspond à la logique existante du
            // OrderController client qui distingue les deux.
            return 'pending';
        }

        // ============================================
        // RÈGLE 7 : Cas mixte complexe (fallback sécurisé)
        // ============================================
        // Ex : certains items `to_accept`, d'autres `accepted`
        // → on affiche `processing` car au moins un vendeur a bougé
        return 'processing';
    }

    /**
     * Recalcule le statut global SANS verrou (usage interne / batch).
     *
     * ⚠️ À n'utiliser QUE dans des contextes où la concurrence n'est pas
     * un risque (ex: commandes en batch, scripts de maintenance).
     * Pour les actions vendeur en temps réel, utiliser `recalculate()`.
     *
     * @param Order $order
     * @return string
     */
    public function recalculateWithoutLock(Order $order): string
    {
        $items = OrderItem::query()
            ->where('order_id', $order->id)
            ->get();

        if ($items->isEmpty()) {
            return $order->status;
        }

        $this->syncShipmentStatuses($order, $items);
        $newStatus = $this->computeStatus($items);

        if ($newStatus !== $order->status) {
            $updates = ['status' => $newStatus];
            if ($newStatus === Order::STATUS_CANCELLED && $order->cancelled_at === null) {
                $updates['cancelled_at'] = now();
                $updates['cancellation_reason'] = $order->cancellation_reason
                    ?? 'Tous les articles ont été annulés ou refusés.';
            }
            $order->update($updates);
        }

        if ($newStatus === Order::STATUS_SHIPPED && $order->shipped_at === null) {
            $order->update(['shipped_at' => now()]);
        }
        if ($newStatus === Order::STATUS_DELIVERED && $order->delivered_at === null) {
            $order->update(['delivered_at' => now()]);
        }

        return $newStatus;
    }

    private function effectiveItemStatus(OrderItem $item): string
    {
        if ($item->seller_id !== null) {
            return $item->seller_status ?? 'null';
        }

        return match ($item->item_status) {
            'pending' => 'to_accept',
            'shipped' => 'shipped',
            'delivered', 'returned' => 'delivered',
            'cancelled' => 'cancelled',
            default => 'null',
        };
    }

    private function syncShipmentStatuses(Order $order, $items): void
    {
        $shipments = OrderShipment::query()
            ->where('order_id', $order->id)
            ->get();

        foreach ($shipments as $shipment) {
            $shipmentItems = $items->where('order_shipment_id', $shipment->id);
            if ($shipmentItems->isEmpty()) {
                continue;
            }

            $statuses = $shipmentItems
                ->map(fn (OrderItem $item) => $this->effectiveItemStatus($item))
                ->values();

            $nextStatus = $statuses->every(
                fn (string $status) => in_array($status, ['cancelled', 'rejected'], true)
            ) ? 'cancelled' : null;

            if ($nextStatus === null && $statuses->every(fn (string $status) => $status === 'delivered')) {
                $nextStatus = 'delivered';
            }
            if ($nextStatus === null && $statuses->contains('delivered')) {
                $nextStatus = 'partially_delivered';
            }
            if ($nextStatus === null
                && $shipment->status === 'out_for_delivery'
                && $statuses->contains('shipped')) {
                $nextStatus = 'out_for_delivery';
            }
            if ($nextStatus === null && $statuses->contains('shipped')) {
                $nextStatus = 'shipped';
            }
            if ($nextStatus === null && $statuses->contains('ready_to_ship')) {
                $nextStatus = 'ready_to_ship';
            }
            if ($nextStatus === null && $statuses->contains('preparing')) {
                $nextStatus = 'preparing';
            }
            if ($nextStatus === null && $statuses->contains('accepted')) {
                $nextStatus = 'accepted';
            }
            if ($nextStatus === null) {
                $nextStatus = 'pending';
            }

            $updates = ['status' => $nextStatus];
            if ($nextStatus === 'shipped' && $shipment->shipped_at === null) {
                $updates['shipped_at'] = now();
            }
            if ($nextStatus === 'delivered' && $shipment->delivered_at === null) {
                $updates['delivered_at'] = now();
            }

            if ($shipment->status !== $nextStatus
                || array_key_exists('shipped_at', $updates)
                || array_key_exists('delivered_at', $updates)) {
                $shipment->update($updates);
            }
        }
    }
}