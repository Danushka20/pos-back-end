<?php

namespace App\Services;

use App\Models\ItemSetting;
use App\Models\User;

class ItemSettingService
{
    private const BOOLEAN_FIELDS = [
        'allow_auto_number',
        'allow_item_discount',
        'allow_wholesale_price',
        'allow_upload_item_image',
        'allow_variant_in_add_item',
        'allow_quick_add_item_in_sales_screen',
        'allow_favorite_items_on_sales_screen',
        'allow_editing_purchase_price_in_inventory_dashboard',
        'allow_total_price_entry_on_sales_screen',
    ];

    public function getForUser(User $user): array
    {
        $setting = $this->getOrCreateSetting($user);

        return $this->formatSetting($setting);
    }

    public function updateForUser(User $user, array $data): array
    {
        $setting = $this->getOrCreateSetting($user);

        $payload = [];
        foreach (self::BOOLEAN_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = (bool) $data[$field];
            }
        }

        if ($payload !== []) {
            $setting->update($payload);
        }

        return $this->formatSetting($setting->fresh());
    }

    private function getOrCreateSetting(User $user): ItemSetting
    {
        return ItemSetting::firstOrCreate(
            ['user_id' => $user->id],
            [
                'allow_auto_number' => true,
                'allow_item_discount' => true,
                'allow_wholesale_price' => true,
                'allow_upload_item_image' => false,
                'allow_variant_in_add_item' => true,
                'allow_quick_add_item_in_sales_screen' => true,
                'allow_favorite_items_on_sales_screen' => true,
                'allow_editing_purchase_price_in_inventory_dashboard' => true,
                'allow_total_price_entry_on_sales_screen' => true,
            ]
        );
    }

    private function formatSetting(ItemSetting $setting): array
    {
        $data = ['id' => $setting->id];

        foreach (self::BOOLEAN_FIELDS as $field) {
            $data[$field] = (bool) $setting->{$field};
        }

        return $data;
    }
}
