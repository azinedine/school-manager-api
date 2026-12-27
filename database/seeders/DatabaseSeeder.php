<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        $this->call([
            // Reference data seeders (needed for dropdowns)
            MaterialSeeder::class,
            ReferenceSeeder::class,
            LearningObjectiveSeeder::class,
            TeachingMethodSeeder::class,
            LevelSeeder::class,
            SubjectSeeder::class,

            // Core seeders
            WilayaMunicipalitySeeder::class,
            InstitutionSeeder::class,
            SuperAdminSeeder::class,
            AdminUserSeeder::class,
            TeacherUserSeeder::class,
        ]);

        User::firstOrCreate(
            ['email' => 'test@example.com'],
            User::factory()->make(['name' => 'Test User', 'role' => 'teacher'])->getAttributes()
        );

        $this->call([
            LessonSeeder::class,
            LessonPreparationSeeder::class,
            TeacherLessonSeeder::class,
            TeacherPreparationSeeder::class,
        ]);
    }
}
