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

    public function test_education_level_filtering_and_registration_enforcement(): void
    {
        $this->seed(WilayaMunicipalitySeeder::class);

        $wilaya = Wilaya::where('code', '16')->firstOrFail();
        $commune = $wilaya->municipalities()->firstOrFail();

        $primary = Institution::create([
            'wilaya_id' => $wilaya->id, 'municipality_id' => $commune->id,
            'name' => 'Ecole Primaire A', 'type' => 'primary', 'is_active' => true,
        ]);
        $middle = Institution::create([
            'wilaya_id' => $wilaya->id, 'municipality_id' => $commune->id,
            'name' => 'CEM B', 'type' => 'middle', 'is_active' => true,
        ]);
        $secondary = Institution::create([
            'wilaya_id' => $wilaya->id, 'municipality_id' => $commune->id,
            'name' => 'Lycée C', 'type' => 'secondary', 'is_active' => true,
        ]);

        // 1. /api/v1/education-levels returns middle and secondary only
        $this->getJson('/api/v1/education-levels')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.value', 'middle')
            ->assertJsonPath('data.1.value', 'secondary');

        // 2. Filtering by type=middle excludes primary and secondary
        $this->getJson("/api/v1/communes/{$commune->id}/institutions?type=middle")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $middle->id);

        // 3. Filtering by type=secondary excludes primary and middle
        $this->getJson("/api/v1/communes/{$commune->id}/institutions?type=secondary")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $secondary->id);

        // 4. Invalid institution type returns 422
        $this->getJson("/api/v1/communes/{$commune->id}/institutions?type=invalid")
            ->assertStatus(422);

        // 5. Middle-school teacher cannot register with a secondary school
        $this->postJson('/api/register', [
            'name' => 'Middle Teacher',
            'email' => 'cem@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'teacher',
            'education_level' => 'middle',
            'wilaya' => (string) $wilaya->id,
            'municipality' => (string) $commune->id,
            'institution_id' => $secondary->id,
            'gender' => 'male',
            'date_of_birth' => '1990-01-01',
            'phone' => '0550123456',
            'years_of_experience' => 4,
            'subjects' => ['arabic'],
            'levels' => ['1AM'],
        ])->assertStatus(422)->assertJsonValidationErrors('institution_id');

        // 6. Middle-school teacher can register with a middle school
        $this->postJson('/api/register', [
            'name' => 'Middle Teacher',
            'email' => 'cem@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'teacher',
            'education_level' => 'middle',
            'wilaya' => (string) $wilaya->id,
            'municipality' => (string) $commune->id,
            'institution_id' => $middle->id,
            'gender' => 'male',
            'date_of_birth' => '1990-01-01',
            'phone' => '0550123456',
            'years_of_experience' => 4,
            'subjects' => ['arabic'],
            'levels' => ['1AM'],
        ])->assertCreated();

        $this->assertNotNull($primary->id);
    }

    public function test_controlled_import_pipeline_deduplicates_and_flags_unverified_records(): void
    {
        $this->seed(WilayaMunicipalitySeeder::class);
        $service = app(\App\Services\InstitutionImportService::class);

        $wilaya = Wilaya::where('code', '16')->firstOrFail();
        $commune = $wilaya->municipalities()->firstOrFail();

        // Community import without national_identifier or Arabic name -> flagged unverified
        $communitySummary = $service->import([
            [
                'commune_id' => $commune->id,
                'name_fr' => 'CEM Ibn Khaldoun',
                'institution_type' => 'middle',
            ],
        ], \App\Services\InstitutionImportService::SOURCE_COMMUNITY);

        $this->assertEquals(1, $communitySummary['created']);
        $this->assertEquals(1, $communitySummary['flagged_missing']);

        $inst = Institution::where('municipality_id', $commune->id)->where('name', 'CEM Ibn Khaldoun')->firstOrFail();
        $this->assertEquals('unverified', $inst->verification_status);
        $this->assertFalse($inst->is_verified);

        // Official import reconciles Arabic name + national_identifier and upgrades to verified
        $officialSummary = $service->import([
            [
                'commune_id' => $commune->id,
                'national_identifier' => 'OFF-16-9001',
                'name_fr' => 'CEM Ibn Khaldoun',
                'name_ar' => 'متوسطة ابن خلدون',
                'institution_type' => 'middle',
            ],
        ], \App\Services\InstitutionImportService::SOURCE_OFFICIAL_MINISTRY);

        $this->assertEquals(1, $officialSummary['updated']);
        $inst->refresh();
        $this->assertEquals('OFF-16-9001', $inst->code);
        $this->assertEquals('متوسطة ابن خلدون', $inst->name_ar);
        $this->assertEquals('verified', $inst->verification_status);
        $this->assertTrue($inst->is_verified);
    }

    public function test_data_quality_dashboard_export_and_commune_pagination(): void
    {
        $this->seed(WilayaMunicipalitySeeder::class);

        $wilaya = Wilaya::where('code', '16')->firstOrFail();
        $commune = $wilaya->municipalities()->firstOrFail();

        Institution::create([
            'wilaya_id' => $wilaya->id, 'municipality_id' => $commune->id,
            'name' => 'CEM Alpha', 'type' => 'middle', 'is_active' => true, 'is_verified' => false, 'verification_status' => 'unverified',
        ]);
        Institution::create([
            'wilaya_id' => $wilaya->id, 'municipality_id' => $commune->id,
            'name' => 'CEM Beta', 'type' => 'middle', 'is_active' => true, 'is_verified' => true, 'verification_status' => 'verified',
        ]);

        // Paginated & searched commune institutions
        $this->getJson("/api/v1/communes/{$commune->id}/institutions?type=middle&per_page=1&page=1")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);

        $this->getJson("/api/v1/communes/{$commune->id}/institutions?type=middle&search=Beta")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'CEM Beta');

        $teacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($teacher)->getJson('/api/v1/institutions/data-quality')->assertForbidden();

        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($superAdmin)->getJson('/api/v1/institutions/data-quality')
            ->assertOk()
            ->assertJsonPath('data.summary.middle_count', 2)
            ->assertJsonPath('data.summary.unverified_count', 1);

        $this->actingAs($superAdmin)->getJson('/api/v1/institutions/export')
            ->assertOk()
            ->assertJsonPath('data.count', 2);
    }

    public function test_education_level_and_grade_combinations_are_strictly_validated(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->seed(WilayaMunicipalitySeeder::class);

        $wilaya = Wilaya::where('code', '16')->firstOrFail();
        $commune = $wilaya->municipalities()->firstOrFail();

        $middleInst = Institution::create([
            'wilaya_id' => $wilaya->id, 'municipality_id' => $commune->id,
            'name' => 'CEM Test', 'type' => 'middle', 'is_active' => true,
        ]);
        $secondaryInst = Institution::create([
            'wilaya_id' => $wilaya->id, 'municipality_id' => $commune->id,
            'name' => 'Lycée Test', 'type' => 'secondary', 'is_active' => true,
        ]);

        // Valid CEM grades for students: 1AM, 2AM, 3AM, 4AM
        foreach (['1AM', '2AM', '3AM', '4AM'] as $idx => $grade) {
            $this->postJson('/api/register', [
                'name' => "Student {$grade}",
                'email' => "cem_s_{$idx}@example.com",
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'student',
                'education_level' => 'middle',
                'class' => $grade,
                'wilaya' => (string) $wilaya->id,
                'municipality' => (string) $commune->id,
                'institution_id' => $middleInst->id,
                'gender' => 'male',
                'date_of_birth' => '2012-01-01',
            ])->assertCreated();
        }

        // Invalid CEM grades for students: 1AS, 2AS, 3AS
        foreach (['1AS', '2AS', '3AS'] as $idx => $grade) {
            $this->postJson('/api/register', [
                'name' => "Bad CEM {$grade}",
                'email' => "bad_cem_{$idx}@example.com",
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'student',
                'education_level' => 'middle',
                'class' => $grade,
                'wilaya' => (string) $wilaya->id,
                'municipality' => (string) $commune->id,
                'institution_id' => $middleInst->id,
                'gender' => 'male',
                'date_of_birth' => '2012-01-01',
            ])->assertStatus(422)->assertJsonValidationErrors('class');
        }

        // Valid Lycée grades for students: 1AS, 2AS, 3AS
        foreach (['1AS', '2AS', '3AS'] as $idx => $grade) {
            $this->postJson('/api/register', [
                'name' => "Student {$grade}",
                'email' => "lycee_s_{$idx}@example.com",
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'student',
                'education_level' => 'secondary',
                'class' => $grade,
                'wilaya' => (string) $wilaya->id,
                'municipality' => (string) $commune->id,
                'institution_id' => $secondaryInst->id,
                'gender' => 'female',
                'date_of_birth' => '2009-01-01',
            ])->assertCreated();
        }

        // Invalid Lycée grades for students: 1AM, 2AM, 3AM, 4AM
        foreach (['1AM', '2AM', '3AM', '4AM'] as $idx => $grade) {
            $this->postJson('/api/register', [
                'name' => "Bad Lycee {$grade}",
                'email' => "bad_lycee_{$idx}@example.com",
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'student',
                'education_level' => 'secondary',
                'class' => $grade,
                'wilaya' => (string) $wilaya->id,
                'municipality' => (string) $commune->id,
                'institution_id' => $secondaryInst->id,
                'gender' => 'female',
                'date_of_birth' => '2009-01-01',
            ])->assertStatus(422)->assertJsonValidationErrors('class');
        }

        // Teacher: mixed grades ['1AM', '1AS'] rejected for CEM
        $this->postJson('/api/register', [
            'name' => 'Mixed Teacher',
            'email' => 'mixed_teacher@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'teacher',
            'education_level' => 'middle',
            'levels' => ['1AM', '1AS'],
            'subjects' => ['arabic'],
            'phone' => '0550123456',
            'years_of_experience' => 3,
            'wilaya' => (string) $wilaya->id,
            'municipality' => (string) $commune->id,
            'institution_id' => $middleInst->id,
            'gender' => 'male',
            'date_of_birth' => '1990-01-01',
        ])->assertStatus(422)->assertJsonValidationErrors('levels');
    }
}
