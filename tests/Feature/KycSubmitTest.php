<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Identity documents sent several times at once: one submission counts, and no ID scan is left behind. */
class KycSubmitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');
        Mail::fake();
    }

    private function customer(int $status = User::VERIFICATION_UNSUBMITTED, array $documents = []): User
    {
        $user = User::create([
            'username' => 'kyc_' . uniqid(),
            'email' => 'kyc_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
        ]);
        $user->forceFill(['verification_statuses_id' => $status] + $documents)->save();

        return $user->refresh();
    }

    private function submit()
    {
        return $this->postJson('/api/en/kyc/submit', [
            'id_front' => UploadedFile::fake()->image('front.jpg'),
            'id_back' => UploadedFile::fake()->image('back.jpg'),
            'selfie' => UploadedFile::fake()->image('selfie.jpg'),
        ]);
    }

    public function test_a_first_submission_is_stored_privately_and_waits_for_review(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($user);

        $this->submit()->assertOk()->assertJsonPath('verification_status', 'pending');

        $fresh = $user->fresh();
        $this->assertSame(User::VERIFICATION_PENDING, (int) $fresh->verification_statuses_id);
        Storage::disk('private')->assertExists([$fresh->id_front_image, $fresh->id_back_image, $fresh->selfie_image]);
        $this->assertCount(3, Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * What the losing request of a double tap sees: it was signed in before the other one
     * saved, so the user it holds still says "unsubmitted".
     */
    #[DataProvider('decidedMeanwhile')]
    public function test_a_second_submission_at_the_same_moment_is_refused_and_leaves_no_files(int $status): void
    {
        $paths = ['id_front_image' => 'kyc/f.jpg', 'id_back_image' => 'kyc/b.jpg', 'selfie_image' => 'kyc/s.jpg'];
        foreach ($paths as $path) {
            Storage::disk('private')->put($path, 'first submission');
        }

        $user = $this->customer();
        Sanctum::actingAs($user);
        DB::table('users')->where('id', $user->id)->update(['verification_statuses_id' => $status] + $paths);

        $this->submit()->assertStatus(409);

        $fresh = $user->fresh();
        $this->assertSame($status, (int) $fresh->verification_statuses_id);
        $this->assertSame(array_values($paths), [$fresh->id_front_image, $fresh->id_back_image, $fresh->selfie_image]);
        $this->assertEqualsCanonicalizing(array_values($paths), Storage::disk('private')->allFiles());
    }

    public static function decidedMeanwhile(): array
    {
        return ['pending' => [User::VERIFICATION_PENDING], 'approved' => [User::VERIFICATION_APPROVED]];
    }

    public function test_a_rejected_customer_can_send_again_and_the_old_files_are_removed(): void
    {
        $paths = ['id_front_image' => 'kyc/f.jpg', 'id_back_image' => 'kyc/b.jpg', 'selfie_image' => 'kyc/s.jpg'];
        foreach ($paths as $path) {
            Storage::disk('private')->put($path, 'rejected');
        }
        Sanctum::actingAs($this->customer(User::VERIFICATION_REJECTED, $paths));

        $this->submit()->assertOk();

        Storage::disk('private')->assertMissing(array_values($paths));
        $this->assertCount(3, Storage::disk('private')->allFiles());
    }

    /** The files are written before the row, so a save that fails must take them away again. */
    public function test_a_save_that_fails_leaves_no_files(): void
    {
        Sanctum::actingAs($user = $this->customer());
        User::saving(fn (User $u) => $u->id === $user->id ? throw new \RuntimeException('database went away') : null);

        $this->submit()->assertStatus(500);

        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame(User::VERIFICATION_UNSUBMITTED, (int) DB::table('users')->where('id', $user->id)->value('verification_statuses_id'));
    }
}
