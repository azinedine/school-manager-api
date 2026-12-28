<?php

namespace App\Services;

use App\Models\Institution;
use App\Models\InstitutionImportLog;
use App\Models\Municipality;
use App\Models\Wilaya;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InstitutionImportService
{
    public const SOURCE_OFFICIAL_MINISTRY = 'official_ministry';
    public const SOURCE_OFFICIAL_BULLETIN = 'official_bulletin';
    public const SOURCE_COMMUNITY = 'community_osm_geoalgeria';
    public const SOURCE_DATA_DZ_ECOLES = 'data-dz/ecoles';

    /**
     * Import institutional records safely and idempotently.
     *
     * @param  array<int, array<string, mixed>>  $records
     */
    public function import(
        array $records,
        string $sourceType = self::SOURCE_COMMUNITY,
        bool $onlyMiddleAndSecondary = true,
        bool $dryRun = false,
        ?string $sourceUrl = null
    ): array {
        if (! in_array($sourceType, [
            self::SOURCE_OFFICIAL_MINISTRY,
            self::SOURCE_OFFICIAL_BULLETIN,
            self::SOURCE_COMMUNITY,
            self::SOURCE_DATA_DZ_ECOLES,
        ], true)) {
            throw ValidationException::withMessages([
                'source_type' => ['Invalid import source type.'],
            ]);
        }

        $isOfficial = in_array($sourceType, [self::SOURCE_OFFICIAL_MINISTRY, self::SOURCE_OFFICIAL_BULLETIN], true);

        $summary = [
            'source_type' => $sourceType,
            'dry_run' => $dryRun,
            'total' => count($records),
            'middle_count' => 0,
            'secondary_count' => 0,
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'duplicates_detected' => 0,
            'unmatched_count' => 0,
            'flagged_missing' => 0,
            'unmatched_samples' => [],
            'errors' => [],
        ];

        $wilayasByCode = Wilaya::all()->keyBy('code');
        $municipalitiesByWilaya = Municipality::all()->groupBy('wilaya_id');

        // Pre-index existing institutions for fast duplicate detection across 4,000+ rows
        $existingAll = Institution::withTrashed()->get();
        $byCode = [];
        $bySourceRef = [];
        $byCommuneType = [];

        foreach ($existingAll as $inst) {
            if ($inst->code) {
                $byCode[$inst->code] = $inst;
            }
            if ($inst->source_reference) {
                $bySourceRef[$inst->source_reference] = $inst;
            }
            $byCommuneType[$inst->municipality_id.'|'.$inst->type][] = $inst;
        }

        $runner = function () use (
            $records,
            $sourceType,
            $isOfficial,
            $onlyMiddleAndSecondary,
            $dryRun,
            $sourceUrl,
            $wilayasByCode,
            $municipalitiesByWilaya,
            &$byCode,
            &$bySourceRef,
            &$byCommuneType,
            &$summary
        ) {
            foreach ($records as $index => $row) {
                $type = $this->mapCycleToType((string) ($row['institution_type'] ?? $row['type'] ?? $row['cycle'] ?? ''));
                if (! $type) {
                    $summary['skipped']++;
                    continue;
                }

                if ($onlyMiddleAndSecondary && ! in_array($type, ['middle', 'secondary'], true)) {
                    $summary['skipped']++;
                    continue;
                }

                if ($type === 'middle') {
                    $summary['middle_count']++;
                } elseif ($type === 'secondary') {
                    $summary['secondary_count']++;
                }

                $nationalId = trim((string) ($row['national_identifier'] ?? $row['code'] ?? ''));
                $nameFr = trim((string) ($row['name_fr'] ?? $row['name'] ?? ''));
                $nameAr = trim((string) ($row['name_ar'] ?? ''));

                if ($nameFr === '' && $nameAr === '') {
                    $summary['skipped']++;
                    $summary['flagged_missing']++;
                    if (count($summary['errors']) < 50) {
                        $summary['errors'][] = "Row {$index}: missing both Arabic and French institution names.";
                    }
                    continue;
                }

                $sourceRef = $this->extractSourceReference($row);
                $sourceLabel = $this->extractSourceLabel($row, $sourceType);

                $municipality = $this->resolveMunicipality($row, $wilayasByCode, $municipalitiesByWilaya);
                if (! $municipality) {
                    $summary['unmatched_count']++;
                    $summary['skipped']++;
                    if (count($summary['unmatched_samples']) < 50) {
                        $summary['unmatched_samples'][] = [
                            'id' => $row['id'] ?? $index,
                            'name' => $nameFr ?: $nameAr,
                            'wilaya_code' => $row['wilaya_code'] ?? null,
                            'commune' => $row['commune'] ?? $row['commune_name'] ?? null,
                            'commune_ar' => $row['commune_ar'] ?? null,
                            'type' => $type,
                        ];
                    }
                    continue;
                }

                $existing = null;
                if ($nationalId !== '' && isset($byCode[$nationalId])) {
                    $existing = $byCode[$nationalId];
                } elseif ($sourceRef !== null && isset($bySourceRef[$sourceRef])) {
                    $existing = $bySourceRef[$sourceRef];
                } else {
                    $existing = $this->findDuplicateInCommune(
                        $byCommuneType[$municipality->id.'|'.$type] ?? [],
                        $nameFr,
                        $nameAr
                    );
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
                    : ($isOfficial ? 'Verified official record.' : 'Imported from OpenStreetMap / GeoAlgeria (ODbL-1.0) — requires official verification.');

                $lat = isset($row['lat']) ? (float) $row['lat'] : (isset($row['latitude']) ? (float) $row['latitude'] : null);
                $lng = isset($row['lng']) ? (float) $row['lng'] : (isset($row['longitude']) ? (float) $row['longitude'] : null);

                if ($existing) {
                    $summary['duplicates_detected']++;

                    if ($dryRun) {
                        $summary['updated']++;
                        continue;
                    }

                    // Never overwrite verified production records with lower-confidence community data
                    $updates = [];
                    if ($nationalId !== '' && (! $existing->code || $isOfficial)) {
                        $updates['code'] = $nationalId;
                    }
                    if ($nameFr !== '' && (! $existing->name || ($isOfficial && $existing->verification_status !== 'verified'))) {
                        $updates['name'] = $nameFr;
                    }
                    if ($nameAr !== '' && (! $existing->name_ar || $isOfficial)) {
                        $updates['name_ar'] = $nameAr;
                    }
                    if (! empty($row['address']) && (! $existing->address || $isOfficial)) {
                        $updates['address'] = trim((string) $row['address']);
                    }
                    if ($lat !== null && $lng !== null && ($existing->latitude === null || $existing->longitude === null)) {
                        $updates['latitude'] = $lat;
                        $updates['longitude'] = $lng;
                    }
                    if ($sourceRef !== null && ! $existing->source_reference) {
                        $updates['source_reference'] = $sourceRef;
                    }
                    if (! $existing->source) {
                        $updates['source'] = $sourceLabel;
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

                if ($dryRun) {
                    $summary['created']++;
                    continue;
                }

                $created = Institution::create([
                    'code' => $nationalId !== '' ? $nationalId : null,
                    'wilaya_id' => $municipality->wilaya_id,
                    'municipality_id' => $municipality->id,
                    'name' => $nameFr !== '' ? $nameFr : $nameAr,
                    'name_ar' => $nameAr !== '' ? $nameAr : null,
                    'type' => $type,
                    'address' => ! empty($row['address']) ? trim((string) $row['address']) : null,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'source' => $sourceLabel,
                    'source_reference' => $sourceRef,
                    'is_active' => (bool) ($row['is_active'] ?? true),
                    'is_verified' => $verificationStatus === 'verified',
                    'verification_status' => $verificationStatus,
                    'verification_notes' => $notes,
                ]);

                if ($created->code) {
                    $byCode[$created->code] = $created;
                }
                if ($created->source_reference) {
                    $bySourceRef[$created->source_reference] = $created;
                }
                $byCommuneType[$created->municipality_id.'|'.$created->type][] = $created;

                $summary['created']++;
            }

            if (! $dryRun) {
                InstitutionImportLog::create([
                    'source' => $sourceType,
                    'source_url' => $sourceUrl,
                    'total_records' => $summary['total'],
                    'middle_count' => $summary['middle_count'],
                    'secondary_count' => $summary['secondary_count'],
                    'created_count' => $summary['created'],
                    'updated_count' => $summary['updated'],
                    'skipped_count' => $summary['skipped'],
                    'duplicate_count' => $summary['duplicates_detected'],
                    'unmatched_count' => $summary['unmatched_count'],
                    'unmatched_samples' => $summary['unmatched_samples'],
                    'errors' => $summary['errors'],
                    'synced_at' => now(),
                ]);

                Cache::put('institutions:cache_version', (int) Cache::get('institutions:cache_version', 1) + 1, 3600);
            }
        };

        if ($dryRun) {
            $runner();
        } else {
            DB::transaction($runner);
        }

        return $summary;
    }

    private function mapCycleToType(string $raw): ?string
    {
        return match (strtolower(trim($raw))) {
            'middle', 'moyen', 'cem' => 'middle',
            'secondary', 'secondaire', 'lycee', 'lycée', 'high' => 'secondary',
            'primary', 'primaire' => 'primary',
            default => null,
        };
    }

    private function extractSourceReference(array $row): ?string
    {
        if (! empty($row['source_reference'])) {
            return trim((string) $row['source_reference']);
        }
        if (! empty($row['refs']['osm'])) {
            return 'osm:'.trim((string) $row['refs']['osm']);
        }
        if (! empty($row['id'])) {
            return 'data-dz:'.trim((string) $row['id']);
        }

        return null;
    }

    private function extractSourceLabel(array $row, string $fallbackSource): string
    {
        if (! empty($row['source'])) {
            return $fallbackSource.' ('.trim((string) $row['source']).')';
        }

        return $fallbackSource;
    }

    private function resolveMunicipality(array $row, $wilayasByCode, $municipalitiesByWilaya): ?Municipality
    {
        if (! empty($row['commune_id']) || ! empty($row['municipality_id'])) {
            return Municipality::find((int) ($row['commune_id'] ?? $row['municipality_id']));
        }

        $wilayaCode = str_pad((string) ($row['wilaya_code'] ?? ''), 2, '0', STR_PAD_LEFT);
        $wilaya = $wilayasByCode->get($wilayaCode);
        if (! $wilaya) {
            return null;
        }

        $candidates = $municipalitiesByWilaya->get($wilaya->id, collect());
        $communeFr = trim((string) ($row['commune'] ?? $row['commune_name'] ?? ''));
        $communeAr = trim((string) ($row['commune_ar'] ?? ''));

        $normFr = $this->normalize($communeFr);
        $normAr = $this->normalizeArabic($communeAr);

        return $candidates->first(function (Municipality $m) use ($normFr, $normAr, $communeAr) {
            if ($normFr !== '' && $this->normalize($m->name) === $normFr) {
                return true;
            }
            if ($communeAr !== '' && $m->name_ar && ($m->name_ar === $communeAr || $this->normalizeArabic($m->name_ar) === $normAr)) {
                return true;
            }

            return false;
        });
    }

    private function findDuplicateInCommune(array $candidates, string $nameFr, string $nameAr): ?Institution
    {
        $normFr = $this->normalize($nameFr);
        $normAr = $this->normalizeArabic($nameAr);

        foreach ($candidates as $inst) {
            if ($normFr !== '' && $this->normalize($inst->name) === $normFr) {
                return $inst;
            }
            if ($normAr !== '' && $inst->name_ar && $this->normalizeArabic($inst->name_ar) === $normAr) {
                return $inst;
            }
        }

        return null;
    }

    private function normalize(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($value))) ?? '';
    }

    private function normalizeArabic(string $value): string
    {
        $v = str_replace(['أ', 'إ', 'آ'], 'ا', trim($value));
        $v = str_replace(['ة', 'ى', 'ـ'], ['ه', 'ي', ''], $v);
        $v = preg_replace('/^بلديه\s+/u', '', $v) ?? $v;

        return preg_replace('/\s+/u', '', $v) ?? $v;
    }
}
