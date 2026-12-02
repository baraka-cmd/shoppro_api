<?php

namespace App\Http\Resources\Api\Seller;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicSellerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $profile = $this->resource;

        return [
            'id' => $profile->id,
            'shop_name' => $profile->shop_name,
            'shop_slug' => $profile->shop_slug,
            'description' => $profile->description,
            'logo_url' => $profile->logo_url,
            'banner_url' => $profile->banner_url,
            'city' => $profile->city,
            'country' => $profile->country,
            'is_verified' => (bool) $profile->is_verified,
            'is_featured' => (bool) $profile->is_featured,
            'average_rating' => (float) $profile->average_rating,
            'reviews_count' => (int) $profile->reviews_count,
            'products_count' => (int) (
                $profile->marketplace_products_count ?? $profile->products_count
            ),
        ];
    }
}
