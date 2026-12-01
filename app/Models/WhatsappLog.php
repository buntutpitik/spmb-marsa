<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappLog extends Model
{
    protected $attributes = [
        'provider' => 'META_CLOUD',
        'status' => 'PENDING',
        'attempt_count' => 0,
    ];

    protected $fillable = [
        'outbound_state',
        'outbound_started_at',
        'outbound_retryable',
        'delivery_status',
        'delivery_sent_at',
        'delivered_at',
        'read_at',
        'delivery_failed_at',
        'delivery_error_code',
        'delivery_error_message',
        'delivery_updated_at',
        'registration_id',
        'reenrollment_payment_id',
        'phone',
        'message_type',
        'message',
        'provider',
        'status',
        'provider_message_id',
        'response',
        'error_message',
        'attempt_count',
        'sent_at',
        'failed_at',
    ];

    protected $casts = [
        'outbound_started_at' => 'datetime',
        'outbound_retryable' => 'boolean',
        'delivery_sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
        'delivery_failed_at' => 'datetime',
        'delivery_updated_at' => 'datetime',
        'attempt_count' => 'integer',
        'sent_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(ReenrollmentPayment::class, 'reenrollment_payment_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    public function webhookEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(WhatsappWebhookEvent::class, 'whatsapp_log_id');
    }
}
