<?php

namespace Tests\Feature;

use App\Models\AdmissionPath;
use App\Models\Major;
use App\Models\PpdbPeriod;
use App\Models\Registration;
use App\Models\School;
use App\Models\User;
use App\Models\WhatsappLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdminWhatsappLogTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guest_cannot_access_whatsapp_log_page(): void
    {
        $this->get(
            route('admin.whatsapp-logs.index')
        )->assertRedirect(
            route('login')
        );
    }

    public function test_admin_can_access_whatsapp_log_page(): void
    {
        [$user, $period] = $this->makeFixture();

        $this->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                ])
            )
            ->assertOk()
            ->assertSee('Riwayat WhatsApp')
            ->assertSee('Log Pengiriman');
    }

    public function test_whatsapp_log_only_uses_selected_period(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $registration = $this->makeRegistration(
            $period,
            $path,
            $major,
            'PENDAFTAR PERIODE AKTIF'
        );

        $this->makeWhatsappLog(
            $registration,
            'SUCCESS',
            'registration_success',
            '081211110001',
            'wamid.active'
        );

        /*
         * ---------------------------------------------------------
         * Periode kedua.
         * ---------------------------------------------------------
         */
        $otherSchool = School::create([
            'name' => 'SMK WHATSAPP OTHER TEST',
        ]);

        $otherPeriod = PpdbPeriod::create([
            'school_id' => $otherSchool->id,
            'name' => '2028/2029',
            'year_start' => 2028,
            'year_end' => 2029,
            'status' => 'OPEN',
            'is_active' => false,
            'number_year' => 2028,
        ]);

        $otherPath = AdmissionPath::create([
            'period_id' => $otherPeriod->id,
            'name' => 'UMUM',
            'code' => 'UMUM',
            'is_active' => true,
        ]);

        $otherMajor = Major::create([
            'school_id' => $otherSchool->id,
            'code' => 'OTH',
            'name' => 'JURUSAN OTHER',
            'is_active' => true,
        ]);

        $otherRegistration = $this->makeRegistration(
            $otherPeriod,
            $otherPath,
            $otherMajor,
            'PENDAFTAR PERIODE LAIN'
        );

        $this->makeWhatsappLog(
            $otherRegistration,
            'SUCCESS',
            'registration_success',
            '081211119999',
            'wamid.other'
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                ])
            );

        $response
            ->assertOk()
            ->assertSee('PENDAFTAR PERIODE AKTIF')
            ->assertDontSee('PENDAFTAR PERIODE LAIN')
            ->assertSee('081211110001')
            ->assertDontSee('081211119999');
    }

    public function test_whatsapp_log_can_filter_status(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $successRegistration = $this->makeRegistration(
            $period,
            $path,
            $major,
            'CALON WA BERHASIL'
        );

        $failedRegistration = $this->makeRegistration(
            $period,
            $path,
            $major,
            'CALON WA GAGAL'
        );

        $this->makeWhatsappLog(
            $successRegistration,
            'SUCCESS',
            'registration_success',
            '081222220001',
            'wamid.success'
        );

        $this->makeWhatsappLog(
            $failedRegistration,
            'FAILED',
            'registration_success',
            '081222220002',
            null
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                    'status' => 'FAILED',
                ])
            );

        $response
            ->assertOk()
            ->assertSee('CALON WA GAGAL')
            ->assertDontSee('CALON WA BERHASIL');
    }

    public function test_whatsapp_log_can_filter_message_type(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $registrationSuccess = $this->makeRegistration(
            $period,
            $path,
            $major,
            'CALON REGISTRATION MESSAGE'
        );

        $registrationAccepted = $this->makeRegistration(
            $period,
            $path,
            $major,
            'CALON ACCEPTED MESSAGE'
        );

        $this->makeWhatsappLog(
            $registrationSuccess,
            'SUCCESS',
            'registration_success',
            '081233330001',
            'wamid.registration'
        );

        $this->makeWhatsappLog(
            $registrationAccepted,
            'SUCCESS',
            'registration_accepted',
            '081233330002',
            'wamid.accepted'
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                    'message_type' => 'registration_accepted',
                ])
            );

        $response
            ->assertOk()
            ->assertSee('CALON ACCEPTED MESSAGE')
            ->assertDontSee('CALON REGISTRATION MESSAGE');
    }

    public function test_whatsapp_log_can_search_registration_name(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $target = $this->makeRegistration(
            $period,
            $path,
            $major,
            'BUDI WHATSAPP TARGET'
        );

        $other = $this->makeRegistration(
            $period,
            $path,
            $major,
            'SITI WHATSAPP OTHER'
        );

        $this->makeWhatsappLog(
            $target,
            'SUCCESS',
            'registration_success',
            '081244440001',
            'wamid.budi'
        );

        $this->makeWhatsappLog(
            $other,
            'SUCCESS',
            'registration_success',
            '081244440002',
            'wamid.siti'
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                    'q' => 'BUDI WHATSAPP TARGET',
                ])
            );

        $response
            ->assertOk()
            ->assertSee('BUDI WHATSAPP TARGET')
            ->assertDontSee('SITI WHATSAPP OTHER');
    }

    public function test_whatsapp_log_can_search_registration_number(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $registration = $this->makeRegistration(
            $period,
            $path,
            $major,
            'SEARCH NUMBER TEST'
        );

        $this->makeWhatsappLog(
            $registration,
            'SUCCESS',
            'registration_success',
            '081255550001',
            'wamid.number'
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                    'q' => $registration->registration_number,
                ])
            );

        $response
            ->assertOk()
            ->assertSee('SEARCH NUMBER TEST');
    }

    public function test_whatsapp_log_can_search_phone_number(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $registration = $this->makeRegistration(
            $period,
            $path,
            $major,
            'SEARCH PHONE TEST'
        );

        $this->makeWhatsappLog(
            $registration,
            'SUCCESS',
            'registration_success',
            '081266661234',
            'wamid.phone'
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                    'q' => '081266661234',
                ])
            );

        $response
            ->assertOk()
            ->assertSee('SEARCH PHONE TEST')
            ->assertSee('081266661234');
    }

    public function test_whatsapp_log_can_search_provider_message_id(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $registration = $this->makeRegistration(
            $period,
            $path,
            $major,
            'MESSAGE ID TARGET'
        );

        $this->makeWhatsappLog(
            $registration,
            'SUCCESS',
            'registration_success',
            '081277770001',
            'wamid.unique-search-test'
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                    'q' => 'unique-search-test',
                ])
            );

        $response
            ->assertOk()
            ->assertSee('MESSAGE ID TARGET');
    }

    public function test_whatsapp_log_summary_counts_selected_period(): void
    {
        [
            $user,
            $period,
            $path,
            $major,
        ] = $this->makeFixture();

        $pending = $this->makeRegistration(
            $period,
            $path,
            $major,
            'SUMMARY PENDING'
        );

        $success = $this->makeRegistration(
            $period,
            $path,
            $major,
            'SUMMARY SUCCESS'
        );

        $failed = $this->makeRegistration(
            $period,
            $path,
            $major,
            'SUMMARY FAILED'
        );

        $this->makeWhatsappLog(
            $pending,
            'PENDING',
            'registration_success',
            '081288880001'
        );

        $this->makeWhatsappLog(
            $success,
            'SUCCESS',
            'registration_accepted',
            '081288880002',
            'wamid.summary-success'
        );

        $this->makeWhatsappLog(
            $failed,
            'FAILED',
            'registration_rejected',
            '081288880003'
        );

        $response = $this
            ->actingAs($user)
            ->get(
                route('admin.whatsapp-logs.index', [
                    'period_id' => $period->id,
                ])
            );

        $response->assertOk();

        /*
         * Lebih kuat daripada hanya mencari angka pada HTML.
         * Kita periksa data summary yang benar-benar diberikan
         * controller kepada view.
         */
        $response->assertViewHas(
            'summary',
            function (array $summary): bool {
                return $summary['total'] === 3
                    && $summary['pending'] === 1
                    && $summary['success'] === 1
                    && $summary['failed'] === 1;
            }
        );
    }

    private function makeFixture(): array
    {
        $user = User::factory()->create([
            'role' => 'ADMIN',
            'is_active' => true,
        ]);

        $school = School::create([
            'name' => 'SMK WHATSAPP LOG TEST',
        ]);

        $period = PpdbPeriod::create([
            'school_id' => $school->id,
            'name' => '2027/2028',
            'year_start' => 2027,
            'year_end' => 2028,
            'status' => 'OPEN',
            'is_active' => true,
            'number_year' => 2027,
        ]);

        $path = AdmissionPath::create([
            'period_id' => $period->id,
            'name' => 'UMUM',
            'code' => 'UMUM',
            'is_active' => true,
        ]);

        $major = Major::create([
            'school_id' => $school->id,
            'code' => 'TST',
            'name' => 'JURUSAN WHATSAPP TEST',
            'is_active' => true,
        ]);

        return [
            $user,
            $period,
            $path,
            $major,
        ];
    }

    private function makeRegistration(
        PpdbPeriod $period,
        AdmissionPath $path,
        Major $major,
        string $name
    ): Registration {
        static $sequence = 0;

        $sequence++;

        return Registration::create([
            'period_id' => $period->id,
            'admission_path_id' => $path->id,
            'major_id' => $major->id,

            'registration_number' =>
                'WA-TEST-'
                .str_pad(
                    (string) $sequence,
                    4,
                    '0',
                    STR_PAD_LEFT
                ),

            'nik' =>
                '3377777777'
                .str_pad(
                    (string) $sequence,
                    6,
                    '0',
                    STR_PAD_LEFT
                ),

            'full_name' => $name,
            'origin_school' => 'SMP WHATSAPP TEST',

            'whatsapp' =>
                '08127777'
                .str_pad(
                    (string) $sequence,
                    4,
                    '0',
                    STR_PAD_LEFT
                ),

            'data_source' => 'ADMIN',
            'status' => 'REGISTERED',
            'registered_at' => now(),
        ]);
    }

    private function makeWhatsappLog(
        Registration $registration,
        string $status,
        string $messageType,
        string $phone,
        ?string $providerMessageId = null
    ): WhatsappLog {
        return WhatsappLog::create([
            'registration_id' => $registration->id,
            'provider' => 'META_CLOUD',
            'phone' => $phone,
            'message_type' => $messageType,
            'message' => 'Pesan WhatsApp feature test.',
            'status' => $status,
            'provider_message_id' => $providerMessageId,
            'attempt_count' => 0,
        ]);
    }

    public function test_display_summary_and_filters_are_consistent(): void
    {
        [$user, $period, $path, $major] = $this->makeFixture();
        $guard = ['attempt_count' => 1, 'outbound_started_at' => now()->subMinute(), 'outbound_retryable' => false];
        $confirmed = array_merge($guard, ['outbound_state' => 'CONFIRMED', 'status' => 'SUCCESS']);
        $cases = [
            'WAITING' => [],
            'PROCESSING' => array_merge($guard, ['outbound_state' => 'IN_FLIGHT']),
            'ACCEPTED' => array_merge($confirmed, ['delivery_status' => 'ACCEPTED']),
            'SENT' => array_merge($confirmed, ['delivery_status' => 'SENT']),
            'DELIVERED' => array_merge($confirmed, ['delivery_status' => 'DELIVERED']),
            'READ' => array_merge($confirmed, ['delivery_status' => 'READ']),
            'DELIVERY_FAILED' => array_merge($confirmed, ['delivery_status' => 'FAILED']),
            'RETRYABLE_FAILURE' => array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'RETRYABLE_FAILURE', 'outbound_retryable' => true]),
            'OUTBOUND_FAILED' => array_merge($guard, ['status' => 'FAILED', 'outbound_state' => 'PERMANENT_FAILURE']),
            'VERIFY' => array_merge($guard, ['outbound_state' => 'UNCERTAIN', 'status' => 'SUCCESS', 'provider_message_id' => null]),
            'FAKE_SUCCESS' => ['status' => 'SUCCESS', 'provider_message_id' => 'fake-message-id', 'delivery_status' => 'READ'],
            'UNKNOWN' => ['status' => 'SUCCESS'],
        ];
        $ids = [];
        $before = [];
        foreach ($cases as $code => $attributes) {
            $registration = $this->makeRegistration($period, $path, $major, 'DISPLAY TEST ' . $code);
            $messageId = in_array($code, ['WAITING', 'PROCESSING', 'RETRYABLE_FAILURE', 'OUTBOUND_FAILED'], true)
                ? null
                : 'wamid.display.' . $code;
            $log = $this->makeWhatsappLog($registration, 'PENDING', 'registration_success', '081299990001', $messageId);
            $log->update($attributes);
            $ids[$code] = $log->id;
            $before[$log->id] = $log->fresh()->getAttributes();
        }
        $this->actingAs($user);
        $expected = array_fill_keys(array_keys($cases), 1);
        $response = $this->get(route('admin.whatsapp-logs.index', ['period_id' => $period->id]));
        $response->assertOk()->assertViewHas('displaySummary', $expected);
        $this->assertSame(12, array_sum($response->viewData('displaySummary')));
        foreach ($ids as $code => $id) {
            $response = $this->get(route('admin.whatsapp-logs.index', ['period_id' => $period->id, 'display_status' => $code]));
            $response->assertOk()->assertViewHas('displaySummary', $expected);
            $this->assertSame(1, $response->viewData('logs')->total());
            $this->assertSame($id, $response->viewData('logs')->first()->id);
            $this->assertSame([$id => $code], $response->viewData('displayStatusById'));
            $response->assertSee(\App\Services\WhatsappDisplayStatusService::LABELS[$code]);
            $dom = new \DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try {
                $this->assertTrue($dom->loadHTML($response->getContent()));
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $xpath = new \DOMXPath($dom);
            $rows = $xpath->query('//tr[@data-whatsapp-log-id="' . $id . '"]');
            $this->assertSame(1, $rows->length, 'Missing or duplicate log row: ' . $code);
            $badges = $xpath->query('.//*[@data-display-status="' . $code . '"]', $rows->item(0));
            $this->assertSame(1, $badges->length, 'Missing or duplicate status badge: ' . $code);
            $this->assertSame(\App\Services\WhatsappDisplayStatusService::LABELS[$code], trim($badges->item(0)->textContent));
            $this->assertSame(1, $xpath->query('.//*[@data-whatsapp-diagnostics]', $rows->item(0))->length);
        }
        foreach ($before as $id => $attributes) {
            $this->assertSame($attributes, WhatsappLog::findOrFail($id)->getAttributes());
        }
    }

    public function test_display_filter_preserves_pagination(): void
    {
        [$user, $period, $path, $major] = $this->makeFixture();
        $ids = [];
        for ($i = 1; $i <= 17; $i++) {
            $registration = $this->makeRegistration($period, $path, $major, 'PAGINATION READ ' . $i);
            $log = $this->makeWhatsappLog($registration, 'SUCCESS', 'registration_success', '081299990001', 'wamid.pagination.' . $i);
            $log->update(['delivery_status' => 'READ']);
            $ids[] = $log->id;
        }
        $registration = $this->makeRegistration($period, $path, $major, 'PAGINATION EXCLUDED');
        $this->makeWhatsappLog($registration, 'PENDING', 'registration_success', '081299990002');
        $params = ['period_id' => $period->id, 'display_status' => 'READ', 'status' => 'SUCCESS'];
        $this->actingAs($user);
        $response = $this->get(route('admin.whatsapp-logs.index', $params));
        $response->assertOk()->assertDontSee('PAGINATION EXCLUDED');
        $logs = $response->viewData('logs');
        $this->assertSame(17, $logs->total());
        $this->assertSame(15, $logs->count());
        $this->assertSame(2, $logs->lastPage());
        $this->assertSame(array_slice(array_reverse($ids), 0, 15), $logs->pluck('id')->all());
        $this->assertStringContainsString('display_status=READ', $logs->nextPageUrl());
        $this->assertStringContainsString('status=SUCCESS', $logs->nextPageUrl());
        $this->assertSame(18, array_sum($response->viewData('displaySummary')));
        $response = $this->get(route('admin.whatsapp-logs.index', array_merge($params, ['page' => 2])));
        $response->assertOk();
        $logs = $response->viewData('logs');
        $this->assertSame(17, $logs->total());
        $this->assertSame(2, $logs->count());
        $this->assertSame(array_slice(array_reverse($ids), 15), $logs->pluck('id')->all());
        $response = $this->get(route('admin.whatsapp-logs.index', array_merge($params, ['status' => 'FAILED'])));
        $response->assertOk();
        $this->assertSame(0, $response->viewData('logs')->total());
        $this->assertSame(17, $response->viewData('displaySummary')['READ']);
    }

    public function test_admin_diagnostics_hide_raw_provider_data(): void
    {
        [$user, $period, $path, $major] = $this->makeFixture();
        $registration = $this->makeRegistration($period, $path, $major, 'DIAGNOSTIC TEST');
        $log = $this->makeWhatsappLog($registration, 'SUCCESS', 'registration_success', '081299990003', 'wamid.diagnostic');
        $log->update([
            'delivery_status' => 'FAILED',
            'delivery_error_code' => '131026',
            'delivery_error_message' => 'PRIVATE_DELIVERY_ERROR_SENTINEL',
            'error_message' => 'PRIVATE_OUTBOUND_ERROR_SENTINEL',
            'response' => 'PRIVATE_RAW_RESPONSE_SENTINEL',
            'delivery_failed_at' => now(),
        ]);
        $before = $log->fresh()->getAttributes();
        $response = $this->actingAs($user)->get(route('admin.whatsapp-logs.index', ['period_id' => $period->id]));
        $response->assertOk()
            ->assertSee('Gagal diterima')
            ->assertSee('Detail teknis')
            ->assertSee('Kode error delivery: 131026')
            ->assertSee('wamid.diagnostic')
            ->assertDontSee('PRIVATE_DELIVERY_ERROR_SENTINEL')
            ->assertDontSee('PRIVATE_OUTBOUND_ERROR_SENTINEL')
            ->assertDontSee('PRIVATE_RAW_RESPONSE_SENTINEL');
        $this->assertSame([$log->id => 'DELIVERY_FAILED'], $response->viewData('displayStatusById'));
        $this->assertSame($before, $log->fresh()->getAttributes());
    }

    public function test_admin_internal_status_labels(): void
    {
        [$user, $period] = $this->makeFixture();
        $this->actingAs($user)->get(route('admin.whatsapp-logs.index', ['period_id' => $period->id]))
            ->assertOk()
            ->assertSeeText('Status Internal')
            ->assertSeeText('Semua Status Internal');
    }

    private function diagnosticsResponse(array $attributes)
    {
        [$user, $period, $path, $major] = $this->makeFixture();
        $registration = $this->makeRegistration($period, $path, $major, 'UI DIAGNOSTICS TEST');
        $log = $this->makeWhatsappLog($registration, 'SUCCESS', 'registration_success', '081299990004', 'wamid.ui.diagnostics');
        $log->update($attributes);
        return $this->actingAs($user)->get(route('admin.whatsapp-logs.index', ['period_id' => $period->id]))->assertOk();
    }

    public function test_admin_confirmed_meta_diagnostics(): void
    {
        $this->diagnosticsResponse([
            'attempt_count' => 1,
            'outbound_state' => 'CONFIRMED',
            'outbound_started_at' => now()->subMinute(),
            'outbound_retryable' => false,
            'delivery_status' => 'READ',
            'sent_at' => now()->subSeconds(50),
            'delivered_at' => now()->subSeconds(40),
            'read_at' => now()->subSeconds(30),
        ])->assertSeeText('Diterima API Meta:')
            ->assertSeeText('Retryable: Tidak')
            ->assertSeeText('Sampai:')
            ->assertSeeText('Dibaca:');
    }

    public function test_admin_historical_fake_diagnostics(): void
    {
        $this->diagnosticsResponse([
            'provider_message_id' => 'fake-message-id',
            'delivery_status' => 'READ',
            'sent_at' => now(),
            'delivered_at' => now(),
            'read_at' => now(),
        ])->assertSeeText('Waktu simulasi:')
            ->assertSeeText('Pesan simulasi. Tidak dikirim melalui API Meta.')
            ->assertDontSeeText('Respons API:')
            ->assertDontSeeText('Diterima API Meta:')
            ->assertDontSeeText('Sampai:')
            ->assertDontSeeText('Dibaca:');
    }

    public function test_admin_verify_diagnostics(): void
    {
        $this->diagnosticsResponse([
            'attempt_count' => 1,
            'outbound_state' => 'UNCERTAIN',
            'outbound_started_at' => now()->subMinute(),
            'outbound_retryable' => false,
            'provider_message_id' => null,
            'sent_at' => now(),
            'delivery_status' => 'READ',
            'read_at' => now(),
        ])->assertSeeText('Status pengiriman belum dapat dipastikan.')
            ->assertSeeText('Jangan mengirim ulang sebelum dilakukan verifikasi.')
            ->assertSeeText('Retryable: Tidak')
            ->assertDontSeeText('Respons API:')
            ->assertDontSeeText('Diterima API Meta:')
            ->assertDontSeeText('Dibaca:');
    }

    public function test_admin_historical_unknown_diagnostics(): void
    {
        $this->diagnosticsResponse([
            'sent_at' => now(),
        ])->assertSeeText('Waktu tercatat:')
            ->assertSeeText('Bukti status pengiriman belum tersedia.')
            ->assertDontSeeText('Respons API:')
            ->assertDontSeeText('Diterima API Meta:');
    }

    public function test_admin_historical_meta_delivery_diagnostics(): void
    {
        $this->diagnosticsResponse([
            'delivery_status' => 'READ',
            'sent_at' => now()->subMinute(),
            'delivered_at' => now()->subSeconds(40),
            'read_at' => now()->subSeconds(30),
        ])->assertSeeText('Waktu tercatat:')
            ->assertSeeText('Sampai:')
            ->assertSeeText('Dibaca:')
            ->assertDontSeeText('Respons API:')
            ->assertDontSeeText('Diterima API Meta:');
    }
}
