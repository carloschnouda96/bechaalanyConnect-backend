<?php

namespace Tests\Feature\Console;

use App\Models\User;
use App\Services\TwoFactor\RememberedDevices;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

class HousekeepingTest extends TestCase
{
    use CreatesCatalog;

    /** Production has no schedule:run, so only the hourly URL can do this. */
    public function test_the_hourly_cron_removes_expired_remembered_devices_and_keeps_valid_ones(): void
    {
        config(['services.cron.token' => 'cron-secret']);
        foreach (['yassen', 'allosharejle', 'swift', '1xpanel', 'usharez', 'usharez-mz', 'umanage', 'bycel', 'topupapp'] as $supplier) {
            config(["services.{$supplier}.enabled" => false]);
        }
        $user = User::create([
            'username' => 'devices_' . uniqid(),
            'email' => 'devices_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
        ]);
        $devices = app(RememberedDevices::class);
        $devices->issue($user->id, 'Old browser', -40);
        $valid = $devices->issue($user->id, 'This browser', 30);

        $this->get('/api/cron/suppliers/sync', ['X-Cron-Token' => 'cron-secret'])->assertOk();

        $this->assertSame(1, DB::table('user_two_factor_devices')->where('user_id', $user->id)->count());
        $this->assertTrue($devices->isValid($user->id, $valid));
    }

    public function test_a_price_no_percentage_reproduces_is_not_counted_as_converted(): void
    {
        $this->createVariation(5)->forceFill(['cost_price' => 4, 'price' => 5, 'manual_price' => 1])->saveQuietly();
        Artisan::call('prices:derive-percentages', ['--dry-run' => true]);
        $before = $this->counts();

        $kept = $this->createVariation(5);
        $kept->forceFill(['cost_price' => 733.33, 'price' => 1234.567, 'manual_price' => 1])->saveQuietly();
        Artisan::call('prices:derive-percentages', ['--dry-run' => true]);
        $after = $this->counts();

        $this->assertSame($before['public'], $after['public']);
        $this->assertSame($before['drift'] + 1, $after['drift']);
    }

    /** @return array{public: int, drift: int} */
    private function counts(): array
    {
        preg_match('/public: (\d+).*rounding drift: (\d+)/', Artisan::output(), $m);

        return ['public' => (int) $m[1], 'drift' => (int) $m[2]];
    }

    public function test_mails_point_to_places_that_exist(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $this->assertStringContainsString('KYC Review', __('emails.kyc_submitted.closing', [], $locale));
        }
        $this->assertStringNotContainsString('Account settings', __('emails.two_factor.recovery_used', [], 'en'));
        $this->assertStringContainsString('contact support', __('emails.two_factor.recovery_used', [], 'en'));
        $this->assertStringNotContainsString('إعدادات الحساب', __('emails.two_factor.recovery_used', [], 'ar'));
        $this->assertStringContainsString('الدعم', __('emails.two_factor.recovery_used', [], 'ar'));
    }
}
