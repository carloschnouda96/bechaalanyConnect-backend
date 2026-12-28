<?php

namespace Tests\Feature;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `uploads:privatize` moves ID scans and payment receipts off the public disk. It deletes
 * the public file, so it must first prove the private one is the same document: a copy cut
 * short by a full disk has the same name and would become the only one left.
 */
class PrivatizeUploadsTest extends TestCase
{
    private Filesystem $public;
    private Filesystem $private;

    protected function setUp(): void
    {
        parent::setUp();

        $this->public = Storage::fake('public');
        $this->private = Storage::fake('private');
    }

    public function test_a_file_is_moved_and_an_identical_duplicate_is_removed(): void
    {
        $this->public->put('kyc/new.jpg', 'NEW');
        $this->public->put('receipts/done.jpg', 'DONE');
        $this->private->put('receipts/done.jpg', 'DONE');
        $this->public->put('products/p.jpg', 'P');

        $this->artisan('uploads:privatize')->expectsOutputToContain('1 moved, 1 already private, 0 failed')->assertExitCode(0);

        $this->assertSame('NEW', $this->private->get('kyc/new.jpg'));
        $this->assertSame('DONE', $this->private->get('receipts/done.jpg'));
        $this->public->assertMissing(['kyc/new.jpg', 'receipts/done.jpg']);
        $this->public->assertExists('products/p.jpg');
    }

    public function test_a_private_copy_cut_short_never_replaces_the_complete_file(): void
    {
        $full = str_repeat('X', 5000);
        $this->public->put('kyc/id.jpg', $full);
        $this->private->put('kyc/id.jpg', substr($full, 0, 100));

        $this->artisan('uploads:privatize')->expectsOutputToContain('kyc/id.jpg')->assertExitCode(1);

        $this->assertSame($full, $this->public->get('kyc/id.jpg'));
        $this->assertSame(100, strlen($this->private->get('kyc/id.jpg')));
    }

    public function test_a_private_file_of_the_same_size_with_other_content_is_kept_apart(): void
    {
        $this->public->put('receipts/r.png', 'AAAA');
        $this->private->put('receipts/r.png', 'BBBB');

        $this->artisan('uploads:privatize')->assertExitCode(1);

        $this->assertSame('AAAA', $this->public->get('receipts/r.png'));
        $this->assertSame('BBBB', $this->private->get('receipts/r.png'));
    }

    /** A dry run that called this file a duplicate would hide the problem it exists to show. */
    public function test_a_dry_run_reports_the_difference_and_changes_nothing(): void
    {
        $this->public->put('kyc/id.jpg', 'COMPLETE');
        $this->private->put('kyc/id.jpg', 'COMP');
        $this->public->put('kyc/new.jpg', 'NEW');

        $this->artisan('uploads:privatize', ['--dry-run' => true])
            ->expectsOutputToContain('1 moved, 0 already private, 1 failed')
            ->assertExitCode(1);

        $this->public->assertExists(['kyc/id.jpg', 'kyc/new.jpg']);
        $this->private->assertMissing('kyc/new.jpg');
    }

    /**
     * The routes read the private disk first, so a partial copy left behind would hide the
     * complete public file from staff until the next run.
     */
    public function test_a_copy_that_comes_out_short_is_removed_and_the_original_kept(): void
    {
        $this->public->put('kyc/id.jpg', 'COMPLETE');
        $real = $this->private;
        $short = \Mockery::mock($real)->makePartial();
        $short->shouldReceive('put')->andReturnUsing(fn ($path, $contents) => $real->put($path, substr($contents, 0, 3)));
        Storage::set('private', $short);

        $this->artisan('uploads:privatize')->assertExitCode(1);

        $this->assertSame('COMPLETE', $this->public->get('kyc/id.jpg'));
        $this->assertFalse($real->exists('kyc/id.jpg'));
    }

    /**
     * The CMS stored a receipt replaced on the top-up form under credits-transfer/, and an ID
     * image replaced on the Users form under users/. Neither page stores anything else.
     */
    public function test_files_staff_replaced_in_the_cms_are_moved_too(): void
    {
        $this->public->put('credits-transfer/a.png', 'RECEIPT');
        $this->public->put('users/b.png', 'ID');
        $this->public->put('receipts/2025/old.jpg', 'NESTED');

        $this->artisan('uploads:privatize')->assertExitCode(0);

        $this->assertSame('RECEIPT', $this->private->get('credits-transfer/a.png'));
        $this->assertSame('ID', $this->private->get('users/b.png'));
        $this->assertSame('NESTED', $this->private->get('receipts/2025/old.jpg'));
        $this->assertSame([], $this->public->allFiles());
    }
}
