<?php

namespace Database\Seeders;

use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\OrderShipment;
use App\Models\Order\OrderStatusHistory;
use App\Models\Seller\SellerProfile;
use App\Models\User;
use App\Models\User\Role;
use App\Models\User\UserAddress;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class GpsMultiSellerDemoSeeder extends Seeder
{
    private const DEMO_PASSWORD = 'password123';
    private const ORDER_NUMBER = 'GPS-MULTI-SELLER-DEMO-001';

    public function run(): void
    {
        if (!app()->environment('local')) {
            throw new RuntimeException(
                'Les données de démonstration GPS sont réservées à APP_ENV=local.',
            );
        }

        DB::transaction(function (): void {
            $clientRole = $this->requiredRole('client');
            $sellerRole = $this->requiredRole('seller');
            $driverRole = $this->requiredRole('delivery_driver');

            $client = $this->getDemoClient($clientRole);
            $driver = $this->getDemoUser(
                'Livreur GPS Démonstration',
                'livreur.gps.demo@shoppro.local',
                $driverRole,
            );
            $address = $this->getDemoAddress($client);

            $sellerDefinitions = [
                [
                    'name' => 'Vendeur Démo Électronique',
                    'email' => 'vendeur.electronique.demo@shoppro.local',
                    'shop_name' => 'Tech Avenir Démo',
                    'shop_slug' => 'tech-avenir-demo',
                    'products' => [
                        [
                            'name' => 'Casque Bluetooth Démonstration',
                            'slug' => 'casque-bluetooth-demo-gps',
                            'sku' => 'GPS-DEMO-TECH-001',
                            'category_slug' => 'electronique',
                            'category_name' => 'Électronique',
                            'price' => 45000,
                        ],
                        [
                            'name' => 'Lampe de bureau Démonstration',
                            'slug' => 'lampe-bureau-demo-gps',
                            'sku' => 'GPS-DEMO-TECH-002',
                            'category_slug' => 'maison-jardin',
                            'category_name' => 'Maison & Jardin',
                            'price' => 18000,
                        ],
                    ],
                ],
                [
                    'name' => 'Vendeur Démo Mode',
                    'email' => 'vendeur.mode.demo@shoppro.local',
                    'shop_name' => 'Mode & Style Démo',
                    'shop_slug' => 'mode-style-demo',
                    'products' => [
                        [
                            'name' => 'Sac urbain Démonstration',
                            'slug' => 'sac-urbain-demo-gps',
                            'sku' => 'GPS-DEMO-MODE-001',
                            'category_slug' => 'mode-vetements',
                            'category_name' => 'Mode & Vêtements',
                            'price' => 28000,
                        ],
                        [
                            'name' => 'Coffret de soins Démonstration',
                            'slug' => 'coffret-soins-demo-gps',
                            'sku' => 'GPS-DEMO-MODE-002',
                            'category_slug' => 'beaute-sante',
                            'category_name' => 'Beauté & Santé',
                            'price' => 16000,
                        ],
                    ],
                ],
                [
                    'name' => 'Vendeur Démo Sport',
                    'email' => 'vendeur.sport.demo@shoppro.local',
                    'shop_name' => 'Sport & Loisirs Démo',
                    'shop_slug' => 'sport-loisirs-demo',
                    'products' => [
                        [
                            'name' => 'Tapis de yoga Démonstration',
                            'slug' => 'tapis-yoga-demo-gps',
                            'sku' => 'GPS-DEMO-SPORT-001',
                            'category_slug' => 'sport-loisirs',
                            'category_name' => 'Sport & Loisirs',
                            'price' => 22000,
                        ],
                        [
                            'name' => 'Panier gourmand Démonstration',
                            'slug' => 'panier-gourmand-demo-gps',
                            'sku' => 'GPS-DEMO-SPORT-002',
                            'category_slug' => 'alimentation',
                            'category_name' => 'Alimentation',
                            'price' => 12000,
                        ],
                    ],
                ],
            ];

            $shipments = [];
            $subtotal = 0;

            foreach ($sellerDefinitions as $sellerDefinition) {
                $seller = $this->getDemoUser(
                    $sellerDefinition['name'],
                    $sellerDefinition['email'],
                    $sellerRole,
                );

                SellerProfile::updateOrCreate(
                    ['user_id' => $seller->id],
                    [
                        'shop_name' => $sellerDefinition['shop_name'],
                        'shop_slug' => $sellerDefinition['shop_slug'],
                        'description' => 'Boutique de démonstration ShopPro.',
                        'city' => 'Yaoundé',
                        'country' => 'Cameroun',
                        'kyc_status' => 'verified',
                        'kyc_verified_at' => now(),
                        'is_active' => true,
                        'is_verified' => true,
                        'onboarding_completed_at' => now(),
                    ],
                );

                $products = [];
                foreach ($sellerDefinition['products'] as $productDefinition) {
                    $category = Category::firstOrCreate(
                        ['slug' => $productDefinition['category_slug']],
                        [
                            'name' => $productDefinition['category_name'],
                            'description' => 'Catégorie de démonstration.',
                            'is_active' => true,
                        ],
                    );

                    $product = Product::updateOrCreate(
                        ['sku' => $productDefinition['sku']],
                        [
                            'name' => $productDefinition['name'],
                            'slug' => $productDefinition['slug'],
                            'short_description' => 'Produit de test multi-vendeur GPS.',
                            'description' => 'Article de démonstration pour tester le catalogue multi-vendeur et le suivi de livraison.',
                            'price' => $productDefinition['price'],
                            'cost_price' => (int) ($productDefinition['price'] * 0.7),
                            'tax_rate' => 0,
                            'stock' => 20,
                            'min_stock' => 1,
                            'category_id' => $category->id,
                            'seller_id' => $seller->id,
                            'is_active' => true,
                            'is_featured' => true,
                            'is_new' => true,
                        ],
                    );
                    $products[] = $product;
                    $subtotal += $product->price;
                }

                $shipments[] = [
                    'seller' => $seller,
                    'products' => $products,
                ];
            }

            $shippingFee = 2000 * count($shipments);
            $order = Order::withTrashed()->firstOrNew([
                'order_number' => self::ORDER_NUMBER,
            ]);
            if ($order->trashed()) {
                $order->restore();
            }
            $order->fill([
                'user_id' => $client->id,
                'shipping_address_id' => $address->id,
                'billing_address_id' => $address->id,
                'subtotal' => $subtotal,
                'discount' => 0,
                'coupon_discount' => 0,
                'shipping_fee' => $shippingFee,
                'tax' => 0,
                'total' => $subtotal + $shippingFee,
                'status' => 'shipped',
                'payment_status' => 'paid',
                'shipping_method' => 'livraison démo GPS',
                'tracking_number' => self::ORDER_NUMBER,
                'estimated_delivery_date' => now()->addDay()->toDateString(),
                'shipped_at' => now(),
                'currency' => 'FCFA',
                'customer_note' => 'Commande de démonstration multi-vendeur GPS.',
            ]);
            $order->save();

            foreach ($shipments as $shipmentDefinition) {
                $seller = $shipmentDefinition['seller'];
                $shipment = OrderShipment::updateOrCreate(
                    [
                        'order_id' => $order->id,
                        'seller_id' => $seller->id,
                    ],
                    [
                        'fulfillment_type' => 'seller',
                        'delivery_driver_id' => $driver->id,
                        'shipping_method' => 'livraison démo GPS',
                        'shipping_fee' => 2000,
                        'status' => 'out_for_delivery',
                        'carrier' => 'ShopPro Démonstration',
                        'tracking_number' => self::ORDER_NUMBER . '-' . $seller->id,
                        'estimated_delivery_at' => now()->addDay(),
                        'shipped_at' => now(),
                    ],
                );
                $shipment->update([
                    'gps_latitude' => 3.8667,
                    'gps_longitude' => 11.5174,
                    'gps_accuracy_meters' => 20,
                    'gps_captured_at' => now(),
                    'gps_received_at' => now(),
                    'gps_source' => 'shoppro_demo',
                ]);

                foreach ($shipmentDefinition['products'] as $product) {
                    OrderItem::updateOrCreate(
                        [
                            'order_id' => $order->id,
                            'product_id' => $product->id,
                        ],
                        [
                            'seller_id' => $seller->id,
                            'order_shipment_id' => $shipment->id,
                            'quantity' => 1,
                            'unit_price' => $product->price,
                            'total_price' => $product->price,
                            'product_name' => $product->name,
                            'product_image' => $product->main_image,
                            'product_sku' => $product->sku,
                            'item_status' => 'shipped',
                            'seller_status' => 'shipped',
                            'seller_shipped_at' => now(),
                        ],
                    );
                }
            }

            $this->recordOrderStatus($order, $client);

            $this->command?->info(
                'Démonstration GPS prête : 3 vendeurs, 6 produits, 1 commande, 3 colis affectés au livreur de test.',
            );
            $this->command?->line('Commande de test : ' . self::ORDER_NUMBER);
        });
    }

    private function requiredRole(string $name): Role
    {
        $role = Role::query()->where('name', $name)->where('is_active', true)->first();
        if (!$role && $name === 'delivery_driver') {
            $role = Role::firstOrCreate(
                ['name' => 'delivery_driver'],
                [
                    'display_name' => 'Livreur',
                    'description' => 'Met à jour les livraisons qui lui sont affectées',
                    'level' => 30,
                    'is_active' => true,
                    'is_system' => true,
                ],
            );
        }

        if (!$role) {
            throw new RuntimeException("Le rôle actif « {$name} » est introuvable.");
        }

        return $role;
    }

    private function getDemoClient(Role $clientRole): User
    {
        $client = User::withTrashed()->where('email', 'jean@example.com')->first();
        if ($client?->trashed()) {
            throw new RuntimeException('Le compte client de démonstration est désactivé.');
        }

        if (!$client) {
            $client = User::create([
                'name' => 'Jean Kamga',
                'email' => 'jean@example.com',
                'password' => Hash::make(self::DEMO_PASSWORD),
                'is_active' => true,
                'email_verified_at' => now(),
            ]);
        }

        if (!$client->is_active) {
            throw new RuntimeException('Le compte client jean@example.com est inactif.');
        }

        $client->roles()->syncWithoutDetaching([$clientRole->id]);

        return $client;
    }

    private function getDemoUser(string $name, string $email, Role $role): User
    {
        $user = User::withTrashed()->where('email', $email)->first();
        if ($user?->trashed()) {
            $user->restore();
        }

        if (!$user) {
            $user = new User();
            $user->email = $email;
        }

        $user->fill([
            'name' => $name,
            'password' => Hash::make(self::DEMO_PASSWORD),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $user->save();
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    private function getDemoAddress(User $client): UserAddress
    {
        return UserAddress::firstOrCreate(
            [
                'user_id' => $client->id,
                'address_line1' => 'Adresse de test GPS ShopPro',
            ],
            [
                'full_name' => $client->name,
                'phone' => '+237600000000',
                'email' => $client->email,
                'city' => 'Yaoundé',
                'state' => 'Centre',
                'country' => 'Cameroun',
                'type' => 'home',
                'is_default' => false,
                'latitude' => 3.848,
                'longitude' => 11.502,
                'delivery_instructions' => 'Adresse de démonstration pour le suivi GPS.',
                'is_active' => true,
            ],
        );
    }

    private function recordOrderStatus(Order $order, User $client): void
    {
        foreach ([
            [
                'old_status' => null,
                'new_status' => 'pending',
                'note' => 'Commande de démonstration GPS créée.',
            ],
            [
                'old_status' => 'pending',
                'new_status' => 'shipped',
                'note' => 'Commande de démonstration GPS remise en livraison.',
            ],
        ] as $status) {
            OrderStatusHistory::firstOrCreate(
                [
                    'order_id' => $order->id,
                    'new_status' => $status['new_status'],
                    'note' => $status['note'],
                ],
                [
                    'user_id' => $client->id,
                    'old_status' => $status['old_status'],
                ],
            );
        }
    }
}
