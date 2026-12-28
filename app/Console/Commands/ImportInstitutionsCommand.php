<?php

namespace App\Console\Commands;

use App\Services\InstitutionImportService;
use Illuminate\Console\Command;

class ImportInstitutionsCommand extends Command
{
    protected $signature = 'institutions:import
        {file : Path to JSON file containing institution records}
        {--source=data-dz/ecoles : Source identifier (data-dz/ecoles|official_ministry|official_bulletin|community_osm_geoalgeria)}
        {--source-url=https://www.data-dz.com/datasets/ecoles : Attribution source URL}
        {--all-levels : Include primary/other levels instead of middle & secondary only}
        {--dry-run : Preview import counts without writing to the database}';

    protected $description = 'Idempotently import educational institutions with duplicate detection, provenance, and verification flagging';

    public function handle(InstitutionImportService $importService): int
    {
        $path = $this->argument('file');
        if (! is_file($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $payload = json_decode((string) file_get_contents($path), true);
        $records = $payload['institutions'] ?? $payload;

        if (! is_array($records)) {
            $this->error('Invalid JSON format: expected an array of records.');

            return self::FAILURE;
        }

        $summary = $importService->import(
            $records,
            (string) $this->option('source'),
            ! $this->option('all-levels'),
            (bool) $this->option('dry-run'),
            (string) $this->option('source-url')
        );

        $this->info(sprintf(
            'Import %s (%s): total=%d, middle=%d, secondary=%d, created=%d, updated=%d, skipped=%d, duplicates=%d, unmatched=%d, flagged_missing=%d',
            $summary['dry_run'] ? 'PREVIEW' : 'COMPLETE',
            $summary['source_type'],
            $summary['total'],
            $summary['middle_count'],
            $summary['secondary_count'],
            $summary['created'],
            $summary['updated'],
            $summary['skipped'],
            $summary['duplicates_detected'],
            $summary['unmatched_count'],
            $summary['flagged_missing']
        ));

        return self::SUCCESS;
    }
}
