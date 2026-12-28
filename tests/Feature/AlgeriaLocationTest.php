<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Wilaya;
use Database\Seeders\WilayaMunicipalitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlgeriaLocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_loads_all_69_wilayas_and_1541_communes_including_new_wilayas(): void
    {
        $this->seed(WilayaMunicipalitySeeder::class);

        $this->assertEquals(69, Wilaya::count());
        $this->assertEquals(1541, Municipality::count());

        // Verify all 11 newly established wilayas (codes 59-69) exist with Arabic and French names
        foreach (range(59, 69) as $code) {
            $wilaya = Wilaya::where('code', (string) $code)->first();
            $this->assertNotNull($wilaya, "Wilaya code {$code} is missing");
            $this->assertNotEmpty($wilaya->name);
            $this->assertNotEmpty($wilaya->name_ar);
            $this->assertGreaterThan(0, $wilaya->municipalities()->count(), "Wilaya {$code} has no communes");
        }

        // Verify transferred commune (Aflou -> Wilaya 59)
        $aflouWilaya = Wilaya::where('code', '59')->first();
        $aflouCommune = Municipality::where('name', 'Aflou')->first();
        $this->assertNotNull($aflouCommune);
        $this->assertEquals($aflouWilaya->id, $aflouCommune->wilaya_id);
    }

    public function test_api_endpoints_return_wilayas_communes_and_filtered_institutions(): void
    {
        $this->seed(WilayaMunicipalitySeeder::class);

        $wilaya16 = Wilaya::where('code', '16')->firstOrFail();
        $wilaya59 = Wilaya::where('code', '59')->firstOrFail();
        $communeA = $wilaya16->municipalities()->firstOrFail();
        $communeB = $wilaya59->municipalities()->firstOrFail();

        $instA = Institution::create([
            'wilaya_id' => $wilaya16->id,
            'municipality_id' => $communeA->id,
            'code' => 'NAT-16-001',
            'name' => 'Lycée Emir Abdelkader',
            'name_ar' => 'ثانوية الأمير عبد القادر',
            'type' => 'secondary',
            'is_active' => true,
            'is_verified' => true,
        ]);

        Institution::create([
            'wilaya_id' => $wilaya59->id,
            'municipality_id' => $communeB->id,
            'code' => 'NAT-59-001',
            'name' => 'CEM Aflou',
            'name_ar' => 'متوسطة أفلو',
            'type' => 'middle',
            'is_active' => true,
            'is_verified' => false,
            'verification_notes' => 'Pending official verification',
        ]);

        // 1. /api/wilayas returns all 69 wilayas
        $this->getJson('/api/wilayas')
            ->assertOk()
            ->assertJsonCount(69, 'data');

        // 2. /api/wilayas/{id}/communes returns communes for wilaya 59
        $this->getJson("/api/wilayas/{$wilaya59->id}/communes")
            ->assertOk()
            ->assertJsonCount($wilaya59->municipalities()->count(), 'data');

        // 3. /api/communes/{id}/institutions filters strictly by commune
        $this->getJson("/api/communes/{$communeA->id}/institutions")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $instA->id)
            ->assertJsonPath('data.0.national_identifier', 'NAT-16-001')
            ->assertJsonPath('data.0.institution_type', 'secondary');

        // 4. Arabic & French search on wilayas and communes
        $this->getJson('/api/wilayas?search=' . urlencode('أفلو'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', '59');

        $this->getJson("/api/wilayas/{$wilaya59->id}/communes?search=Aflou")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Aflou');
    }

    public function test_existing_users_retain_location_when_seeder_reruns(): void
    {
        $this->seed(WilayaMunicipalitySeeder::class);

        $wilaya = Wilaya::where('code', '16')->firstOrFail();
        $commune = $wilaya->municipalities()->firstOrFail();
        $institution = Institution::create([
            'wilaya_id' => $wilaya->id,
            'municipality_id' => $commune->id,
            'name' => 'Ecole Primaire Test',
            'name_ar' => 'مدرسة ابتدائية تجريبية',
            'type' => 'primary',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'role' => 'student',
            'wilaya' => $wilaya->id,
            'municipality' => $commune->id,
            'institution_id' => $institution->id,
        ]);

        // Re-run seeder (idempotency & production safety)
        $this->seed(WilayaMunicipalitySeeder::class);

        $user->refresh();
        $this->assertEquals($wilaya->id, (int) $user->wilaya);
        $this->assertEquals($commune->id, (int) $user->municipality);
        $this->assertEquals($institution->id, (int) $user->institution_id);
        $this->assertEquals(69, Wilaya::count());
        $this->assertEquals(1541, Municipality::count());
    }
}
