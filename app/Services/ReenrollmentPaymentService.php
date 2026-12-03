<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ReenrollmentPayment;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReenrollmentPaymentService
{
    public function __construct(
        protected RegistrationStatusService $statusService,
        protected WhatsappNotificationService $notificationService
    ) {
    }

    public function addPayment(
        Registration $registration,
        int $amount,
        ?User $receiver = null,
        ?string $paymentMethod = null,
        ?string $referenceNumber = null,
        ?string $notes = null,
        array $auditContext = [],
        ?string $idempotencyKey = null
    ): ReenrollmentPayment {
        if ($amount <= 0) {
            throw new InvalidArgumentException(
                'Nominal pembayaran harus lebih dari 0.'
            );
        }

        return DB::transaction(function () use (
            $registration,
            $amount,
            $receiver,
            $paymentMethod,
            $referenceNumber,
            $auditContext,
            $notes,
            $idempotencyKey
        ) {
            /*
             * Lock registration agar pembayaran dan perubahan status
             * tidak bertabrakan dengan request lain.
             */
            $registration = Registration::query()
                ->with([
                    'period',
                ])
                ->lockForUpdate()
                ->findOrFail($registration->id);

            /*
            * Idempotensi pembayaran:
            * request yang sama tidak boleh mencatat transaksi dua kali.
            *
            * Lock registration memastikan request untuk pendaftaran
            * yang sama diproses secara berurutan.
            */
            if ($idempotencyKey !== null) {
                $existingPayment = ReenrollmentPayment::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingPayment !== null) {
                    $sameRequest =
                        (int) $existingPayment->registration_id === (int) $registration->id
                        && (int) $existingPayment->amount === $amount
                        && $existingPayment->payment_method === $paymentMethod
                        && $existingPayment->reference_number === $referenceNumber
                        && $existingPayment->notes === $notes
                        && (
                            $existingPayment->received_by === null
                                ? $receiver === null
                                : (int) $existingPayment->received_by === $receiver?->id
                        );

                    if (! $sameRequest) {
                        throw new InvalidArgumentException(
                            'Identitas transaksi sudah digunakan untuk pembayaran berbeda.'
                        );
                    }

                    return $existingPayment;
                }
            }

            if (
                ! $registration->period
                || $registration->period->status !== 'OPEN'
                || ! $registration->period->is_active
            ) {
                throw new InvalidArgumentException(
                    'Periode SPMB tidak aktif atau tidak dibuka.'
                );
            }

            if (! in_array($registration->status, ['ACCEPTED', 'REENROLLED'], true)) {
                throw new InvalidArgumentException(
                    'Pembayaran daftar ulang hanya dapat dilakukan untuk pendaftar berstatus ACCEPTED atau REENROLLED.'
                );
            }

            $requiredFee = $this->requiredFee($registration);

            if ($requiredFee <= 0) {
                throw new InvalidArgumentException(
                    'Biaya daftar ulang belum dikonfigurasi.'
                );
            }

            /*
             * Hitung pembayaran yang sudah masuk.
             */
            $totalPaid = (int) ReenrollmentPayment::query()
                ->where(
                    'registration_id',
                    $registration->id
                )
                ->sum('amount');

            $remaining = max(
                0,
                $requiredFee - $totalPaid
            );

            if ($remaining <= 0) {
                throw new InvalidArgumentException(
                    'Biaya daftar ulang sudah lunas.'
                );
            }

            if ($amount > $remaining) {
                throw new InvalidArgumentException(
                    "Nominal pembayaran melebihi sisa tagihan {$remaining}."
                );
            }

            /*
             * Simpan transaksi pembayaran.
             */
            $payment = ReenrollmentPayment::create([
                'registration_id' => $registration->id,
                'amount' => $amount,
                'paid_at' => now(),
                'payment_method' => $paymentMethod,
                'reference_number' => $referenceNumber,
                'received_by' => $receiver?->id,
                'notes' => $notes,
                'idempotency_key' => $idempotencyKey,
            ]);

            $newTotalPaid = $totalPaid + $amount;

            $newRemaining = max(
                0,
                $requiredFee - $newTotalPaid
            );

            /*
             * Activity log pembayaran.
             */
           ActivityLog::create([
                'user_id' => $receiver?->id,
                'registration_id' => $registration->id,
                'action' => 'REENROLLMENT_PAYMENT',
                'description' => 'Pembayaran daftar ulang dicatat.',
                'metadata' => [
                    'payment_id' => $payment->id,
                    'amount' => $amount,
                    'required_fee' => $requiredFee,
                    'total_paid' => $newTotalPaid,
                    'remaining' => $newRemaining,
                ],
                'ip_address' =>
                    $auditContext['ip_address'] ?? null,
                'user_agent' =>
                    $auditContext['user_agent'] ?? null,
            ]);

            /*
             * Jika sudah lunas:
             *
             * 1. ubah status ACCEPTED -> REENROLLED
             * 2. refresh registration
             * 3. antrekan notifikasi diproses berdasarkan transaksi pembayaran
             */
            if ($registration->status === 'ACCEPTED') {
                $registration = $this->statusService->change(
                    $registration,
                    'REENROLLED',
                    $receiver,
                    'Pembayaran daftar ulang pertama telah diterima.',
                    $auditContext
                );

                $registration->refresh();
            }

            $notificationEvent = $totalPaid === 0
                ? 'reenrollment_first_payment'
                : ($newRemaining === 0
                    ? 'reenrollment_payment_paid_off'
                    : 'reenrollment_payment_received');

            $this->notificationService->queuePayment(
                $payment,
                $notificationEvent,
                [
                    $registration->full_name,
                    $registration->registration_number,
                    $registration->major->name,
                    'Rp'.number_format($amount, 0, ',', '.'),
                    'Rp'.number_format($newTotalPaid, 0, ',', '.'),
                    'Rp'.number_format($newRemaining, 0, ',', '.'),
                    $newRemaining === 0 ? 'Lunas' : 'Belum Lunas',
                ],
                'Notifikasi pembayaran daftar ulang.'
            );

            return $payment->refresh();
        });
    }

    public function requiredFee(
        Registration $registration
    ): int {
        $registration->loadMissing('period');

        return (int) (
            $registration->period?->default_reenroll_fee
            ?? 0
        );
    }

    public function totalPaid(
        Registration $registration
    ): int {
        return (int) $registration
            ->reenrollmentPayments()
            ->sum('amount');
    }

    public function remaining(
        Registration $registration
    ): int {
        return max(
            0,
            $this->requiredFee($registration)
                - $this->totalPaid($registration)
        );
    }

    public function isPaidOff(
        Registration $registration
    ): bool {
        $requiredFee = $this->requiredFee(
            $registration
        );

        return $requiredFee > 0
            && $this->totalPaid($registration) >= $requiredFee;
    }
}