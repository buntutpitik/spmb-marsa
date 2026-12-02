<?php

namespace Tests\Feature;

use App\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivacyPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_privacy_policy_is_publicly_accessible(): void
    {
        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('Kebijakan Privasi');
    }

    public function test_privacy_policy_is_available_without_active_period(): void
    {
        School::query()->create(['name' => 'SMK Test', 'npsn' => '12345678']);
        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('SMK Test');
    }

    public function test_privacy_policy_displays_school_contact_information(): void
    {
        School::query()->create([
            'name' => 'SMK Test',
            'npsn' => '12345678',
            'address' => 'Alamat Sekolah Test',
            'email' => 'school@example.test',
            'phone' => '0287123456',
            'whatsapp' => '6281234567890',
        ]);

        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('Alamat Sekolah Test')
            ->assertSee('school@example.test')
            ->assertSee('0287123456')
            ->assertSee('6281234567890');
    }

    public function test_privacy_policy_remains_available_without_school_profile(): void
    {
        $this->assertDatabaseCount('schools', 0);
        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('SMK Ma' . chr(39) . 'arif 9 Kebumen');
    }

    public function test_privacy_policy_explains_whatsapp_and_data_deletion_requests(): void
    {
        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('WhatsApp Cloud API')
            ->assertSee('Hak Pengguna dan Penghapusan Data')
            ->assertSee('verifikasi identitas dan kewenangan pemohon')
            ->assertSee('kontak resmi panitia SPMB');
    }
}
