<?php

namespace Tests\Feature;

use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductVariant;
use App\Models\Catalog\Stock;
use App\Models\Catalog\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockInventorySyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_variant_sales_and_cancellations_keep_inventory_and_catalog_quantities_in_sync(): void
    {
        [$product, $variant, $warehouse] = $this->createCatalogFixture();
        $otherWarehouse = Warehouse::create([
            'name' => 'Second entrepôt de test',
            'code' => 'WH-' . uniqid(),
            'address_line1' => '2 rue du test',
            'city' => 'Yaoundé',
        ]);
        Stock::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'product_variant_id' => null,
            'quantity' => 6,
            'reserved_quantity' => 0,
            'available_quantity' => 6,
            'min_quantity' => 1,
            'is_active' => true,
        ]);
        $variantStock = Stock::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'reserved_quantity' => 0,
            'available_quantity' => 2,
            'min_quantity' => 1,
            'is_active' => true,
        ]);
        $otherVariantStock = Stock::create([
            'product_id' => $product->id,
            'warehouse_id' => $otherWarehouse->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'reserved_quantity' => 0,
            'available_quantity' => 2,
            'min_quantity' => 1,
            'is_active' => true,
        ]);

        Stock::syncCatalogQuantities($product->id, $variant->id);
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(4, $variant->fresh()->stock);

        $reference = Stock::orderLineReference(1, $product->id, $variant->id);
        $this->assertTrue(Stock::consumeAvailableForSale(
            $product->id,
            $variant->id,
            3,
            null,
            $reference,
        ));

        $this->assertSame(7, $product->fresh()->stock);
        $this->assertSame(1, $variant->fresh()->stock);
        $this->assertSame(0, $variantStock->fresh()->available_quantity);
        $this->assertSame(1, $otherVariantStock->fresh()->available_quantity);

        $this->assertTrue(Stock::restockCancelledSale(
            $product->id,
            $variant->id,
            3,
            null,
            $reference,
        ));
        $this->assertTrue(Stock::restockCancelledSale(
            $product->id,
            $variant->id,
            3,
            null,
            $reference,
        ));

        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(4, $variant->fresh()->stock);
        $this->assertSame(2, $variantStock->fresh()->available_quantity);
        $this->assertSame(2, $otherVariantStock->fresh()->available_quantity);
        $this->assertDatabaseHas('stock_movements', [
            'product_variant_id' => $variant->id,
            'type' => 'sale',
            'quantity' => -2,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_variant_id' => $variant->id,
            'type' => 'return',
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_variant_id' => $variant->id,
            'type' => 'return',
            'quantity' => 1,
        ]);
        $this->assertSame(2, DB::table('stock_movements')
            ->where('reference', $reference)
            ->where('type', 'return')
            ->count());
    }

    public function test_sale_cannot_exceed_detailed_available_inventory(): void
    {
        [$product, $variant, $warehouse] = $this->createCatalogFixture();
        Stock::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'product_variant_id' => $variant->id,
            'quantity' => 2,
            'reserved_quantity' => 1,
            'available_quantity' => 1,
            'min_quantity' => 0,
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);
        Stock::consumeAvailableForSale(
            $product->id,
            $variant->id,
            2,
            null,
            Stock::orderLineReference(1, $product->id, $variant->id),
        );
    }

    public function test_variant_sale_cannot_consume_stock_recorded_for_another_sku(): void
    {
        [$product, $variant, $warehouse] = $this->createCatalogFixture();
        Stock::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'product_variant_id' => null,
            'quantity' => 5,
            'reserved_quantity' => 0,
            'available_quantity' => 5,
            'min_quantity' => 0,
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);
        Stock::consumeAvailableForSale(
            $product->id,
            $variant->id,
            1,
            null,
            Stock::orderLineReference(1, $product->id, $variant->id),
        );
    }

    private function createCatalogFixture(): array
    {
        $category = Category::create([
            'name' => 'Électronique',
            'slug' => 'electronique-' . uniqid(),
        ]);
        $product = Product::create([
            'name' => 'Téléphone',
            'slug' => 'telephone-' . uniqid(),
            'price' => 100,
            'sku' => 'SKU-' . uniqid(),
            'category_id' => $category->id,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'VAR-' . uniqid(),
            'name' => '128 Go',
        ]);
        $warehouse = Warehouse::create([
            'name' => 'Entrepôt de test',
            'code' => 'WH-' . uniqid(),
            'address_line1' => '1 rue du test',
            'city' => 'Douala',
        ]);

        return [$product, $variant, $warehouse];
    }
}
