<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Standardized read-only product payload exposed by the /api/v1 external REST API.
 *
 * @mixin Product
 */
class ExternalProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'erp_item_code' => $this->erp_item_code,
            'bizbox_item_code' => $this->bizbox_item_code,
            'philgeps_code' => $this->philgeps_code,
            'stock_card_number' => $this->stock_card_number,
            'unspsc_code' => $this->unspsc_code,
            'noun' => $this->noun,
            'type' => $this->type,
            'material_composition' => $this->material_composition,
            'key_attributes' => $this->key_attributes,
            'size' => $this->size,
            'item_description' => $this->item_description,
            'uom' => $this->uom,
            'unit_price' => (float) $this->unit_price,
            'other_specs' => $this->other_specs,
            'image_path' => $this->image_path,
            'image_url' => $this->image_url,
            'tech_specs_pdf_path' => $this->tech_specs_pdf_path,
            'tech_specs_pdf_url' => $this->tech_specs_pdf_url,
            'internal_category_id' => $this->internal_category_id,
            'internal_category_code' => $this->internal_category_code,
            'internal_category' => $this->internalCategory ? [
                'id' => $this->internalCategory->id,
                'code' => $this->internalCategory->code,
                'name' => $this->internalCategory->name,
            ] : null,
            'category_key' => $this->category_key,
            'category_group' => $this->category_group,
            'category' => $this->category,
            'subcategory' => $this->subcategory,
            'full_category_path' => $this->full_category_path,
            'category_hierarchy' => $this->category_hierarchy,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($this->relationLoaded('priceHistories')) {
            $data['price_history'] = $this->priceHistories->map(fn ($h) => [
                'id' => $h->id,
                'old_price' => $h->old_price !== null ? (float) $h->old_price : null,
                'new_price' => (float) $h->new_price,
                'price_change' => (float) $h->price_change,
                'percentage_change' => (float) $h->percentage_change,
                'reason' => $h->reason,
                'changed_by' => $h->changed_by,
                'effective_date' => $h->effective_date?->toIso8601String(),
            ])->values()->all();
        }

        return $data;
    }
}
