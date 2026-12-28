<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Moves already-uploaded KYC documents and payment receipts off the public disk.
 *
 * KycController and CreditsController now write to the `private` disk, but every
 * file uploaded before that change still sits under storage/app/public/{kyc,receipts},
 * which is symlinked to public/storage and served by the webserver to anyone with
 * the URL. Those are government ID photos, selfies and bank screenshots.
 *
 * The database stores disk-relative paths ("kyc/abc.jpg"), so nothing in the
 * database changes — only which disk root the file lives under.
 *
 * A public file is deleted only once the private one is proven to be the same document.
 * When they differ, both are kept, the file is reported and the command fails: the public
 * one is then still exposed, and somebody has to compare the two by hand.
 *
 * Run AFTER deploying the code change, so the old public URLs stop resolving
 * immediately rather than during a window where new uploads are private but old
 * ones are still exposed.
 *
 *   php artisan uploads:privatize --dry-run   # report only
 *   php artisan uploads:privatize             # move
 */
class MigratePrivateUploads extends Command
{
    protected $signature = 'uploads:privatize
                            {--dry-run : List what would move without touching anything}';

    protected $description = 'Move KYC documents and payment receipts from the public disk to the private disk';

    /**
     * Directories that must never be publicly served. The last two are where the CMS put a
     * receipt replaced on the top-up form and an ID image replaced on the Users form, before
     * those fields became read-only; neither page has any other upload.
     */
    private const SENSITIVE_DIRECTORIES = ['kyc', 'receipts', 'credits-transfer', 'users'];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $public = Storage::disk('public');
        $private = Storage::disk('private');

        $moved = 0;
        $skipped = 0;
        $failed = 0;

        foreach (self::SENSITIVE_DIRECTORIES as $directory) {
            if (!$public->exists($directory)) {
                $this->line("No public/{$directory} directory — nothing to do.");
                continue;
            }

            $files = $public->allFiles($directory);
            $this->info(sprintf('%s: %d file(s) on the public disk.', $directory, count($files)));

            foreach ($files as $path) {
                if ($private->exists($path)) {
                    if (!$this->sameFile($public, $private, $path)) {
                        $failed++;
                        $this->error("  differs from the private copy, both kept, still public: {$path}");
                        continue;
                    }

                    // Already migrated on a previous run; remove the public copy so
                    // the file stops being served, but never overwrite the private one.
                    if ($dryRun) {
                        $this->line("  [dry-run] would delete public duplicate: {$path}");
                    } else {
                        $public->delete($path);
                    }
                    $skipped++;
                    continue;
                }

                if ($dryRun) {
                    $this->line("  [dry-run] would move: {$path}");
                    $moved++;
                    continue;
                }

                try {
                    // Copy-then-delete rather than move, so a failure mid-way leaves
                    // the original in place instead of losing the document.
                    $private->put($path, $public->get($path));

                    if (!$this->sameFile($public, $private, $path)) {
                        // The routes read the private disk first: a partial copy would hide
                        // the complete one from staff.
                        $private->delete($path);

                        throw new \RuntimeException('the private copy is incomplete');
                    }

                    $public->delete($path);
                    $moved++;
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error("  failed: {$path} — {$e->getMessage()}");
                }
            }
        }

        $this->newLine();
        $this->info(sprintf(
            '%s%d moved, %d already private, %d failed.',
            $dryRun ? '[dry-run] ' : '',
            $moved,
            $skipped,
            $failed
        ));

        if (!$dryRun && $failed === 0 && $moved > 0) {
            $this->warn('Verify a KYC URL under /storage/kyc/ now returns 404 before considering this done.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function sameFile(Filesystem $public, Filesystem $private, string $path): bool
    {
        return $private->exists($path)
            && $public->size($path) === $private->size($path)
            && hash('sha256', (string) $public->get($path)) === hash('sha256', (string) $private->get($path));
    }
}
