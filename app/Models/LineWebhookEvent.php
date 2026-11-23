<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * 受け付けた Webhook イベントの記録（webhookEventId で二重処理を防ぐ）。
 * LINE の再送は数日以内に収まるため、古い記録は自動で消す（php artisan model:prune）。
 */
class LineWebhookEvent extends Model
{
    use Prunable;

    protected $guarded = [];

    protected $casts = [
        'is_redelivery' => 'boolean',
    ];

    public function prunable()
    {
        return static::where('created_at', '<', now()->subDays(14));
    }
}
