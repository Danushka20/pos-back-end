<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertSetting extends Model
{
    protected $fillable = [
        'user_id',
        'expiry_alert_period_days',
        'cheque_alert_period_days',
    ];

    protected function casts(): array
    {
        return [
            'expiry_alert_period_days' => 'integer',
            'cheque_alert_period_days' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
