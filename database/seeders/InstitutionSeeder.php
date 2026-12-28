<?php

namespace Database\Seeders;

use App\Models\Institution;
use App\Models\Wilaya;
use Illuminate\Database\Seeder;

class InstitutionSeeder extends Seeder
{
    /**
     * Seed sample institutions across wilayas (flagged as unverified for admin review).
     *
     * Run with: php artisan db:seed --class=InstitutionSeeder
     */
    public function run(): void
    {
        if (Wilaya::count() === 0) {
            $this->command?->warn('No Wilayas found. Please run WilayaMunicipalitySeeder first.');

            return;
        }

        $this->command?->info('Seeding sample institutions across wilayas...');

        $wilayaCodes = ['16', '31', '09', '25', '19', '06', '42', '05', '23', '15'];
        $types = ['primary', 'middle', 'secondary'];
        $typeNamesAr = [
            'primary' => 'مدرسة ابتدائية',
            'middle' => 'متوسطة',
            'secondary' => 'ثانوية',
        ];

        $counter = 0;

        foreach ($wilayaCodes as $code) {
            $wilaya = Wilaya::where('code', $code)->first();
            if (! $wilaya) {
                continue;
            }

            $municipalities = $wilaya->municipalities()->limit(5)->get();

            foreach ($municipalities as $municipality) {
                $type = $types[array_rand($types)];
                $typeName = match ($type) {
                    'primary' => 'Primary School',
                    'middle' => 'Middle School',
                    'secondary' => 'Secondary School',
                };

                $name = $municipality->name.' '.$typeName.' 1';
                $email = strtolower(str_replace([' ', "'", '-'], '', $municipality->name)).'1@school.dz';

                if (Institution::where('municipality_id', $municipality->id)->where('name', $name)->exists()) {
                    continue;
                }

                Institution::create([
                    'name' => $name,
                    'name_ar' => $typeNamesAr[$type].' '.($municipality->name_ar ?? $municipality->name),
                    'wilaya_id' => $wilaya->id,
                    'municipality_id' => $municipality->id,
                    'address' => $municipality->name.', '.$wilaya->name,
                    'phone' => '0'.rand(21, 49).rand(100000, 999999),
                    'email' => $email,
                    'type' => $type,
                    'is_active' => true,
                    'is_verified' => false,
                    'verification_notes' => 'Sample seeded record — requires administrative verification.',
                ]);
                $counter++;
            }
        }

        $this->command?->info("✅ Created {$counter} sample institutions!");
    }
}
