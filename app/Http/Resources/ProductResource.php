<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Magazzino del prodotto (solo fisici senza varianti; con varianti conta quello delle varianti)
        $stock = $this->type === 'physical'
            ? Product::stockInfo($this->stock_quantity !== null ? (int) $this->stock_quantity : null)
            : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'image_url' => $this->image_url,
            'type' => $this->type,
            'base_price' => (float) $this->base_price,
            'weight_grams' => $this->type === 'physical' ? $this->weight_grams : null,

            'has_keys' => $this->when(
                isset($this->resource->has_keys),
                (bool) $this->resource->has_keys
            ),

            'stock_status' => $stock['status'] ?? null,
            'stock_left' => $stock['left'] ?? null,
            'is_sold_out' => $this->resource->isSoldOut(),

            'variants' => ProductVariantResource::collection(
                $this->whenLoaded('variants')
            ),
        ];
    }
}