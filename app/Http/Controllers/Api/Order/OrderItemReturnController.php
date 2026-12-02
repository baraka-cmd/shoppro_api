<?php

namespace App\Http\Controllers\Api\Order;

use App\Http\Controllers\Controller;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\OrderItemReturn;
use App\Services\CustomerOrderNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OrderItemReturnController extends Controller
{
    private const RETURN_WINDOW_DAYS = 7;

    public function __construct(
        private readonly CustomerOrderNotificationService $customerNotificationService,
    ) {}

    public function store(Request $request, int $orderId, int $itemId)
    {
        $request->merge([
            'reason' => trim((string) $request->input('reason', '')),
        ]);
        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:1',
            'reason' => 'required|string|min:3|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $returnRequest = DB::transaction(function () use ($request, $orderId, $itemId) {
                $order = Order::query()
                    ->where('user_id', $request->user()->id)
                    ->lockForUpdate()
                    ->find($orderId);

                if (!$order) {
                    abort(404, 'Commande introuvable.');
                }

                $item = OrderItem::query()
                    ->with(['shipment', 'returns'])
                    ->where('order_id', $order->id)
                    ->lockForUpdate()
                    ->find($itemId);

                if (!$item) {
                    abort(404, 'Article introuvable dans cette commande.');
                }

                if (in_array(
                    $order->status,
                    [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED, Order::STATUS_RETURNED],
                    true,
                ) || $order->payment_status === 'refunded') {
                    abort(422, 'Cette commande ne peut plus faire l’objet d’un retour.');
                }

                $deliveredAt = $item->shipment?->delivered_at ?? $order->delivered_at;
                $isDelivered = $item->seller_id !== null
                    ? $item->seller_status === 'delivered'
                    : $item->item_status === 'delivered';

                if (!$isDelivered || !$deliveredAt) {
                    abort(422, 'Un retour est possible uniquement pour un article livré.');
                }

                if (now()->gt($deliveredAt->copy()->addDays(self::RETURN_WINDOW_DAYS))) {
                    abort(422, 'Le délai de retour de 7 jours après la livraison est dépassé.');
                }

                $reservedQuantity = $item->returns
                    ->whereIn('status', ['requested', 'approved'])
                    ->sum('quantity');
                $returnableQuantity = $item->is_returned || $item->is_refunded
                    ? 0
                    : max(0, (int) $item->quantity - (int) $reservedQuantity);

                if ((int) $request->input('quantity') > $returnableQuantity) {
                    abort(422, "La quantité demandée dépasse le nombre d'articles encore retournables.");
                }

                return OrderItemReturn::create([
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'user_id' => $request->user()->id,
                    'seller_id' => $item->seller_id,
                    'quantity' => (int) $request->input('quantity'),
                    'reason' => trim($request->input('reason')),
                    'status' => 'requested',
                    'requested_at' => now(),
                ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Votre demande de retour a été transmise au vendeur.',
                'data' => $this->publicReturn($returnRequest),
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la création de la demande de retour.',
            ], 500);
        }
    }

    public function reviewBySeller(Request $request, int $orderId, int $returnId)
    {
        $user = $request->user();
        $profile = $user->sellerProfile;

        if (!$user->isSeller() || !$profile || !$profile->is_active || !$profile->isKycVerified()) {
            return response()->json([
                'success' => false,
                'message' => 'Compte vendeur non autorisé.',
            ], 403);
        }

        return $this->review($request, $orderId, $returnId, $user->id);
    }

    public function reviewByAdmin(Request $request, int $orderId, int $returnId)
    {
        return $this->review($request, $orderId, $returnId, null);
    }

    private function review(Request $request, int $orderId, int $returnId, ?int $sellerId)
    {
        $request->merge([
            'note' => trim((string) $request->input('note', '')),
        ]);
        $validator = Validator::make($request->all(), [
            'decision' => 'required|in:approved,rejected',
            'note' => 'required|string|min:3|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            [$returnRequest, $wasReviewed] = DB::transaction(function () use ($request, $orderId, $returnId, $sellerId) {
                $order = Order::query()->lockForUpdate()->find($orderId);
                if (!$order) {
                    abort(404, 'Commande introuvable.');
                }
                if (in_array(
                    $order->status,
                    [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED, Order::STATUS_RETURNED],
                    true,
                ) || $order->payment_status === 'refunded') {
                    abort(409, 'Cette commande ne peut plus faire l’objet d’un retour.');
                }

                $query = OrderItemReturn::query()
                    ->where('order_id', $order->id)
                    ->lockForUpdate();
                if ($sellerId !== null) {
                    $query->where('seller_id', $sellerId);
                }

                $returnRequest = $query->find($returnId);
                if (!$returnRequest) {
                    abort(404, 'Demande de retour introuvable.');
                }

                $decision = $request->input('decision');
                if ($returnRequest->status === $decision) {
                    return [$returnRequest, false, $order];
                }
                if ($returnRequest->status !== 'requested') {
                    abort(409, 'Cette demande a déjà été traitée.');
                }

                $returnRequest->update([
                    'status' => $decision,
                    'review_note' => $request->input('note'),
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                ]);

                return [$returnRequest->fresh(), true, $order];
            });

            if ($wasReviewed) {
                $this->customerNotificationService->notify(
                    $order,
                    $returnRequest->status === 'approved' ? 'return_approved' : 'return_rejected',
                    $returnRequest->seller_id === null ? null : (int) $returnRequest->seller_id,
                    [
                        'order_item_id' => $returnRequest->order_item_id,
                        'quantity' => (int) $returnRequest->quantity,
                        'review_note' => $returnRequest->review_note,
                    ],
                );
            }

            return response()->json([
                'success' => true,
                'message' => $returnRequest->status === 'approved'
                    ? 'La demande de retour a été approuvée.'
                    : 'La demande de retour a été refusée.',
                'data' => $this->publicReturn($returnRequest),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du traitement de la demande de retour.',
            ], 500);
        }
    }

    private function publicReturn(OrderItemReturn $returnRequest): array
    {
        return [
            'id' => $returnRequest->id,
            'order_item_id' => $returnRequest->order_item_id,
            'quantity' => (int) $returnRequest->quantity,
            'reason' => $returnRequest->reason,
            'status' => $returnRequest->status,
            'review_note' => $returnRequest->review_note,
            'requested_at' => $returnRequest->requested_at?->toIso8601String(),
            'reviewed_at' => $returnRequest->reviewed_at?->toIso8601String(),
        ];
    }
}
