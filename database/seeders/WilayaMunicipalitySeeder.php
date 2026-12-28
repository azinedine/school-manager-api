<?php

namespace Database\Seeders;

use App\Models\Institution;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Wilaya;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WilayaMunicipalitySeeder extends Seeder
{
    public function run(): void
    {
        $wilayasPath = database_path('data/wilayas.json');
        $communesPath = database_path('data/communes.json');

        $wilayasPayload = json_decode(file_get_contents($wilayasPath), true, 512, JSON_THROW_ON_ERROR);
        $communesPayload = json_decode(file_get_contents($communesPath), true, 512, JSON_THROW_ON_ERROR);

        $wilayas = $wilayasPayload['wilayas'] ?? [];
        $communes = $communesPayload['communes'] ?? [];

        if (count($wilayas) !== 69 || count($communes) !== 1541) {
            throw new \RuntimeException(sprintf(
                'Invalid Algerian administrative dataset: expected 69 wilayas and 1541 communes, got %d and %d.',
                count($wilayas),
                count($communes)
            ));
        }

        $this->command?->info('Seeding 69 Wilayas and 1541 Communes...');

        DB::transaction(function () use ($wilayas, $communes) {
            $wilayaByCode = [];

            foreach ($wilayas as $item) {
                $code = str_pad((string) $item['code'], 2, '0', STR_PAD_LEFT);
                $wilaya = Wilaya::updateOrCreate(
                    ['code' => $code],
                    [
                        'name' => trim($item['nom_fr']),
                        'name_ar' => trim($item['nom_ar']),
                    ]
                );
                $wilayaByCode[$code] = $wilaya;
            }

            // Index existing municipalities by normalized name so we preserve IDs and handle transferred communes safely
            $existingAll = Municipality::all();
            $existingByWilayaAndNorm = [];
            $existingByNorm = [];
            foreach ($existingAll as $m) {
                $norm = $this->normalizeName($m->name);
                $existingByWilayaAndNorm[$m->wilaya_id.'|'.$norm] = $m;
                $existingByNorm[$norm][] = $m;
            }

            $officialIds = [];
            $seqPerWilaya = [];

            foreach ($communes as $item) {
                $wilayaCode = str_pad((string) $item['wilaya_code'], 2, '0', STR_PAD_LEFT);
                $wilaya = $wilayaByCode[$wilayaCode] ?? null;

                if (! $wilaya) {
                    continue;
                }

                $seqPerWilaya[$wilayaCode] = ($seqPerWilaya[$wilayaCode] ?? 0) + 1;
                $postal = trim((string) ($item['code_postal'] ?? ''));
                $communeCode = $postal !== '' ? $postal : sprintf('%s%02d', $wilayaCode, $seqPerWilaya[$wilayaCode]);

                $nameFr = trim($item['nom_fr']);
                $nameAr = trim($item['nom_ar']);
                $norm = $this->normalizeName($nameFr);

                $municipality = $existingByWilayaAndNorm[$wilaya->id.'|'.$norm] ?? null;

                if (! $municipality && ! empty($existingByNorm[$norm])) {
                    // Check if this commune was previously seeded under its former wilaya (transferred commune)
                    foreach ($existingByNorm[$norm] as $candidate) {
                        if (! isset($officialIds[$candidate->id])) {
                            $municipality = $candidate;
                            break;
                        }
                    }
                }

                if ($municipality) {
                    $oldWilayaId = $municipality->wilaya_id;
                    $municipality->update([
                        'wilaya_id' => $wilaya->id,
                        'code' => $communeCode,
                        'name' => $nameFr,
                        'name_ar' => $nameAr,
                    ]);

                    // Keep institutions and users aligned if a commune transferred to a new wilaya
                    if ((int) $oldWilayaId !== (int) $wilaya->id) {
                        Institution::where('municipality_id', $municipality->id)
                            ->update(['wilaya_id' => $wilaya->id]);

                        User::where('municipality', $municipality->id)
                            ->update(['wilaya' => $wilaya->id]);
                    }
                } else {
                    $municipality = Municipality::create([
                        'wilaya_id' => $wilaya->id,
                        'code' => $communeCode,
                        'name' => $nameFr,
                        'name_ar' => $nameAr,
                    ]);
                }

                $officialIds[$municipality->id] = true;
            }

            // Remove only unreferenced legacy seed rows not part of the 1541 official communes
            $leftoverIds = Municipality::whereNotIn('id', array_keys($officialIds))->pluck('id');
            foreach ($leftoverIds as $leftoverId) {
                $hasInstitutions = Institution::withTrashed()->where('municipality_id', $leftoverId)->exists();
                $hasUsers = User::where('municipality', $leftoverId)->exists();
                if (! $hasInstitutions && ! $hasUsers) {
                    Municipality::where('id', $leftoverId)->delete();
                }
            }
        });

        $this->command?->info('✅ Seeded 69 Wilayas and 1541 Communes!');
    }

    private function normalizeName(string $name): string
    {
        $ascii = Str::ascii($name);

        return preg_replace('/[^a-z0-9]/', '', strtolower($ascii)) ?? strtolower($ascii);
    }
}
