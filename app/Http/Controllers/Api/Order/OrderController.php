<?php

namespace App\Http\Controllers\Api\Order;

use App\Http\Controllers\Controller;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\OrderShipment;
use App\Models\Order\OrderStatusHistory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductVariant;
use App\Models\Catalog\Stock;
use App\Models\Order\ShippingMethod;
use App\Http\Resources\Api\Seller\PublicSellerResource;
use App\Models\User\UserAddress;
use App\Services\SellerOrderStatusService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OrderController extends Controller
{
    public function quote(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'shipping_address_id' => 'required|integer|exists:user_addresses,id',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'required|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $user = Auth::user();
            $address = UserAddress::where('id', $request->shipping_address_id)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->first();

            if (!$address) {
                return response()->json([
                    'success' => false,
                    'message' => 'Adresse de livraison invalide.',
                ], 422);
            }

            $checkout = $this->buildCheckoutItems($request->input('items'));
            $methods = ShippingMethod::active()
                ->ordered()
                ->get()
                ->filter(fn (ShippingMethod $method) => $this->isShippingMethodAvailable($method, $address))
                ->values();

            if ($methods->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Aucun mode de livraison n’est disponible pour cette adresse.',
                ], 422);
            }

            $quotes = $methods->map(function (ShippingMethod $method) use ($checkout, $request) {
                $shippingFee = 0;
                $groups = [];

                foreach ($checkout['groups'] as $group) {
                    $groupFee = $this->calculateBaseShippingFee($method, $group['subtotal']);
                    $shippingFee += $groupFee;
                    $groups[] = [
                        'seller' => $group['seller'],
                        'label' => $group['label'],
                        'items_count' => $group['items_count'],
                        'subtotal' => round($group['subtotal'], 2),
                        'shipping_fee' => round($groupFee, 2),
                    ];
                }

                $total = $checkout['subtotal'] + $shippingFee;
                $quoteToken = $this->createQuoteToken(
                    (int) $request->shipping_address_id,
                    $request->input('items'),
                    $method->code,
                    $checkout['subtotal'],
                    $shippingFee,
                    $total,
                );

                return [
                    'id' => $method->id,
                    'name' => $method->name,
                    'code' => $method->code,
                    'min_delivery_days' => $method->min_delivery_days,
                    'max_delivery_days' => $method->max_delivery_days,
                    'shipping_fee' => round($shippingFee, 2),
                    'subtotal' => round($checkout['subtotal'], 2),
                    'total' => round($total, 2),
                    'groups' => $groups,
                    'quote_token' => $quoteToken,
                    'pricing_note' => 'Un même mode s’applique à tous les colis. Tarif de base par boutique ; le poids n’est pas inclus.',
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Devis de livraison calculés.',
                'data' => [
                    'currency' => 'FCFA',
                    'quotes' => $quotes,
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Le panier doit être actualisé.',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    // ============================================
    // LISTE DES COMMANDES DU CLIENT
    // ============================================
    /**
     * Récupérer la liste paginée des commandes de l'utilisateur connecté.
     *
     * Endpoint : GET /api/v1/orders
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        try {
            $user = Auth::user();
            $perPage = (int) $request->query('per_page', 10);
            $perPage = min(max($perPage, 1), 50);

            $query = Order::with([
                'items',
                'items.returns',
                'items.shipment',
                'shipments.sellerProfile',
                'shipments.items',
            ])
                ->where('user_id', $user->id);

            // Filtre par statut
            if ($request->filled('status')) {
                $query->where('status', $request->query('status'));
            }

            // Filtre par statut de paiement
            if ($request->filled('payment_status')) {
                $query->where('payment_status', $request->query('payment_status'));
            }

            $query->orderByDesc('created_at');

            $orders = $query->paginate($perPage);
            $orders->getCollection()->loadMissing([
                'items.publicSellerProfile',
                'items.returns',
                'items.shipment',
                'shipments.sellerProfile',
                'shipments.items',
            ]);
            foreach ($orders->items() as $order) {
                $this->attachPublicSellerSummaries($order);
            }

            return response()->json([
                'success' => true,
                'message' => 'Commandes récupérées avec succès.',
                'data' => $orders->items(),
                'pagination' => [
                    'total' => $orders->total(),
                    'count' => $orders->count(),
                    'per_page' => $orders->perPage(),
                    'current_page' => $orders->currentPage(),
                    'last_page' => $orders->lastPage(),
                    'has_more' => $orders->hasMorePages(),
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des commandes.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // ============================================
    // DÉTAILS D'UNE COMMANDE
    // ============================================
    /**
     * Récupérer les détails d'une commande de l'utilisateur connecté.
     *
     * Endpoint : GET /api/v1/orders/{id}
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        try {
            $user = Auth::user();

            $order = Order::with([
                'items.product',
                'items.variant',
                'items.publicSellerProfile',
                'items.returns',
                'items.shipment',
                'shippingAddress',
                'billingAddress',
                'payments',
                'statusHistory',
                'trackings',
                'shipments.sellerProfile',
                'shipments.items',
            ])
                ->where('user_id', $user->id)
                ->find($id);

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Commande introuvable.',
                ], 404);
            }

            $this->attachPublicSellerSummaries($order);

            return response()->json([
                'success' => true,
                'message' => 'Commande récupérée avec succès.',
                'data' => $order,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération de la commande.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // ============================================
    // CRÉER UNE COMMANDE (CHECKOUT)
    // ============================================
    /**
     * Créer une nouvelle commande.
     *
     * Endpoint : POST /api/v1/orders
     *
     * Body attendu :
     * {
     *   "shipping_address_id": 1,
     *   "billing_address_id": 1,
     *   "shipping_method": "standard",
     *   "payment_method": "cash_on_delivery",
     *   "coupon_code": "PROMO10",
     *   "customer_note": "Livrer avant 18h",
     *   "items": [
     *     { "product_id": 1, "quantity": 2 },
     *     { "product_id": 3, "quantity": 1, "variant_id": 5 }
     *   ]
     * }
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        try {
            $user = Auth::user();

            // ============================================
            // 1. VALIDATION
            // ============================================
            $validator = Validator::make($request->all(), [
                'shipping_address_id' => 'required|integer|exists:user_addresses,id',
                'billing_address_id' => 'nullable|integer|exists:user_addresses,id',
                'shipping_method' => 'nullable|string|max:100',
                'payment_method' => 'required|in:cash_on_delivery',
                'coupon_code' => 'nullable|string|max:50',
                'customer_note' => 'nullable|string|max:500',
                'quote_token' => 'nullable|string',

                // Items (obligatoire maintenant)
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|integer|exists:products,id',
                'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
                'items.*.quantity' => 'required|integer|min:1|max:100',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur de validation.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            // ============================================
            // 2. VÉRIFIER L'ADRESSE APPARTIENT AU USER
            // ============================================
            $shippingAddress = UserAddress::where('id', $request->shipping_address_id)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->first();

            if (!$shippingAddress) {
                return response()->json([
                    'success' => false,
                    'message' => 'Adresse de livraison invalide.',
                ], 422);
            }

            $billingAddressId = $request->input('billing_address_id') ?? $shippingAddress->id;
            $billingAddress = UserAddress::where('id', $billingAddressId)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->exists();
            if (!$billingAddress) {
                return response()->json([
                    'success' => false,
                    'message' => 'Adresse de facturation invalide.',
                ], 422);
            }

            DB::beginTransaction();

            // ============================================
            // 3. CONSTRUIRE LES ITEMS + CALCULER LES TOTAUX
            // ============================================
            $checkout = $this->buildCheckoutItems($request->items, true);
            $itemsData = $checkout['items'];
            $subtotal = $checkout['subtotal'];

            // ============================================
            // 4. CALCULS FINAUX
            // ============================================
            $shippingMethod = ShippingMethod::active()
                ->where('code', $request->input('shipping_method', 'standard'))
                ->first();
            if (!$shippingMethod || !$this->isShippingMethodAvailable($shippingMethod, $shippingAddress)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'shipping_method' => ['Le mode de livraison choisi n’est plus disponible.'],
                ]);
            }

            $shippingFee = collect($checkout['groups'])
                ->sum(fn (array $group) => $this->calculateBaseShippingFee($shippingMethod, $group['subtotal']));

            $tax = 0;      // À calculer selon le pays
            $discount = 0; // Remise globale éventuelle
            $couponDiscount = 0;

            // Code promo (à implémenter)
            if ($request->filled('coupon_code')) {
                // TODO: valider le coupon et calculer la réduction
                $couponDiscount = 0;
            }

            $total = $subtotal + $shippingFee + $tax - $discount - $couponDiscount;

            if ($request->filled('quote_token')) {
                $this->assertQuoteTokenMatches(
                    $request->input('quote_token'),
                    (int) $request->shipping_address_id,
                    $request->input('items'),
                    $shippingMethod->code,
                    $subtotal,
                    $shippingFee,
                    $total,
                );
            }

            // ============================================
            // 5. CRÉER LA COMMANDE
            // ============================================
            $order = Order::create([
                'order_number' => Order::generateOrderNumber(),
                'user_id' => $user->id,
                'shipping_address_id' => $request->shipping_address_id,
                'billing_address_id' => $billingAddressId,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'coupon_discount' => $couponDiscount,
                'shipping_fee' => $shippingFee,
                'tax' => $tax,
                'total' => $total,
                'status' => Order::STATUS_PENDING,
                'payment_status' => 'pending',
                'payment_method' => $request->input('payment_method'),
                'shipping_method' => $shippingMethod->code,
                'coupon_code' => $request->coupon_code,
                'customer_note' => $request->customer_note,
                'currency' => 'FCFA',
            ]);

            $shipmentIdsBySeller = [];
            foreach ($checkout['groups'] as $group) {
                $sellerId = $group['seller_id'];
                $groupKey = $sellerId === null ? 'shoppro' : 'seller:' . $sellerId;
                $shipment = $order->shipments()->create([
                    'fulfillment_type' => $sellerId === null ? 'shoppro' : 'seller',
                    'seller_id' => $sellerId,
                    'shipping_method' => $shippingMethod->code,
                    'shipping_fee' => $this->calculateBaseShippingFee(
                        $shippingMethod,
                        $group['subtotal'],
                    ),
                    'estimated_delivery_at' => $shippingMethod->max_delivery_days
                        ? now()->addDays((int) $shippingMethod->max_delivery_days)
                        : null,
                    'status' => 'pending',
                ]);
                $shipmentIdsBySeller[$groupKey] = $shipment->id;
            }

            // ============================================
            // 6. CRÉER LES ITEMS DE LA COMMANDE
            // ============================================
            foreach ($itemsData as $itemData) {
                $itemData['order_id'] = $order->id;
                $groupKey = $itemData['seller_id'] === null
                    ? 'shoppro'
                    : 'seller:' . $itemData['seller_id'];
                $itemData['order_shipment_id'] = $shipmentIdsBySeller[$groupKey];
                OrderItem::create($itemData);
            }

            // ============================================
            // 7. HISTORIQUE
            // ============================================
            OrderStatusHistory::create([
                'order_id' => $order->id,
                'user_id' => $user->id,
                'old_status' => null,
                'new_status' => Order::STATUS_PENDING,
                'note' => 'Commande créée',
            ]);

            // ============================================
            // 8. DÉCRÉMENTER LE STOCK
            // ============================================
            foreach ($checkout['stock_deductions'] as $deduction) {
                $product = $deduction['product'];
                $variant = $deduction['variant'];
                $quantity = (int) $deduction['quantity'];
                $inventoryTracked = Stock::consumeAvailableForSale(
                    (int) $product->id,
                    $variant?->id,
                    $quantity,
                    (int) $user->id,
                    Stock::orderLineReference((int) $order->id, (int) $product->id, $variant?->id),
                );

                if (!$inventoryTracked) {
                    if ($variant) {
                        $variant->decrement('stock', $quantity);
                        $product->decrement('stock', $quantity);
                    } else {
                        $product->decrement('stock', $quantity);
                    }
                }
            }

            DB::commit();

            // ============================================
            // 9. RECHARGER LA COMMANDE COMPLÈTE
            // ============================================
            $order->load([
                'items.product',
                'items.variant',
                'items.publicSellerProfile',
                'shippingAddress',
                'billingAddress',
                'payments',
                'shipments.sellerProfile',
                'shipments.items',
            ]);

            $this->attachPublicSellerSummaries($order);

            return response()->json([
                'success' => true,
                'message' => 'Commande créée avec succès.',
                'data' => $order,
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la création de la commande.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function attachPublicSellerSummaries(Order $order): void
    {
        $order->loadMissing([
            'items.publicSellerProfile',
            'items.returns',
            'items.shipment',
        ]);

        if ($order->relationLoaded('items')) {
            foreach ($order->items as $item) {
                $profile = $item->publicSellerProfile;
                $item->setAttribute(
                    'seller',
                    $profile === null
                        ? null
                        : (new PublicSellerResource($profile))->resolve(),
                );
                $item->unsetRelation('publicSellerProfile');

                $returns = $item->returns;
                $reservedQuantity = $returns
                    ->whereIn('status', ['requested', 'approved'])
                    ->sum('quantity');
                $returnableQuantity = $item->is_returned || $item->is_refunded
                    ? 0
                    : max(0, (int) $item->quantity - (int) $reservedQuantity);
                $deliveredAt = $item->shipment?->delivered_at ?? $order->delivered_at;
                $isDelivered = $item->seller_id !== null
                    ? $item->seller_status === 'delivered'
                    : $item->item_status === 'delivered';
                $deadline = $deliveredAt?->copy()->addDays(7);
                $orderEligibleForReturn = !in_array(
                    $order->status,
                    [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED, Order::STATUS_RETURNED],
                    true,
                ) && $order->payment_status !== 'refunded';

                $item->setAttribute('return_requests', $returns->map(fn ($return) => [
                    'id' => $return->id,
                    'order_item_id' => $return->order_item_id,
                    'quantity' => (int) $return->quantity,
                    'reason' => $return->reason,
                    'status' => $return->status,
                    'review_note' => $return->review_note,
                    'requested_at' => $return->requested_at?->toIso8601String(),
                    'reviewed_at' => $return->reviewed_at?->toIso8601String(),
                ])->values()->all());
                $item->setAttribute('returnable_quantity', $returnableQuantity);
                $item->setAttribute(
                    'can_return',
                    $orderEligibleForReturn
                        && $isDelivered
                        && $deadline !== null
                        && now()->lte($deadline)
                        && $returnableQuantity > 0,
                );
                $item->setAttribute('return_deadline_at', $deadline?->toIso8601String());
                $shipmentBlocksCancellation = in_array(
                    $item->shipment?->status,
                    ['shipped', 'partially_delivered', 'delivered'],
                    true,
                );
                $item->setAttribute(
                    'can_cancel',
                    !$shipmentBlocksCancellation
                        && ($item->seller_id !== null
                            ? in_array($item->seller_status, [
                                'to_accept',
                                'accepted',
                                'preparing',
                                'ready_to_ship',
                            ], true)
                            : $item->item_status === 'pending'),
                );
                $item->unsetRelation('returns');
                $item->unsetRelation('shipment');
            }
        }

        $this->attachPublicShipmentSummaries($order);
    }

    private function attachPublicShipmentSummaries(Order $order): void
    {
        foreach ($order->shipments as $shipment) {
            $profile = $shipment->sellerProfile;
            $shipment->setAttribute(
                'seller',
                $profile === null
                    ? null
                    : (new PublicSellerResource($profile))->resolve(),
            );
            $shipment->unsetRelation('sellerProfile');

            if ($shipment->relationLoaded('items')) {
                $shipment->setAttribute(
                    'item_ids',
                    $shipment->items->pluck('id')->values()->all(),
                );
                $shipment->unsetRelation('items');
            }
        }
    }

    // ============================================
    // ANNULER UNE COMMANDE
    // ============================================
    /**
     * Annuler une commande (uniquement si non expédiée).
     *
     * Endpoint : POST /api/v1/orders/{id}/cancel
     *
     * @param Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function cancel(Request $request, $id)
    {
        try {
            $user = Auth::user();

            DB::beginTransaction();
            $order = Order::query()
                ->where('user_id', $user->id)
                ->find($id);

            if (!$order) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Commande introuvable.',
                ], 404);
            }

            $items = OrderItem::query()
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $shipmentIds = $items->pluck('order_shipment_id')->filter()->unique();
            $shipments = $shipmentIds->isEmpty()
                ? collect()
                : OrderShipment::query()
                    ->whereIn('id', $shipmentIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            $order = Order::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->find($id);

            if (!$order) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Commande introuvable.',
                ], 404);
            }

            if (in_array($order->status, [
                Order::STATUS_SHIPPED,
                Order::STATUS_DELIVERED,
                Order::STATUS_CANCELLED,
            ]) || $shipments->contains(fn ($shipment) => in_array(
                $shipment->status,
                ['shipped', 'partially_delivered', 'delivered'],
                true,
            ))) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Cette commande ne peut plus être annulée.',
                ], 422);
            }

            $reason = trim((string) $request->input('reason', '')) ?: 'Annulée par le client';

            $order->setRelation('items', $items);
            $order->cancel($reason);
            foreach ($order->items as $item) {
                $alreadyCancelled = $item->item_status === 'cancelled'
                    || in_array($item->seller_status, ['cancelled', 'rejected'], true);
                if (!$alreadyCancelled) {
                    $item->restockPurchasedQuantity();
                }
                $item->update([
                    'item_status' => 'cancelled',
                    'seller_status' => $item->seller_id === null ? null : 'cancelled',
                    'cancellation_reason' => $reason,
                    'cancelled_at' => now(),
                ]);
            }
            foreach ($shipments as $shipment) {
                $shipment->update(['status' => 'cancelled']);
            }

            DB::commit();

            $order = $order->fresh([
                'items',
                'shipments.sellerProfile',
                'shipments.items',
            ]);
            $this->attachPublicSellerSummaries($order);

            return response()->json([
                'success' => true,
                'message' => 'Commande annulée avec succès.',
                'data' => $order,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'annulation de la commande.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function cancelItem(Request $request, $id, $itemId)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur de validation.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            DB::transaction(function () use ($request, $id, $itemId) {
                $order = Order::query()
                    ->where('user_id', $request->user()->id)
                    ->find($id);

                if (!$order) {
                    abort(404, 'Commande introuvable.');
                }

                $item = OrderItem::query()
                    ->where('order_id', $order->id)
                    ->lockForUpdate()
                    ->find($itemId);

                if (!$item) {
                    abort(404, 'Article introuvable dans cette commande.');
                }

                $shipment = $item->order_shipment_id === null
                    ? null
                    : OrderShipment::query()
                        ->whereKey($item->order_shipment_id)
                        ->lockForUpdate()
                        ->first();
                if ($shipment && in_array(
                    $shipment->status,
                    ['shipped', 'partially_delivered', 'delivered'],
                    true,
                )) {
                    abort(422, 'Le colis de cet article a déjà été expédié.');
                }

                $isCancellable = $item->seller_id !== null
                    ? in_array($item->seller_status, [
                        'to_accept',
                        'accepted',
                        'preparing',
                        'ready_to_ship',
                    ], true)
                    : $item->item_status === 'pending';

                if (!$isCancellable) {
                    abort(422, 'Cet article ne peut plus être annulé car sa préparation est terminée ou il a été expédié.');
                }

                $item->restockPurchasedQuantity();
                $item->update([
                    'item_status' => 'cancelled',
                    'seller_status' => $item->seller_id === null ? null : 'cancelled',
                    'cancellation_reason' => trim((string) $request->input('reason', '')) ?: 'Annulation par le client',
                    'cancelled_at' => now(),
                ]);

                app(SellerOrderStatusService::class)->recalculate($order);
            });

            $order = Order::with([
                'items',
                'shipments.sellerProfile',
                'shipments.items',
            ])->where('user_id', $request->user()->id)->findOrFail($id);
            $this->attachPublicSellerSummaries($order);

            return response()->json([
                'success' => true,
                'message' => 'Article annulé avec succès.',
                'data' => $order,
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
                'message' => 'Erreur lors de l’annulation de l’article.',
            ], 500);
        }
    }

    // ============================================
    // SUIVI D'UNE COMMANDE
    // ============================================
    /**
     * Récupérer le suivi de livraison d'une commande.
     *
     * Endpoint : GET /api/v1/orders/{id}/track
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function track($id)
    {
        try {
            $user = Auth::user();

            $order = Order::where('user_id', $user->id)->find($id);

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Commande introuvable.',
                ], 404);
            }

            $tracking = $order->trackings()->orderByDesc('created_at')->first();
            $order->load([
                'shipments.sellerProfile',
                'shipments.items',
            ]);
            $this->attachPublicShipmentSummaries($order);

            return response()->json([
                'success' => true,
                'message' => 'Suivi récupéré avec succès.',
                'data' => [
                    'order' => [
                        'id' => $order->id,
                        'order_number' => $order->order_number,
                        'status' => $order->status,
                        'status_label' => $order->status_label,
                        'tracking_number' => $order->tracking_number,
                        'estimated_delivery_date' => $order->estimated_delivery_date,
                    ],
                    'tracking' => $tracking,
                    'shipments' => $order->shipments,
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération du suivi.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // ============================================
    // TÉLÉCHARGER LA FACTURE PDF (PAR ID)
    // ============================================
    /**
     * Télécharger la facture PDF d'une commande du client.
     *
     * Endpoint : GET /api/v1/orders/{id}/invoice
     *
     * @param int $id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function invoice($id)
    {
        try {
            $user = Auth::user();

            $order = Order::with([
                'user.profile',
                'items.product',
                'items.variant',
                'shippingAddress',
                'billingAddress',
                'payments',
            ])
                ->where('user_id', $user->id)
                ->find($id);

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Commande introuvable.',
                ], 404);
            }

            return $this->generateInvoicePdf($order);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la génération de la facture.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // ============================================
    // TÉLÉCHARGER LA FACTURE PDF (PAR NUMÉRO)
    // ============================================
    /**
     * Télécharger la facture PDF à partir du numéro de commande.
     *
     * Endpoint : GET /api/v1/orders/by-number/{orderNumber}/invoice
     *
     * @param string $orderNumber
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function invoiceByNumber($orderNumber)
    {
        try {
            $user = Auth::user();

            $order = Order::with([
                'user.profile',
                'items.product',
                'items.variant',
                'shippingAddress',
                'billingAddress',
                'payments',
            ])
                ->where('user_id', $user->id)
                ->where('order_number', $orderNumber)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Commande introuvable.',
                ], 404);
            }

            return $this->generateInvoicePdf($order);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la génération de la facture.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // ============================================
    // MÉTHODES PRIVÉES
    // ============================================

    private function buildCheckoutItems(array $items, bool $lockForUpdate = false): array
    {
        $checkoutItems = [];
        $stockDeductions = [];
        $groups = [];
        $subtotal = 0;
        $mergedItems = [];

        foreach ($items as $item) {
            $key = (int) $item['product_id'] . ':' . (int) ($item['variant_id'] ?? 0);
            if (!isset($mergedItems[$key])) {
                $mergedItems[$key] = [
                    'product_id' => (int) $item['product_id'],
                    'variant_id' => isset($item['variant_id']) ? (int) $item['variant_id'] : null,
                    'quantity' => 0,
                ];
            }
            $mergedItems[$key]['quantity'] += (int) $item['quantity'];
            if ($mergedItems[$key]['quantity'] > 100) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => ['La quantité totale d’un même article ne peut pas dépasser 100.'],
                ]);
            }
        }

        foreach (array_values($mergedItems) as $item) {
            $productQuery = Product::visibleInMarketplace()
                ->with('sellerProfile')
                ->whereKey($item['product_id']);
            if ($lockForUpdate) {
                $productQuery->lockForUpdate();
            }
            $product = $productQuery->first();

            if (!$product) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => ["Un produit du panier n’est plus disponible."],
                ]);
            }

            $variant = null;
            if (!empty($item['variant_id'])) {
                $variantQuery = ProductVariant::where('product_id', $product->id)
                    ->where('is_active', true)
                    ->whereKey($item['variant_id']);
                if ($lockForUpdate) {
                    $variantQuery->lockForUpdate();
                }
                $variant = $variantQuery->first();

                if (!$variant) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => ["Une variante du produit '{$product->name}' n’est plus disponible."],
                    ]);
                }
            }

            $quantity = (int) $item['quantity'];
            $stock = $variant ? (int) $variant->stock : (int) $product->stock;
            if ($stock < $quantity) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => ["Stock insuffisant pour le produit '{$product->name}'."],
                ]);
            }

            $unitPrice = (float) ($variant?->price ?? $product->price);
            $discountPrice = $variant?->discount_price !== null
                ? (float) $variant->discount_price
                : ($variant?->price === null && $product->discount_price !== null
                    ? (float) $product->discount_price
                    : null);
            $totalPrice = ($discountPrice ?? $unitPrice) * $quantity;
            $subtotal += $totalPrice;

            $sellerKey = $product->seller_id === null
                ? 'shoppro'
                : 'seller:' . $product->seller_id;
            if (!isset($groups[$sellerKey])) {
                $seller = $product->sellerProfile;
                $groups[$sellerKey] = [
                    'seller_id' => $product->seller_id,
                    'seller' => $seller
                        ? (new PublicSellerResource($seller))->resolve()
                        : null,
                    'label' => $seller?->shop_name ?? 'ShopPro',
                    'subtotal' => 0,
                    'items_count' => 0,
                ];
            }
            $groups[$sellerKey]['subtotal'] += $totalPrice;
            $groups[$sellerKey]['items_count']++;

            $checkoutItems[] = [
                'product_id' => $product->id,
                'seller_id' => $product->seller_id,
                'seller_status' => $product->seller_id ? 'to_accept' : null,
                'product_variant_id' => $variant?->id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount_price' => $discountPrice,
                'total_price' => $totalPrice,
                'product_name' => $product->name,
                'product_image' => $product->main_image,
                'product_sku' => $variant?->sku ?? $product->sku,
                'product_barcode' => $variant?->barcode ?? $product->barcode,
                'variant_name' => $variant?->name,
                'variant_color' => $variant?->color,
                'variant_size' => $variant?->size,
                'item_status' => 'pending',
            ];
            $stockDeductions[] = [
                'product' => $product,
                'variant' => $variant,
                'quantity' => $quantity,
            ];
        }

        return [
            'items' => $checkoutItems,
            'stock_deductions' => $stockDeductions,
            'groups' => array_values($groups),
            'subtotal' => round($subtotal, 2),
        ];
    }

    private function isShippingMethodAvailable(
        ShippingMethod $method,
        UserAddress $address,
    ): bool
    {
        if (!$method->isAvailableForCountry($address->country)) {
            return false;
        }

        if (!empty($method->cities)) {
            $cityIsAllowed = collect($method->cities)->contains(
                fn ($city) => mb_strtolower(trim((string) $city)) === mb_strtolower(trim((string) $address->city))
            );
            if (!$cityIsAllowed) {
                return false;
            }
        }

        if (!empty($method->excluded_areas)) {
            $excluded = collect($method->excluded_areas)
                ->map(fn ($area) => mb_strtolower(trim((string) $area)));
            return !$excluded->contains(mb_strtolower(trim((string) $address->city)))
                && !$excluded->contains(mb_strtolower(trim((string) $address->state)));
        }

        return true;
    }

    private function calculateBaseShippingFee(ShippingMethod $method, float $sellerSubtotal): float
    {
        if ($method->free_shipping_threshold > 0
            && $sellerSubtotal >= $method->free_shipping_threshold) {
            return 0;
        }

        return (float) $method->base_cost;
    }

    private function createQuoteToken(
        int $addressId,
        array $items,
        string $shippingMethod,
        float $subtotal,
        float $shippingFee,
        float $total,
    ): string {
        $payload = [
            'address_id' => $addressId,
            'items' => $this->normalizeQuoteItems($items),
            'shipping_method' => $shippingMethod,
            'subtotal' => round($subtotal, 2),
            'shipping_fee' => round($shippingFee, 2),
            'total' => round($total, 2),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ];
        $encoded = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encoded, (string) config('app.key'));

        return $encoded . '.' . $signature;
    }

    private function assertQuoteTokenMatches(
        string $token,
        int $addressId,
        array $items,
        string $shippingMethod,
        float $subtotal,
        float $shippingFee,
        float $total,
    ): void {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'quote_token' => ['Le devis de livraison est invalide. Recalculez votre panier.'],
            ]);
        }

        [$encoded, $signature] = $parts;
        $expectedSignature = hash_hmac('sha256', $encoded, (string) config('app.key'));
        $payload = json_decode(base64_decode(strtr($encoded, '-_', '+/')), true);

        $matches = hash_equals($expectedSignature, $signature)
            && is_array($payload)
            && ($payload['expires_at'] ?? 0) >= now()->timestamp
            && ($payload['address_id'] ?? null) === $addressId
            && ($payload['shipping_method'] ?? null) === $shippingMethod
            && ($payload['items'] ?? null) === $this->normalizeQuoteItems($items)
            && (float) ($payload['subtotal'] ?? -1) === round($subtotal, 2)
            && (float) ($payload['shipping_fee'] ?? -1) === round($shippingFee, 2)
            && (float) ($payload['total'] ?? -1) === round($total, 2);

        if (!$matches) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'quote_token' => ['Le panier ou les prix ont changé. Recalculez le devis avant de confirmer.'],
            ]);
        }
    }

    private function normalizeQuoteItems(array $items): array
    {
        $normalized = array_map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'variant_id' => isset($item['variant_id']) ? (int) $item['variant_id'] : null,
            'quantity' => (int) $item['quantity'],
        ], $items);
        usort($normalized, fn (array $a, array $b) =>
            [$a['product_id'], $a['variant_id'] ?? 0] <=> [$b['product_id'], $b['variant_id'] ?? 0]
        );

        return $normalized;
    }

    /**
     * Générer et retourner le PDF de la facture.
     */
    private function generateInvoicePdf(Order $order)
    {
        // Vérifier que dompdf est disponible
        if (!class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
            return response()->json([
                'success' => false,
                'message' => 'Le générateur de PDF n\'est pas installé sur le serveur.',
            ], 500);
        }

        $data = [
            'order' => $order,
            'user' => $order->user,
            'items' => $order->items,
            'shippingAddress' => $order->shippingAddress,
            'billingAddress' => $order->billingAddress,
            'payments' => $order->payments,
            'generated_at' => now(),
            'invoice_number' => 'FAC-' . $order->order_number,
        ];

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView(
            'invoices.order',
            $data
        )->setPaper('A4', 'portrait');

        $filename = 'facture-' . $order->order_number . '.pdf';

        return $pdf->download($filename);
    }
}