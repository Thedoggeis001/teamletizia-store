<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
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

            'variants' => ProductVariantResource::collection(
                $this->whenLoaded('variants')
            ),
        ];
    }
}