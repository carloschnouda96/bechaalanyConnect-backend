<?php

namespace App\Console\Commands;

use App\AdminTwoFactor;
use App\Services\Cms\AdminTwoFactorService;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Console\Command;

/** Break-glass for the last super admin (they can only be reached from the database). */
class CmsTwoFactorReset extends Command
{
    protected $signature = 'cms:2fa-reset {email? : the admin to reset} {--reason= : why} {--force : skip the confirmation} {--prune-orphans : delete rows of admins that no longer exist}';
    protected $description = "Turn off a CMS admin's two-factor so they enrol again at next sign-in";

    public function handle(AdminTwoFactorService $service): int
    {
        if ($this->option('prune-orphans')) {
            $n = AdminTwoFactor::whereNotIn('admin_id', Admin::select('id'))->delete();
            $this->info("Removed {$n} orphan row(s).");
            if (! $this->argument('email')) {
                return self::SUCCESS;
            }
        }

        $admin = Admin::where('email', (string) $this->argument('email'))->first();
        if (! $admin) {
            $this->error('No admin with that email.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! ($this->input->isInteractive() && $this->confirm("Reset two-factor for {$admin->email}?"))) {
            $this->error('Refused: confirm interactively or pass --force.');

            return self::FAILURE;
        }

        $service->disable($admin);
        $service->event($admin, 'reset_by_cli', null, 'cli', ['reason' => (string) $this->option('reason')]);
        $service->notify($admin, 'admin-two-factor-reset');
        $this->info("Two-factor reset for {$admin->email}.");

        return self::SUCCESS;
    }
}
