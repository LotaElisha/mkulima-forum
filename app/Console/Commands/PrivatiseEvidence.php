<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Moves counterfeit evidence and case files that older releases wrote to the
 * public disk onto the private one. Safe to run again: paths do not change.
 */
class PrivatiseEvidence extends Command
{
    protected $signature = 'mkulima:privatise-evidence {--dry-run : List the files and move nothing}';

    protected $description = 'Move counterfeit evidence and case files off the public disk';

    private const FOLDERS = ['counterfeit_evidence', 'counterfeit-reports', 'regulatory_cases'];

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $moved = $failed = 0;

        foreach (self::FOLDERS as $folder) {
            foreach ($public->allFiles($folder) as $path) {
                if ($this->option('dry-run')) {
                    $this->line($path);
                    $moved++;

                    continue;
                }

                $copied = $private->exists($path)
                    ? $private->size($path) === $public->size($path)
                    : $private->writeStream($path, $public->readStream($path));

                // The public copy goes only once the private one is complete.
                if ($copied && $private->size($path) === $public->size($path) && $public->delete($path)) {
                    $moved++;
                } else {
                    $failed++;
                    $this->error("Not moved: {$path}");
                }
            }
        }

        $this->info($this->option('dry-run') ? "{$moved} file(s) would move." : "{$moved} file(s) moved, {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
