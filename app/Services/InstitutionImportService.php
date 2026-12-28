<?php

namespace App\Services;

use App\Models\Institution;
use App\Models\Municipality;
use App\Models\Wilaya;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InstitutionImportService
{
    public const SOURCE_OFFICIAL_MINISTRY = 'official_ministry';
    public const SOURCE_OFFICIAL_BULLETIN = 'official_bulletin';
    public const SOURCE_COMMUNITY = 'community_osm_geoalgeria';

    /**
     * Import institutional records safely and idempotently.
     *
     * @param  array<int, array<string, mixed>>  $records
     */
    public function import(array $records, string $sourceType = self::SOURCE_COMMUNITY): array
    {
        if (! in_array($sourceType, [
            self::SOURCE_OFFICIAL_MINISTRY,
            self::SOURCE_OFFICIAL_BULLETIN,
            self::SOURCE_COMMUNITY,
        ], true)) {
            throw ValidationException::withMessages([
                'source_type' => ['Invalid import source type.'],
            ]);
        }

        $isOfficial = in_array($sourceType, [self::SOURCE_OFFICIAL_MINISTRY, self::SOURCE_OFFICIAL_BULLETIN], true);

        $summary = [
            'source_type' => $sourceType,
            'total' => count($records),
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'duplicates_detected' => 0,
            'flagged_missing' => 0,
            'errors' => [],
        ];

        $wilayasByCode = Wilaya::all()->keyBy('code');

        DB::transaction(function () use ($records, $isOfficial, $wilayasByCode, &$summary) {
            foreach ($records as $index => $row) {
                $type = strtolower(trim((string) ($row['institution_type'] ?? $row['type'] ?? '')));
                if (! in_array($type, ['middle', 'secondary', 'primary'], true)) {
                    $summary['skipped']++;
                    $summary['errors'][] = "Row {$index}: unsupported institution_type '{$type}'.";
                    continue;
                }

                $nationalId = trim((string) ($row['national_identifier'] ?? $row['code'] ?? ''));
                $nameFr = trim((string) ($row['name_fr'] ?? $row['name'] ?? ''));
                $nameAr = trim((string) ($row['name_ar'] ?? ''));

                // Never fabricate institution names
                if ($nameFr === '' && $nameAr === '') {
                    $summary['skipped']++;
                    $summary['flagged_missing']++;
                    $summary['errors'][] = "Row {$index}: missing both Arabic and French institution names.";
                    continue;
                }

                $municipality = $this->resolveMunicipality($row, $wilayasByCode);
                if (! $municipality) {
                    $summary['skipped']++;
                    $summary['errors'][] = "Row {$index}: unable to resolve valid wilaya/commune.";
                    continue;
                }

                // Detect duplicates via national_identifier first, then normalized name within commune
                $existing = $nationalId !== ''
                    ? Institution::withTrashed()->where('code', $nationalId)->first()
                    : null;

                if (! $existing) {
                    $existing = $this->findDuplicateInCommune($municipality->id, $nameFr, $nameAr, $type);
                    if ($existing && $nationalId !== '' && $existing->code && $existing->code !== $nationalId) {
                        $summary['duplicates_detected']++;
                    }
                } else {
                    $summary['duplicates_detected']++;
                }

                $missingFlags = [];
                if ($nationalId === '') {
                    $missingFlags[] = 'missing_national_identifier';
                }
                if ($nameAr === '') {
                    $missingFlags[] = 'missing_arabic_name';
                }
                if ($nameFr === '') {
                    $missingFlags[] = 'missing_french_name';
                }

                $verificationStatus = ($isOfficial && empty($missingFlags)) ? 'verified' : 'unverified';
                if (! empty($missingFlags)) {
                    $summary['flagged_missing']++;
                }

                $notes = ! empty($missingFlags)
                    ? 'Flagged for admin review: '.implode(', ', $missingFlags)
                    : ($isOfficial ? 'Verified official record.' : 'Community dataset — requires official verification.');

                if ($existing) {
                    // Preserve verified official data; only reconcile missing fields or upgrade from official source
                    $updates = [];
                    if ($nationalId !== '' && (! $existing->code || $isOfficial)) {
                        $updates['code'] = $nationalId;
                    }
                    if ($nameFr !== '' && (! $existing->name || $isOfficial)) {
                        $updates['name'] = $nameFr;
                    }
                    if ($nameAr !== '' && (! $existing->name_ar || $isOfficial)) {
                        $updates['name_ar'] = $nameAr;
                    }
                    if (! empty($row['address']) && (! $existing->address || $isOfficial)) {
                        $updates['address'] = trim((string) $row['address']);
                    }
                    if ($isOfficial && $existing->verification_status !== 'verified') {
                        $updates['is_verified'] = $verificationStatus === 'verified';
                        $updates['verification_status'] = $verificationStatus;
                        $updates['verification_notes'] = $notes;
                    }

                    if (! empty($updates)) {
                        $existing->update($updates);
                        $summary['updated']++;
                    } else {
                        $summary['skipped']++;
                    }
                    continue;
                }

                Institution::create([
                    'code' => $nationalId !== '' ? $nationalId : null,
                    'wilaya_id' => $municipality->wilaya_id,
                    'municipality_id' => $municipality->id,
                    'name' => $nameFr !== '' ? $nameFr : $nameAr,
                    'name_ar' => $nameAr !== '' ? $nameAr : null,
                    'type' => $type,
                    'address' => ! empty($row['address']) ? trim((string) $row['address']) : null,
                    'is_active' => (bool) ($row['is_active'] ?? true),
                    'is_verified' => $verificationStatus === 'verified',
                    'verification_status' => $verificationStatus,
                    'verification_notes' => $notes,
                ]);
                $summary['created']++;
            }
        });

        return $summary;
    }

    private function resolveMunicipality(array $row, $wilayasByCode): ?Municipality
    {
        if (! empty($row['commune_id']) || ! empty($row['municipality_id'])) {
            return Municipality::find((int) ($row['commune_id'] ?? $row['municipality_id']));
        }

        $wilayaCode = str_pad((string) ($row['wilaya_code'] ?? ''), 2, '0', STR_PAD_LEFT);
        $wilaya = $wilayasByCode->get($wilayaCode);
        if (! $wilaya) {
            return null;
        }

        $communeName = trim((string) ($row['commune_name'] ?? $row['commune'] ?? ''));
        if ($communeName === '') {
            return null;
        }

        $normTarget = $this->normalize($communeName);

        return Municipality::where('wilaya_id', $wilaya->id)
            ->get()
            ->first(fn (Municipality $m) => $this->normalize($m->name) === $normTarget || $m->name_ar === $communeName);
    }

    private function findDuplicateInCommune(int $municipalityId, string $nameFr, string $nameAr, string $type): ?Institution
    {
        $normFr = $this->normalize($nameFr);

        return Institution::withTrashed()
            ->where('municipality_id', $municipalityId)
            ->where('type', $type)
            ->get()
            ->first(function (Institution $inst) use ($normFr, $nameAr) {
                if ($normFr !== '' && $this->normalize($inst->name) === $normFr) {
                    return true;
                }
                if ($nameAr !== '' && $inst->name_ar === $nameAr) {
                    return true;
                }

                return false;
            });
    }

    private function normalize(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($value))) ?? '';
    }
}
