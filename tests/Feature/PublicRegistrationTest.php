<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsappTemplateJob;
use App\Models\PpdbPeriod;
use App\Models\Registration;
use App\Models\WhatsappLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PublicRegistrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_public_registration_can_be_submitted_end_to_end(): void
    {
        Queue::fake();

        /*
         * =========================================================
         * 1. Simulasikan tanggal jalur KHUSUS.
         * =========================================================
         */
        Carbon::setTestNow(
            Carbon::parse(
                '2027-02-15 10:00:00',
                config('app.timezone')
            )
        );

        $now = now();

        /*
         * =========================================================
         * 2. Buat School khusus test.
         * =========================================================
         */
        $schoolId = DB::table('schools')->insertGetId([
            'name' => 'SMK TEST SPMB MARSA',
            'npsn' => '99999999',
            'address' => 'Alamat Test',
            'village' => 'Test',
            'district' => 'Test',
            'city' => 'Kebumen',
            'province' => 'Jawa Tengah',
            'postal_code' => '54311',
            'phone' => null,
            'whatsapp' => null,
            'email' => null,
            'website' => null,
            'logo_path' => null,
            'favicon_path' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 3. Buat periode 2027/2028.
         * =========================================================
         */
        $periodId = DB::table('ppdb_periods')->insertGetId([
            'school_id' => $schoolId,
            'name' => '2027/2028',

            'year_start' => 2027,
            'year_end' => 2028,

            'registration_open' => '2027-01-01',
            'registration_close' => '2027-06-30',

            'status' => 'OPEN',
            'is_active' => true,

            'principal_name' => null,
            'principal_nip' => null,

            'number_prefix' => 'MARSA',
            'number_year' => 2027,
            'number_digits' => 4,
            'include_major_code' => true,

            'default_reenroll_fee' => 250000,

            'notes' => 'Periode otomatis untuk feature test.',
            'archived_at' => null,

            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 4. Buat jalur KHUSUS.
         * =========================================================
         */
        DB::table('admission_paths')->insert([
            'period_id' => $periodId,
            'name' => 'Khusus',
            'code' => 'KHUSUS',

            'start_date' => '2027-01-01',
            'end_date' => '2027-03-31',

            'is_active' => true,
            'sort_order' => 1,

            'description' => null,

            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 5. Buat jalur UMUM.
         * =========================================================
         */
        DB::table('admission_paths')->insert([
            'period_id' => $periodId,
            'name' => 'Umum',
            'code' => 'UMUM',

            'start_date' => '2027-04-01',
            'end_date' => '2027-06-30',

            'is_active' => true,
            'sort_order' => 2,

            'description' => null,

            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 6. Buat jurusan TKRO.
         * =========================================================
         */
        $majorId = DB::table('majors')->insertGetId([
            'school_id' => $schoolId,
            'code' => 'TKRO',
            'name' => 'Teknik Kendaraan Ringan Otomotif',
            'short_name' => 'TKRO',

            'description' => null,
            'icon_path' => null,

            'is_active' => true,
            'sort_order' => 1,

            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 7. Aktifkan TKRO pada periode.
         * =========================================================
         */
        DB::table('period_majors')->insert([
            'period_id' => $periodId,
            'major_id' => $majorId,

            'quota' => null,
            'is_active' => true,

            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 8. Buat master Asal Sekolah aktif.
         * =========================================================
         */
        $originSchoolId = DB::table('origin_schools')
            ->insertGetId([
                'name' => 'SMP FEATURE TEST',
                'type' => 'SMP',
                'is_active' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        /*
         * =========================================================
         * 9. Buat 2 master Keringanan.
         *
         * Keringanan sengaja tetap dibuat dan dihubungkan ke periode
         * untuk membuktikan bahwa data tersebut tidak otomatis
         * tersimpan dari pendaftaran PUBLIC.
         * =========================================================
         */
        $reliefYatimId = DB::table('relief_options')->insertGetId([
            'name' => 'Yatim',
            'slug' => 'test-yatim',
            'description' => null,
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $reliefAlumniId = DB::table('relief_options')->insertGetId([
            'name' => 'Anak Alumni',
            'slug' => 'test-anak-alumni',
            'description' => null,
            'is_active' => true,
            'sort_order' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 10. Hubungkan Keringanan ke periode.
         * =========================================================
         */
        DB::table('period_relief_options')->insert([
            [
                'ppdb_period_id' => $periodId,
                'relief_option_id' => $reliefYatimId,
                'is_active' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'ppdb_period_id' => $periodId,
                'relief_option_id' => $reliefAlumniId,
                'is_active' => true,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        /*
         * =========================================================
         * 11. Buat 2 Program Khusus.
         * =========================================================
         */
        $kkoId = DB::table('special_programs')->insertGetId([
            'name' => 'Kelas Khusus Olahraga (KKO)',
            'slug' => 'test-kko',
            'description' => null,
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $pondokId = DB::table('special_programs')->insertGetId([
            'name' => 'Pondok Pesantren',
            'slug' => 'test-pondok-pesantren',
            'description' => null,
            'is_active' => true,
            'sort_order' => 2,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * =========================================================
         * 12. Hubungkan Program Khusus ke periode.
         * =========================================================
         */
        DB::table('period_special_programs')->insert([
            [
                'ppdb_period_id' => $periodId,
                'special_program_id' => $kkoId,
                'is_active' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'ppdb_period_id' => $periodId,
                'special_program_id' => $pondokId,
                'is_active' => true,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        /*
         * =========================================================
         * 13. Pastikan periode test bisa dibaca model.
         * =========================================================
         */
        $period = PpdbPeriod::query()
            ->findOrFail($periodId);

        $this->assertSame(
            '2027/2028',
            $period->name
        );

        /*
         * =========================================================
         * 14. POST sungguhan ke /daftar.
         *
         * Flow yang diuji:
         *
         * Route
         * -> StorePublicRegistrationRequest
         * -> PublicRegistrationController
         * -> RegistrationService
         * -> AdmissionPathResolver
         * -> database
         *
         * Referral dan Keringanan sengaja ikut disisipkan untuk
         * membuktikan endpoint PUBLIC mengabaikannya.
         * =========================================================
         */
        $response = $this
            ->withServerVariables([
                'REMOTE_ADDR' => '203.0.113.40',
            ])
            ->withHeader(
                'User-Agent',
                'SPMB-MARSA-Public-Audit-Test/1.0'
            )
            ->post(
                route('registration.store'),
                [
                    'period_id' => $periodId,
                    'major_id' => $majorId,

                    'nik' => '3399999999999999',
                    'nisn' => '9999999999',

                    'full_name' => 'TEST FEATURE SPMB MARSA',

                    'same_parent_address' => '0',
                    'parent_hamlet' => 'DUKUH MELATI',
                    'parent_rt' => '003',
                    'parent_rw' => '004',
                    'parent_village' => 'DESA MELATI',
                    'parent_district' => 'GOMBONG',
                    'parent_city' => 'KEBUMEN',
                    'parent_province' => 'JAWA TENGAH',
                    'parent_postal_code' => '54411',

                    'birth_place' => 'Kebumen',
                    'birth_date' => '2009-02-15',

                    'gender' => 'L',
                    'religion' => 'Islam',

                    /*
                     * Asal sekolah sekarang menggunakan master.
                     */
                    'origin_school_id' => (string) $originSchoolId,
                    'origin_school_other' => null,

                    'hamlet' => 'Test',
                    'rt' => '001',
                    'rw' => '002',
                    'village' => 'Desa Test',
                    'district' => 'Kebumen',
                    'city' => 'Kebumen',
                    'province' => 'Jawa Tengah',
                    'postal_code' => '54311',

                    'father_name' => 'AYAH FEATURE TEST',
                    'father_job' => 'Wiraswasta',

                    'mother_name' => 'IBU FEATURE TEST',
                    'mother_job' => 'Ibu Rumah Tangga',

                    'whatsapp' => '081299999999',

                    'graduation_year' => 2026,
                    'graduation_score' => 90,

                    /*
                     * Data internal yang tidak boleh diterima
                     * dari endpoint PUBLIC.
                     */
                    'referrer_name' => 'FEATURE TEST',
                    'referrer_source' => 'TEST',

                    'relief_options' => [
                        $reliefYatimId,
                        $reliefAlumniId,
                    ],

                    /*
                     * Program Khusus tetap boleh dipilih siswa.
                     */
                    'special_programs' => [
                        $kkoId,
                        $pondokId,
                    ],

                    'notes' => 'Automated feature test SPMB MARSA.',
                ]
            );

        /*
         * =========================================================
         * 15. Tidak boleh gagal validation.
         * =========================================================
         */
        $response->assertSessionHasNoErrors();

        /*
         * =========================================================
         * 16. Ambil registration hasil POST.
         * =========================================================
         */
        $registration = Registration::query()
            ->with([
                'period',
                'admissionPath',
                'major',
                'reliefOptions',
                'specialPrograms',
            ])
            ->where('period_id', $periodId)
            ->where('nik', '3399999999999999')
            ->firstOrFail();

        $this->assertDatabaseHas('registrations', [
            'id' => $registration->id,
            'parent_hamlet' => 'DUKUH MELATI',
            'parent_rt' => '003',
            'parent_rw' => '004',
            'parent_village' => 'DESA MELATI',
            'parent_district' => 'GOMBONG',
            'parent_city' => 'KEBUMEN',
            'parent_province' => 'JAWA TENGAH',
            'parent_postal_code' => '54411',
        ]);

        /*
         * =========================================================
         * 16A. WhatsApp notification.
         * =========================================================
         */
        $whatsappLog = WhatsappLog::query()
            ->where('registration_id', $registration->id)
            ->where('message_type', 'REGISTRATION_SUCCESS')
            ->firstOrFail();

        $this->assertSame(
            '081299999999',
            $whatsappLog->phone
        );

        $this->assertSame(
            'PENDING',
            $whatsappLog->status
        );

        $this->assertSame(
            0,
            $whatsappLog->attempt_count
        );

        Queue::assertPushed(
            SendWhatsappTemplateJob::class,
            function ($job) use (
                $whatsappLog,
                $registration
            ) {
                return $job->whatsappLogId === $whatsappLog->id
                    && $job->templateName === 'registration_success'
                    && $job->languageCode === 'id'
                    && $job->bodyParameters === [
                        $registration->full_name,
                        $registration->registration_number,
                        $registration->major->name,
                    ];
            }
        );

        /*
         * =========================================================
         * 17. Validasi registration utama.
         * =========================================================
         */
        $this->assertSame(
            'REGISTERED',
            $registration->status
        );

        $this->assertSame(
            'PUBLIC',
            $registration->data_source
        );

        $this->assertSame(
            $periodId,
            $registration->period_id
        );

        $this->assertSame(
            $majorId,
            $registration->major_id
        );

        /*
         * Snapshot asal sekolah harus menggunakan nama dari master.
         */
        $this->assertSame(
            'SMP FEATURE TEST',
            $registration->origin_school
        );

        /*
         * Resolver harus memilih KHUSUS.
         */
        $this->assertSame(
            'KHUSUS',
            $registration->admissionPath->code
        );

        /*
         * Nomor pendaftaran harus terbentuk.
         */
        $this->assertNotNull(
            $registration->registration_number
        );

        $this->assertStringStartsWith(
            'MARSA-2027-TKRO-',
            $registration->registration_number
        );

        /*
         * =========================================================
         * 18. Public Token.
         * =========================================================
         */
        $this->assertNotNull(
            $registration->public_token
        );

        $this->assertSame(
            26,
            strlen($registration->public_token)
        );

        /*
         * =========================================================
         * 19. Redirect harus menggunakan public token.
         * =========================================================
         */
        $response->assertRedirect(
            route(
                'registration.success',
                [
                    'publicToken' => $registration->public_token,
                ]
            )
        );

        /*
         * =========================================================
         * 20. Referral dari PUBLIC harus diabaikan.
         * =========================================================
         */
        $this->assertNull(
            $registration->referrer_name
        );

        $this->assertNull(
            $registration->referrer_source
        );

        /*
         * =========================================================
         * 21. Keringanan dari PUBLIC harus diabaikan.
         * =========================================================
         */
        $this->assertCount(
            0,
            $registration->reliefOptions
        );

        $this->assertDatabaseMissing(
            'registration_relief_options',
            [
                'registration_id' => $registration->id,
                'relief_option_id' => $reliefYatimId,
            ]
        );

        $this->assertDatabaseMissing(
            'registration_relief_options',
            [
                'registration_id' => $registration->id,
                'relief_option_id' => $reliefAlumniId,
            ]
        );

        /*
         * =========================================================
         * 22. Program Khusus tetap harus tersimpan.
         * =========================================================
         */
        $savedProgramIds = $registration
            ->specialPrograms
            ->pluck('id')
            ->sort()
            ->values()
            ->all();

        $expectedProgramIds = collect([
            $kkoId,
            $pondokId,
        ])
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            $expectedProgramIds,
            $savedProgramIds
        );

        /*
         * =========================================================
         * 23. Pivot Program Khusus harus benar.
         * =========================================================
         */
        $this->assertDatabaseHas(
            'registration_special_programs',
            [
                'registration_id' => $registration->id,
                'special_program_id' => $kkoId,
            ]
        );

        $this->assertDatabaseHas(
            'registration_special_programs',
            [
                'registration_id' => $registration->id,
                'special_program_id' => $pondokId,
            ]
        );

        /*
         * =========================================================
         * 24. Status history awal.
         * =========================================================
         */
        $this->assertDatabaseHas(
            'registration_status_histories',
            [
                'registration_id' => $registration->id,
                'from_status' => null,
                'to_status' => 'REGISTERED',
            ]
        );

        /*
         * =========================================================
         * 25. Activity log.
         * =========================================================
         */
        $this->assertDatabaseHas(
            'activity_logs',
            [
                'user_id' => null,
                'registration_id' => $registration->id,
                'action' => 'CREATE_REGISTRATION',
                'ip_address' => '203.0.113.40',
                'user_agent' =>
                    'SPMB-MARSA-Public-Audit-Test/1.0',
            ]
        );

        /*
         * =========================================================
         * 26. Halaman success harus bisa dibuka.
         *
         * Program Khusus tetap ditampilkan.
         * Keringanan internal tidak ditampilkan.
         * =========================================================
         */
        $successResponse = $this->get(
            route(
                'registration.success',
                [
                    'publicToken' => $registration->public_token,
                ]
            )
        );

        $successResponse
            ->assertOk()
            ->assertSee('Pendaftaran Berhasil')
            ->assertSee(
                $registration->registration_number
            )
            ->assertSee('TEST FEATURE SPMB MARSA')
            ->assertSee('Khusus')
            ->assertSee('TKRO')
            ->assertDontSee('Yatim')
            ->assertDontSee('Anak Alumni')
            ->assertSee('Kelas Khusus Olahraga (KKO)')
            ->assertSee('Pondok Pesantren');
    }
}