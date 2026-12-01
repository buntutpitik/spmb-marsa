<?php

namespace Tests\Unit;

use App\Models\WhatsappLog;
use App\Services\WhatsappOutboundClaimService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsappOutboundClaimEligibilityTest extends TestCase
{
    #[DataProvider('eligibilityCases')]
    public function test_outbound_claim_eligibility(array $attributes, int $maxAttempts, bool $expected): void
    {
        $log = new WhatsappLog($attributes);
        $service = new WhatsappOutboundClaimService();

        $this->assertSame($expected, $service->isEligible($log, $maxAttempts));
    }

    public static function eligibilityCases(): array
    {
        $fresh = [
            'status' => 'PENDING',
            'attempt_count' => 0,
            'outbound_state' => null,
            'outbound_started_at' => null,
            'outbound_retryable' => null,
        ];

        $retry = [
            'status' => 'FAILED',
            'attempt_count' => 1,
            'outbound_state' => 'RETRYABLE_FAILURE',
            'outbound_started_at' => '2026-11-26 12:00:00',
            'outbound_retryable' => true,
        ];

        return [
            'CL-01 fresh pending' => [$fresh, 3, true],
            'CL-02 valid retry' => [$retry, 3, true],
            'CL-03 success' => [array_replace($retry, ['status' => 'SUCCESS']), 3, false],
            'CL-04 in flight' => [array_replace($retry, ['outbound_state' => 'IN_FLIGHT']), 3, false],
            'CL-05 confirmed' => [array_replace($retry, ['outbound_state' => 'CONFIRMED']), 3, false],
            'CL-06 uncertain' => [array_replace($retry, ['outbound_state' => 'UNCERTAIN']), 3, false],
            'CL-07 permanent failure' => [array_replace($retry, ['outbound_state' => 'PERMANENT_FAILURE']), 3, false],
            'CL-08 unknown state' => [array_replace($retry, ['outbound_state' => 'UNKNOWN']), 3, false],
            'CL-09 historical pending' => [array_replace($fresh, ['attempt_count' => 1]), 3, false],
            'CL-10 historical failed' => [array_replace($fresh, ['status' => 'FAILED', 'attempt_count' => 1]), 3, false],
            'CL-11 maximum attempts' => [array_replace($retry, ['attempt_count' => 3]), 3, false],
            'CL-12 invalid maximum' => [$fresh, 0, false],
            'CL-13 negative attempts' => [array_replace($fresh, ['attempt_count' => -1]), 3, false],
            'CL-14 inconsistent status' => [array_replace($retry, ['status' => 'PENDING']), 3, false],
            'CL-15 inconsistent retry flag' => [array_replace($retry, ['outbound_retryable' => false]), 3, false],
            'CL-16 missing timestamp' => [array_replace($retry, ['outbound_started_at' => null]), 3, false],
            'CL-17 unexpected guard metadata' => [array_replace($fresh, ['outbound_retryable' => false]), 3, false],
            'CL-18 retry without attempt' => [array_replace($retry, ['attempt_count' => 0]), 3, false],
        ];
    }
}
