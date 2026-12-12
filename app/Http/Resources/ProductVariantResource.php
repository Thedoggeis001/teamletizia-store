<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductVariantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $stock = Product::stockInfo($this->stock_quantity !== null ? (int) $this->stock_quantity : null);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'price' => $this->price !== null ? (float) $this->price : null,
            'additional_cost' => $this->additional_cost !== null ? (float) $this->additional_cost : null,
            // in_stock / low_stock / out_of_stock; il numero solo sotto la soglia "Only X left"
            'stock_status' => $stock['status'],
            'stock_left' => $stock['left'],
        ];
    }
}