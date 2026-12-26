<?php

namespace Tests\Feature\Cms;

use App\CreditsTransfer;
use App\CreditsType;
use App\Models\User;
use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Hellotreedigital\Cms\Models\AdminRolePermission;
use Hellotreedigital\Cms\Models\CmsPage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Receipts moved to the private disk, but the CMS kept rendering them with
 * Storage::url() against the default (public) disk — so every receipt showed as a
 * broken image on the one screen where a top-up is approved, and receipt upload is the
 * only way credits enter the system. This route is now the only way the CMS can show a
 * receipt at all; if it breaks, top-ups are being approved blind.
 */
class CreditsReceiptTest extends TestCase
{
    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Receipt Admin';
        $admin->email = 'receipt_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function user(): User
    {
        return User::create([
            'username' => 'receipt_' . uniqid(),
            'email' => 'receipt_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function transfer(?string $receipt = 'receipts/proof.png'): CreditsTransfer
    {
        return CreditsTransfer::create([
            'users_id' => $this->user()->id,
            'amount' => 25.00,
            'receipt_image' => $receipt,
            'statuses_id' => CreditsTransfer::STATUS_PENDING,
            'credits_applied_status' => CreditsTransfer::STATUS_PENDING,
        ]);
    }

    private function url(int $id): string
    {
        return '/' . config('hellotree.cms_route_prefix') . '/credits-transfer/' . $id . '/receipt';
    }

    public function test_receipt_is_streamed_from_the_private_disk(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('receipts/proof.png', UploadedFile::fake()->image('proof.png')->getContent());

        $transfer = $this->transfer();

        $response = $this->actingAs($this->admin(), 'admin')->get($this->url($transfer->id));

        $response->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    /** Installs that predate `php artisan uploads:privatize` still have them on public. */
    public function test_receipt_falls_back_to_the_public_disk(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        Storage::disk('public')->put('receipts/proof.png', UploadedFile::fake()->image('proof.png')->getContent());

        $transfer = $this->transfer();

        $this->actingAs($this->admin(), 'admin')
            ->get($this->url($transfer->id))
            ->assertOk();
    }

    public function test_receipt_is_not_reachable_without_an_admin_session(): void
    {
        $transfer = $this->transfer();

        $this->get($this->url($transfer->id))->assertRedirect();
    }

    public function test_a_transfer_with_no_receipt_is_a_404(): void
    {
        $transfer = $this->transfer(null);

        $this->actingAs($this->admin(), 'admin')
            ->get($this->url($transfer->id))
            ->assertNotFound();
    }

    /** A row pointing at a file that is gone must 404, not 500. */
    public function test_a_missing_file_is_a_404(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $transfer = $this->transfer();

        $this->actingAs($this->admin(), 'admin')
            ->get($this->url($transfer->id))
            ->assertNotFound();
    }

    /**
     * The list screen must link the streaming route, never Storage::url(): the latter
     * mints /storage/receipts/... which does not resolve for a private file.
     */
    public function test_the_list_screen_links_the_streaming_route(): void
    {
        $transfer = $this->transfer();

        $this->actingAs($this->admin(), 'admin')
            ->get('/' . config('hellotree.cms_route_prefix') . '/credits-transfer')
            ->assertOk()
            ->assertSee($this->url($transfer->id), false)
            ->assertDontSee('/storage/receipts/', false);
    }

    /** Staff approve on this form, so the proof must be on it. */
    public function test_the_edit_form_shows_the_receipt_and_offers_no_upload(): void
    {
        $transfer = $this->transfer();

        $this->actingAs($this->admin(), 'admin')
            ->get('/' . config('hellotree.cms_route_prefix') . '/credits-transfer/' . $transfer->id . '/edit')
            ->assertOk()
            ->assertSee('src="' . url($this->url($transfer->id)) . '"', false)
            ->assertDontSee('/storage/receipts/', false)
            ->assertDontSee('name="receipt_image"', false)
            ->assertDontSee('remove_file_receipt_image', false);
    }

    /**
     * The receipt is the customer's proof of payment. The vendor save used to put a
     * replacement on the public disk, where anyone with its address could open it.
     */
    public function test_a_posted_receipt_is_ignored_while_the_rest_is_saved(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        Storage::disk('private')->put('receipts/proof.png', 'the customer\'s proof');
        $transfer = $this->transfer();

        foreach ([['receipt_image' => UploadedFile::fake()->image('other.png')], ['remove_file_receipt_image' => 1], ['receipt_image' => 'kyc/someone.png']] as $i => $extra) {
            $response = $this->actingAs($this->admin(), 'admin')->put('/' . config('hellotree.cms_route_prefix') . '/credits-transfer/' . $transfer->id, $extra + [
                'users_id' => $transfer->users_id,
                'credits_types_id' => $this->type(),
                'amount' => 30 + $i,
                'statuses_id' => CreditsTransfer::STATUS_PENDING,
            ]);
            $response->assertSessionHasNoErrors();

            $fresh = $transfer->fresh();
            $this->assertSame('receipts/proof.png', $fresh->receipt_image);
            $this->assertSame(30.0 + $i, (float) $fresh->amount);
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(['receipts/proof.png'], Storage::disk('private')->allFiles());
    }

    /** A super admin skips every right, so staff with a role are checked on their own. */
    public function test_staff_with_a_role_see_the_receipt_on_the_form_when_they_have_the_read_right(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('receipts/proof.png', 'proof');
        $transfer = $this->transfer();
        $form = '/' . config('hellotree.cms_route_prefix') . '/credits-transfer/' . $transfer->id . '/edit';

        $reader = $this->roleAdmin(read: true);
        $this->actingAs($reader, 'admin')->get($form)->assertOk()->assertSee($this->url($transfer->id), false);
        $this->actingAs($reader, 'admin')->get($this->url($transfer->id))->assertOk();

        // Without it the file is refused, so the form says why instead of showing a broken image.
        $editor = $this->roleAdmin(read: false);
        $this->actingAs($editor, 'admin')->get($this->url($transfer->id))->assertForbidden();
        $this->actingAs($editor, 'admin')->get($form)->assertOk()
            ->assertDontSee($this->url($transfer->id), false)
            ->assertSee('Your role needs the Read right');
    }

    private function roleAdmin(bool $read): Admin
    {
        $role = new AdminRole();
        $role->title = 'Receipt role ' . uniqid();
        $role->save();

        $permission = new AdminRolePermission();
        $permission->admin_role_id = $role->id;
        $permission->cms_page_id = CmsPage::where('route', 'credits-transfer')->value('id');
        foreach (['browse' => 1, 'read' => (int) $read, 'edit' => 1, 'add' => 0, 'delete' => 0] as $right => $value) {
            $permission->{$right} = $value;
        }
        $permission->save();

        $admin = $this->admin();
        $admin->admin_role_id = $role->id;
        $admin->save();

        return $admin->refresh();
    }

    private function type(): int
    {
        return CreditsType::create(['slug' => 'receipt-' . uniqid()])->id;
    }
}
