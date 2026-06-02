<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Offer;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\Storage;

class OfferService
{
    public function __construct(private CompanySettingService $companySettingService)
    {
    }

    public function getAllForUser(User $user, ?string $discountType = null, ?string $status = null): array
    {
        $company = $this->companySettingService->getCompanyForUser($user);

        $query = Offer::where('company_id', $company->id);

        if ($discountType && $discountType !== 'all') {
            $query->where('discount_type', $discountType);
        }

        if ($status && $status !== 'all') {
            if ($status === 'Active') {
                $query->where('is_active', true);
            } elseif ($status === 'Inactive') {
                $query->where('is_active', false);
            }
        }

        $offers = $query
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Offer $offer) => $this->formatOffer($offer));

        return [
            'offers' => $offers,
            'summary' => [
                'total_offers' => $offers->count(),
                'active_offers' => $offers->where('is_active', true)->count(),
                'product_offers' => $offers->where('discount_type', 'product')->count(),
                'order_offers' => $offers->where('discount_type', 'order')->count(),
            ],
            'filters' => [
                'discount_types' => ['product', 'order'],
                'statuses' => ['Active', 'Inactive'],
            ],
        ];
    }

    public function getForUser(User $user, int $id): array
    {
        $offer = $this->findForUser($user, $id);
        $offer->load(['items:id,item_number,description,category,sub_category,selling_price']);

        return $this->formatOffer($offer);
    }

    public function createForUser(User $user, array $data): array
    {
        $company = $this->companySettingService->getCompanyForUser($user);

        if (trim((string) ($data['name'] ?? '')) === '') {
            throw new Exception('Offer name is required.');
        }

        $discountType = $data['discount_type'] ?? 'product';
        $discountRules = $this->normalizeDiscountRules($data['discount_rules'] ?? null);
        $itemIds = is_array($data['item_ids'] ?? null) ? $data['item_ids'] : [];
        $this->validateDiscountRulesForType($discountType, $discountRules, $itemIds);

        $offer = Offer::create([
            'company_id' => $company->id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'days_of_week_enabled' => (bool) ($data['days_of_week_enabled'] ?? false),
            'days_of_week' => $data['days_of_week'] ?? [],
            'expiration_enabled' => (bool) ($data['expiration_enabled'] ?? false),
            'expiration_date' => $data['expiration_date'] ?? null,
            'discount_type' => $discountType,
            'discount_rules' => $discountRules,
            'is_active' => $data['is_active'] ?? true,
        ]);

        if ($discountType === 'order') {
            $offer->items()->detach();
        } elseif (array_key_exists('item_ids', $data)) {
            $this->syncItems($company->id, $offer, $data['item_ids'] ?? []);
        }

        return $this->formatOffer($offer->fresh()->load(['items:id,item_number,description,category,sub_category,selling_price']));
    }

    public function updateForUser(User $user, int $id, array $data): array
    {
        $offer = $this->findForUser($user, $id);

        $payload = [];
        $fields = [
            'name', 'description', 'days_of_week_enabled', 'days_of_week',
            'expiration_enabled', 'expiration_date', 'discount_type',
            'discount_rules', 'is_active',
        ];

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }

        if (array_key_exists('discount_rules', $data)) {
            $payload['discount_rules'] = $this->normalizeDiscountRules($data['discount_rules']);
        }

        $discountType = $payload['discount_type'] ?? $offer->discount_type;
        $rulesToValidate = $payload['discount_rules'] ?? array_merge(
            $this->defaultDiscountRules(),
            $offer->discount_rules ?? []
        );
        $itemIds = array_key_exists('item_ids', $data)
            ? (is_array($data['item_ids']) ? $data['item_ids'] : [])
            : ($discountType === 'product'
                ? $offer->items()->pluck('items.id')->all()
                : null);
        $this->validateDiscountRulesForType($discountType, $rulesToValidate, $itemIds);

        if ($payload !== []) {
            $offer->update($payload);
            $offer->refresh();
        }

        if ($discountType === 'order') {
            $offer->items()->detach();
        } elseif (array_key_exists('item_ids', $data)) {
            $company = $this->companySettingService->getCompanyForUser($user);
            $this->syncItems($company->id, $offer, $data['item_ids'] ?? []);
        }

        return $this->formatOffer($offer->fresh()->load(['items:id,item_number,description,category,sub_category,selling_price']));
    }

    public function deleteForUser(User $user, int $id): void
    {
        $this->findForUser($user, $id)->delete();
    }

    public function defaultDiscountRules(): array
    {
        return [
            'buy_x_percent_off_all' => [
                'enabled' => true,
                'buy_quantity' => 0,
                'product_id' => null,
                'product_name' => '',
                'percent_off' => 0,
            ],
            'set_percent_selected' => [
                'enabled' => false,
                'percent_off' => 0,
                'product_name' => '',
            ],
            'bargain_bin' => [
                'enabled' => false,
                'price' => 0,
            ],
            'buy_x_fixed_off' => [
                'enabled' => false,
                'buy_quantity' => 0,
                'product_id' => null,
                'product_name' => '',
                'amount_off' => 0,
            ],
            'buy_x_amount_off_each' => [
                'enabled' => false,
                'buy_quantity' => 0,
                'product_id' => null,
                'product_name' => '',
                'amount_off_each' => 0,
            ],
            'order_min_total_percent' => [
                'enabled' => true,
                'min_order_amount' => 0,
                'percent_off' => 0,
            ],
            'order_promo_code_percent' => [
                'enabled' => false,
                'percent_off' => 0,
                'promo_code' => '',
            ],
        ];
    }

    private function findForUser(User $user, int $id): Offer
    {
        $company = $this->companySettingService->getCompanyForUser($user);
        $offer = Offer::where('company_id', $company->id)->where('id', $id)->first();

        if (!$offer) {
            throw new Exception('Offer not found.');
        }

        return $offer;
    }

    /**
     * @param  array<int, int|string>|null  $itemIds
     */
    private function syncItems(int $companyId, Offer $offer, mixed $itemIds): void
    {
        if (!is_array($itemIds)) {
            $offer->items()->detach();

            return;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if ($ids === []) {
            $offer->items()->detach();

            return;
        }

        $valid = Item::where('company_id', $companyId)->whereIn('id', $ids)->pluck('id')->all();
        if (count($valid) !== count($ids)) {
            throw new Exception('One or more selected items are invalid.');
        }

        $offer->items()->sync($valid);
    }

    private function normalizeDiscountRules(?array $rules): array
    {
        $merged = array_merge($this->defaultDiscountRules(), $rules ?? []);

        foreach (['buy_x_percent_off_all', 'buy_x_fixed_off', 'buy_x_amount_off_each'] as $key) {
            if (isset($merged[$key]['product_id'])) {
                $merged[$key]['product_id'] = $merged[$key]['product_id'] !== null && $merged[$key]['product_id'] !== ''
                    ? (int) $merged[$key]['product_id']
                    : null;
            }
        }

        if (isset($merged['order_promo_code_percent']['promo_code'])) {
            $code = trim((string) $merged['order_promo_code_percent']['promo_code']);
            $merged['order_promo_code_percent']['promo_code'] = $code === '' ? '' : strtoupper($code);
        }

        return $merged;
    }

    private function validateDiscountRulesForType(string $discountType, array $rules, ?array $itemIds = null): void
    {
        if ($discountType === 'order') {
            $minEnabled = !empty($rules['order_min_total_percent']['enabled']);
            $promoEnabled = !empty($rules['order_promo_code_percent']['enabled']);

            if (!$minEnabled && !$promoEnabled) {
                throw new Exception('Enable at least one order discount rule (minimum order total or promo code).');
            }

            if ($promoEnabled && trim((string) ($rules['order_promo_code_percent']['promo_code'] ?? '')) === '') {
                throw new Exception('Promo code is required when promo code discount is enabled.');
            }

            return;
        }

        $productRuleKeys = [
            'buy_x_percent_off_all',
            'set_percent_selected',
            'bargain_bin',
            'buy_x_fixed_off',
            'buy_x_amount_off_each',
        ];

        $anyEnabled = false;
        foreach ($productRuleKeys as $key) {
            if (!empty($rules[$key]['enabled'])) {
                $anyEnabled = true;
                break;
            }
        }

        if (!$anyEnabled) {
            throw new Exception('Enable at least one product discount rule.');
        }

        if ($itemIds !== null && $itemIds === []) {
            throw new Exception('Select at least one product for this offer.');
        }
    }

    private function summarizeOfferItems(Offer $offer): string
    {
        if ($offer->relationLoaded('items') && $offer->items->isNotEmpty()) {
            $names = $offer->items->take(3)->map(fn (Item $item) => $item->description ?: $item->item_number)->all();
            $suffix = $offer->items->count() > 3 ? ' +'.($offer->items->count() - 3).' more' : '';

            return implode(', ', $names).$suffix;
        }

        if ($offer->discount_type === 'order') {
            $rules = array_merge($this->defaultDiscountRules(), $offer->discount_rules ?? []);
            $parts = [];
            if (!empty($rules['order_min_total_percent']['enabled'])) {
                $parts[] = 'Min Rs '.($rules['order_min_total_percent']['min_order_amount'] ?? 0)
                    .' → '.($rules['order_min_total_percent']['percent_off'] ?? 0).'%';
            }
            if (!empty($rules['order_promo_code_percent']['enabled'])) {
                $parts[] = 'Promo '.($rules['order_promo_code_percent']['promo_code'] ?? '')
                    .' → '.($rules['order_promo_code_percent']['percent_off'] ?? 0).'%';
            }

            return $parts !== [] ? implode('; ', $parts) : 'Order total discount';
        }

        return ucfirst((string) $offer->discount_type).' offer';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function formatSelectedItems(Offer $offer): array
    {
        if (!$offer->relationLoaded('items')) {
            return [];
        }

        return $offer->items->map(fn (Item $item) => [
            'id' => $item->id,
            'item_number' => $item->item_number,
            'description' => $item->description,
            'category' => $item->category,
            'sub_category' => $item->sub_category,
            'selling_price' => (float) ($item->selling_price ?? 0),
        ])->values()->all();
    }

    private function formatOffer(Offer $offer): array
    {
        return [
            'id' => $offer->id,
            'name' => $offer->name,
            'description' => $offer->description,
            'image_path' => $offer->image_path,
            'image_url' => $offer->image_path
                ? Storage::disk('public')->url($offer->image_path)
                : null,
            'created_at' => $offer->created_at?->format('Y-m-d H:i:s'),
            'created_at_display' => $offer->created_at?->format('d-m-Y'),
            'offer_items' => $this->summarizeOfferItems($offer),
            'status' => $offer->is_active ? 'Active' : 'Inactive',
            'discount_type_label' => $offer->discount_type === 'order' ? 'Order' : 'Product',
            'days_of_week_enabled' => (bool) $offer->days_of_week_enabled,
            'days_of_week' => $offer->days_of_week ?? [],
            'expiration_enabled' => (bool) $offer->expiration_enabled,
            'expiration_date' => $offer->expiration_date?->format('Y-m-d'),
            'discount_type' => $offer->discount_type,
            'discount_rules' => array_merge(
                $this->defaultDiscountRules(),
                $offer->discount_rules ?? []
            ),
            'is_active' => (bool) $offer->is_active,
            'item_ids' => $offer->relationLoaded('items')
                ? $offer->items->pluck('id')->values()->all()
                : [],
            'selected_items' => $this->formatSelectedItems($offer),
        ];
    }
}
