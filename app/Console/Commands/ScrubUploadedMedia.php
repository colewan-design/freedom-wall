<?php

namespace App\Console\Commands;

use App\Services\Media\MetadataScrubber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Cleans the photos and videos uploaded before uploads were scrubbed on the
 * way in. New uploads are cleaned as they arrive (MetadataScrubber); this is
 * for what was already on disk. Back up the folders before running it for real.
 */
class ScrubUploadedMedia extends Command
{
    protected $signature = 'media:scrub {--dry-run : Report what would change without touching any file}';

    protected $description = 'Remove location and camera metadata from photos and videos already uploaded';

    /** Where the wall, the student feed and profile photos store uploads, on the public disk. */
    private const FOLDERS = ['uploads', 'posts', 'avatars'];

    public function handle(MetadataScrubber $scrubber): int
    {
        $disk = Storage::disk('public');
        $dryRun = (bool) $this->option('dry-run');
        $checked = $changed = 0;

        foreach (self::FOLDERS as $folder) {
            foreach ($disk->allFiles($folder) as $relative) {
                $path = $disk->path($relative);
                $before = hash_file('sha256', $path);
                $checked++;

                $target = $path;
                if ($dryRun) {
                    $target = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fw-scrub-'.basename($path);
                    copy($path, $target);
                }

                $scrubber->scrub($target);
                $after = hash_file('sha256', $target);

                if ($dryRun) {
                    @unlink($target);
                }
                if ($before !== $after) {
                    $changed++;
                    $this->line(($dryRun ? 'would clean ' : 'cleaned ').$relative);
                }
            }
        }

        $this->info(sprintf('%s %d of %d files.', $dryRun ? 'Would clean' : 'Cleaned', $changed, $checked));

        return self::SUCCESS;
    }
}
