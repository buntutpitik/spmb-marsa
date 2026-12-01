<?php

namespace App\Enums;

enum WhatsappOutboundState: string
{
    case IN_FLIGHT = 'IN_FLIGHT';
    case CONFIRMED = 'CONFIRMED';
    case UNCERTAIN = 'UNCERTAIN';
    case RETRYABLE_FAILURE = 'RETRYABLE_FAILURE';
    case PERMANENT_FAILURE = 'PERMANENT_FAILURE';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::IN_FLIGHT => in_array($next, [
                self::CONFIRMED,
                self::UNCERTAIN,
                self::RETRYABLE_FAILURE,
                self::PERMANENT_FAILURE,
            ], true),
            self::RETRYABLE_FAILURE => $next === self::IN_FLIGHT,
            default => false,
        };
    }

    public function allowsRetry(): bool
    {
        return $this === self::RETRYABLE_FAILURE;
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::CONFIRMED,
            self::UNCERTAIN,
            self::PERMANENT_FAILURE,
        ], true);
    }
}
