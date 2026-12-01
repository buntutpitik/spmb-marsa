<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappWebhookEvent extends Model
{
    protected $fillable = [
        'whatsapp_log_id',
        'event_hash',
        'provider_message_id',
        'phone_number_id',
        'event_type',
        'delivery_status',
        'event_at',
        'error_code',
        'error_message',
        'payload',
        'processed_at',
        'recovery_attempt_count',
        'recovery_last_attempt_at',
    ];

    protected $casts = [
        'event_at' => 'datetime',
        'processed_at' => 'datetime',
        'recovery_attempt_count' => 'integer',
        'recovery_last_attempt_at' => 'datetime',
        'payload' => 'array',
    ];

    public function whatsappLog(): BelongsTo
    {
        return $this->belongsTo(WhatsappLog::class, 'whatsapp_log_id');
    }
}
