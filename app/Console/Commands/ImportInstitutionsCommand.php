<?php

namespace App\Console\Commands;

use App\Services\InstitutionImportService;
use Illuminate\Console\Command;

class ImportInstitutionsCommand extends Command
{
    protected $signature = 'institutions:import
        {file : Path to JSON file containing institution records}
        {--source=community_osm_geoalgeria : Source type (official_ministry|official_bulletin|community_osm_geoalgeria)}';

    protected $description = 'Idempotently import educational institutions with duplicate detection and verification flagging';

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

        $summary = $importService->import($records, (string) $this->option('source'));

        $this->info(sprintf(
            'Import complete (%s): created=%d, updated=%d, skipped=%d, duplicates=%d, flagged_missing=%d',
            $summary['source_type'],
            $summary['created'],
            $summary['updated'],
            $summary['skipped'],
            $summary['duplicates_detected'],
            $summary['flagged_missing']
        ));

        return self::SUCCESS;
    }
}
