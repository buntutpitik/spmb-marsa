<?php

namespace Tests\Unit;

use App\Enums\WhatsappOutboundState as State;
use PHPUnit\Framework\TestCase;

class WhatsappOutboundStateTest extends TestCase
{
    public function test_outbound_state_definitions(): void
    {
        $this->assertSame([
            'IN_FLIGHT',
            'CONFIRMED',
            'UNCERTAIN',
            'RETRYABLE_FAILURE',
            'PERMANENT_FAILURE',
        ], array_column(State::cases(), 'value'));
    }

    public function test_all_outbound_state_transitions(): void
    {
        $allowed = [
            'IN_FLIGHT' => [
                'CONFIRMED',
                'UNCERTAIN',
                'RETRYABLE_FAILURE',
                'PERMANENT_FAILURE',
            ],
            'RETRYABLE_FAILURE' => ['IN_FLIGHT'],
        ];

        foreach (State::cases() as $current) {
            foreach (State::cases() as $next) {
                $expected = in_array($next->value, $allowed[$current->value] ?? [], true);
                $this->assertSame(
                    $expected,
                    $current->canTransitionTo($next),
                    $current->value . ' -> ' . $next->value
                );
            }
        }
    }

    public function test_only_retryable_failure_allows_retry(): void
    {
        foreach (State::cases() as $state) {
            $this->assertSame(
                $state === State::RETRYABLE_FAILURE,
                $state->allowsRetry()
            );
        }
    }

    public function test_terminal_states_are_correctly_identified(): void
    {
        $terminal = [State::CONFIRMED, State::UNCERTAIN, State::PERMANENT_FAILURE];
        foreach (State::cases() as $state) {
            $this->assertSame(in_array($state, $terminal, true), $state->isTerminal());
        }
    }

    public function test_in_flight_does_not_allow_retry(): void
    {
        $this->assertFalse(State::IN_FLIGHT->allowsRetry());
        $this->assertFalse(State::IN_FLIGHT->canTransitionTo(State::IN_FLIGHT));
        $this->assertFalse(State::IN_FLIGHT->isTerminal());
    }

    public function test_unknown_state_is_not_recognized(): void
    {
        $this->assertNull(State::tryFrom('UNKNOWN'));
        $this->assertNull(State::tryFrom(''));
        $this->assertNull(State::tryFrom('in_flight'));
    }
}
