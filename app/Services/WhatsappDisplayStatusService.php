<?php

namespace App\Services;

use App\Models\WhatsappLog;
use Carbon\CarbonInterface;

class WhatsappDisplayStatusService
{
    public const STALE_MINUTES = 5;
    public const MAX_ATTEMPTS = 3;

    public const LABELS = [
        'WAITING' => 'Menunggu pengiriman',
        'PROCESSING' => 'Sedang diproses',
        'ACCEPTED' => 'Diterima API Meta',
        'SENT' => 'Terkirim',
        'DELIVERED' => 'Sampai ke penerima',
        'READ' => 'Dibaca',
        'DELIVERY_FAILED' => 'Gagal diterima',
        'RETRYABLE_FAILURE' => 'Gagal sementara',
        'OUTBOUND_FAILED' => 'Gagal pengiriman',
        'VERIFY' => 'Perlu verifikasi',
        'FAKE_SUCCESS' => 'Simulasi berhasil',
        'UNKNOWN' => 'Status tidak diketahui',
    ];

    public function resolve(WhatsappLog $log, ?CarbonInterface $now = null): string
    {
        $now ??= now();
        $state = $log->outbound_state;
        $status = $log->status;
        $attempts = $log->attempt_count;
        $guarded = $state !== null || $log->outbound_started_at !== null || $log->outbound_retryable !== null;

        if ($state === 'UNCERTAIN') {
            return 'VERIFY';
        }

        if ($guarded) {
            $expectedRetryable = $state === 'RETRYABLE_FAILURE';

            if ($log->provider !== 'META_CLOUD'
                || $attempts < 1
                || $attempts > self::MAX_ATTEMPTS
                || $log->outbound_started_at === null
                || $log->outbound_started_at->gt($now)
                || $log->outbound_retryable !== $expectedRetryable) {
                return 'VERIFY';
            }

            if ($state !== 'CONFIRMED'
                && ($log->provider_message_id !== null || $log->delivery_status !== null)) {
                return 'VERIFY';
            }
        }

        if ($state === 'IN_FLIGHT') {
            return $status === 'PENDING'
                && $log->outbound_started_at !== null
                && $log->outbound_started_at->lte($now)
                && $log->outbound_started_at->gt($now->copy()->subMinutes(self::STALE_MINUTES))
                && $attempts > 0
                && $attempts <= self::MAX_ATTEMPTS
                && $log->outbound_retryable === false
                ? 'PROCESSING' : 'VERIFY';
        }

        if ($state === 'RETRYABLE_FAILURE') {
            if ($status !== 'FAILED' || $attempts <= 0 || $log->outbound_retryable !== true || $log->outbound_started_at === null) {
                return 'VERIFY';
            }
            return $attempts < self::MAX_ATTEMPTS ? 'RETRYABLE_FAILURE' : 'OUTBOUND_FAILED';
        }

        if ($state === 'PERMANENT_FAILURE') {
            return $status === 'FAILED' ? 'OUTBOUND_FAILED' : 'VERIFY';
        }

        if ($guarded && $state !== 'CONFIRMED') {
            return 'VERIFY';
        }

        if ($state === 'CONFIRMED' && ($status !== 'SUCCESS' || $log->provider !== 'META_CLOUD')) {
            return 'VERIFY';
        }

        if ($status === 'SUCCESS') {
            if ($log->provider === 'FAKE' || $log->provider_message_id === 'fake-message-id') {
                return $guarded ? 'VERIFY' : 'FAKE_SUCCESS';
            }

            $id = $log->provider_message_id;
            if ($log->provider !== 'META_CLOUD' || ! is_string($id) || trim($id) === '' || trim($id) !== $id || strlen($id) > 150) {
                return $guarded ? 'VERIFY' : 'UNKNOWN';
            }

            return match ($log->delivery_status) {
                'ACCEPTED' => 'ACCEPTED',
                'SENT' => 'SENT',
                'DELIVERED' => 'DELIVERED',
                'READ' => 'READ',
                'FAILED' => 'DELIVERY_FAILED',
                default => $guarded ? 'VERIFY' : 'UNKNOWN',
            };
        }

        if ($status === 'PENDING' && $attempts === 0) {
            return $log->provider_message_id === null
                && $log->delivery_status === null
                ? 'WAITING' : 'VERIFY';
        }

        if (in_array($status, ['PENDING', 'FAILED'], true)) {
            return 'VERIFY';
        }

        return 'UNKNOWN';
    }
}
