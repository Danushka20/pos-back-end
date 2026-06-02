<?php

namespace App\Services;

use App\Models\AlertSetting;
use App\Models\User;
use Exception;

class AlertSettingService
{
    public function getForUser(User $user): array
    {
        return $this->formatSetting($this->getOrCreateSetting($user));
    }

    public function updateForUser(User $user, array $data): array
    {
        $setting = $this->getOrCreateSetting($user);
        $payload = [];

        if (array_key_exists('expiry_alert_period_days', $data)) {
            $days = (int) $data['expiry_alert_period_days'];
            if ($days < 0 || $days > 365) {
                throw new Exception('Expiry alert period must be between 0 and 365 days.');
            }
            $payload['expiry_alert_period_days'] = $days;
        }

        if (array_key_exists('cheque_alert_period_days', $data)) {
            $days = (int) $data['cheque_alert_period_days'];
            if ($days < 0 || $days > 365) {
                throw new Exception('Cheque alert period must be between 0 and 365 days.');
            }
            $payload['cheque_alert_period_days'] = $days;
        }

        if ($payload !== []) {
            $setting->update($payload);
        }

        return $this->formatSetting($setting->fresh());
    }

    private function getOrCreateSetting(User $user): AlertSetting
    {
        return AlertSetting::firstOrCreate(
            ['user_id' => $user->id],
            [
                'expiry_alert_period_days' => 7,
                'cheque_alert_period_days' => 10,
            ]
        );
    }

    private function formatSetting(AlertSetting $setting): array
    {
        return [
            'id' => $setting->id,
            'expiry_alert_period_days' => (int) $setting->expiry_alert_period_days,
            'cheque_alert_period_days' => (int) $setting->cheque_alert_period_days,
        ];
    }
}
