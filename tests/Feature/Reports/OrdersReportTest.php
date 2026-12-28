<?php

namespace Tests\Feature\Reports;

use App\FixedSetting;
use App\Models\User;
use App\Order;
use App\Services\Orders\OrderPlacement;
use App\Services\Reports\OrdersReport;
use Carbon\CarbonImmutable;
use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Hellotreedigital\Cms\Models\AdminRolePermission;
use Hellotreedigital\Cms\Models\CmsPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * Task 07: the cost snapshot at placement, the report's arithmetic and period bounds, and who
 * may open it. Orders are dated in 2031 so no other data in the test database is in range.
 */
class OrdersReportTest extends TestCase
{
    use CreatesCatalog;

    private function customer(array $extra = []): User
    {
        return User::create($extra + [
            'username' => 'rep_' . uniqid(),
            'email' => 'rep_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'credits_balance' => 1000,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function order(User $user, $variation, array $o): Order
    {
        $order = new Order();
        $order->users_id = $user->id;
        $order->product_variation_id = $variation->id;
        $order->quantity = $o['quantity'] ?? 1;
        $order->total_price = $o['total'];
        $order->cost_total = $o['cost'] ?? null;
        $order->cost_source = array_key_exists('cost', $o) && $o['cost'] !== null ? ($o['source'] ?? 'placement') : null;
        $order->statuses_id = $o['status'] ?? Order::STATUS_APPROVED;
        $order->credits_applied_status = $order->statuses_id;
        $order->source = $o['channel'] ?? 'storefront';
        $order->save();
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $o['at']]);

        return $order;
    }

    private function report(User $user, array $extra = []): OrdersReport
    {
        return new OrdersReport(OrdersReport::criteria($extra + [
            'from' => '2031-03-01', 'to' => '2031-03-31', 'users' => [$user->id],
        ]));
    }

    public function test_cost_for_multiplies_the_unit_cost_by_the_quantity_at_six_decimals(): void
    {
        $variation = $this->createVariation();
        $variation->cost_price = 0.00001005;

        $this->assertSame(0.015075, OrderPlacement::costFor($variation, 1500));
        $variation->cost_price = null;
        $variation->external_price = 2.5;
        $this->assertSame(5.0, OrderPlacement::costFor($variation, 2));
        $variation->external_price = null;
        $this->assertNull(OrderPlacement::costFor($variation, 3), 'a hand-priced variation has no known cost');
    }

    public function test_an_order_placed_through_the_service_snapshots_its_cost(): void
    {
        $variation = $this->createVariation(price: 10.00, productTypeId: 2);
        $variation->forceFill(['cost_price' => 4.0])->save();
        $user = $this->customer();

        $placed = app(OrderPlacement::class)->place($user, [
            'product_variation_id' => $variation->id, 'quantity' => 2,
        ]);

        $order = $placed->order->fresh();
        $this->assertSame('8.000000', (string) $order->cost_total);
        $this->assertSame('placement', $order->cost_source);
    }

    public function test_totals_are_exact_to_the_mill_and_keep_unknown_cost_out_of_profit(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer();
        $this->order($user, $variation, ['total' => '1.235', 'cost' => '0.030153', 'at' => '2031-03-10 10:00:00']);
        $this->order($user, $variation, ['total' => '0.001', 'cost' => '0.000500', 'source' => 'estimated', 'at' => '2031-03-11 10:00:00']);
        $this->order($user, $variation, ['total' => '10.000', 'at' => '2031-03-12 10:00:00']);              // no known cost
        $this->order($user, $variation, ['total' => '99.000', 'status' => Order::STATUS_REJECTED, 'at' => '2031-03-13 10:00:00']);

        $t = $this->report($user)->totals();

        $this->assertSame(3, $t['orders'], 'only approved orders are sales');
        $this->assertSame('11.236', $t['sales']);
        $this->assertSame('0.031', $t['cost']);               // 0.030653 rounded once
        $this->assertSame('1.205', $t['profit']);             // (1.235 - 0.030153) + (0.001 - 0.0005) = 1.2055 → only known-cost rows
        $this->assertSame(1, $t['estimated']);
        $this->assertSame(1, $t['unknown']);
    }

    public function test_the_period_is_in_beirut_time(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer();
        // 21:30 UTC on 31 March is 00:30 on 1 April in Beirut (UTC+3 in summer time from 29 March).
        $this->order($user, $variation, ['total' => '5.000', 'at' => '2031-03-31 21:30:00']);
        $this->order($user, $variation, ['total' => '7.000', 'at' => '2031-03-31 20:30:00']);

        $march = $this->report($user)->totals();
        $april = $this->report($user, ['from' => '2031-04-01', 'to' => '2031-04-30'])->totals();

        $this->assertSame('7.000', $march['sales']);
        $this->assertSame('5.000', $april['sales']);
    }

    public function test_deleted_orders_and_channels_filter(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer();
        $kept = $this->order($user, $variation, ['total' => '3.000', 'at' => '2031-03-05 10:00:00']);
        $gone = $this->order($user, $variation, ['total' => '4.000', 'channel' => 'api', 'at' => '2031-03-06 10:00:00']);
        $gone->delete();

        $this->assertSame('3.000', $this->report($user)->totals()['sales']);
        $this->assertSame('7.000', $this->report($user, ['include_deleted' => true])->totals()['sales']);
        $this->assertSame('3.000', $this->report($user, ['include_deleted' => true, 'sources' => ['storefront']])->totals()['sales']);
        $this->assertCount(1, $this->report($user, ['sources' => ['storefront']])->rows()->all());
    }

    public function test_an_order_survives_a_hard_deleted_variation(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer();
        $order = $this->order($user, $variation, ['total' => '2.000', 'at' => '2031-03-08 10:00:00']);
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        DB::table('products_variations')->where('id', $variation->id)->delete();
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();

        $rows = $this->report($user)->rows()->all();

        $this->assertCount(1, $rows);
        $this->assertSame($order->id, $rows[0]['id']);
    }

    public function test_the_list_filters_are_translated_to_typed_parameters_only(): void
    {
        $carried = \App\Http\Requests\Cms\OrdersReportRequest::fromListFilters([
            'custom_validation' => [
                ['constraint' => 'whereIn', 'table' => 'statuses', 'value' => ['statuses_id', ['1', '3']]],
                ['constraint' => 'whereIn', 'table' => 'users', 'value' => ['password', ['1']]],
                ['constraint' => 'whereIn', 'table' => 'users', 'value' => ['users_id', ['7', "8' OR 1=1"]]],
            ],
            'custom_search' => 'x',
        ]);

        $this->assertSame(['statuses' => [1, 3], 'users' => [7]], $carried);
    }

    // ---- who may open it ---------------------------------------------------------------

    private function url(string $suffix = ''): string
    {
        return '/' . config('hellotree.cms_route_prefix') . '/orders-report' . $suffix;
    }

    private function superAdmin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Super Report';
        $admin->email = 'super_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function roleAdmin(bool $browse, bool $read): Admin
    {
        $role = new AdminRole();
        $role->title = 'Staff ' . uniqid();
        $role->save();
        $page = CmsPage::where('route', 'orders-report')->first();
        if ($browse || $read) {
            $p = new AdminRolePermission();
            $p->admin_role_id = $role->id;
            $p->cms_page_id = $page->id;
            $p->browse = $browse ? 1 : 0;
            $p->read = $read ? 1 : 0;
            $p->edit = 0;
            $p->add = 0;
            $p->delete = 0;
            $p->save();
        }
        $admin = new Admin();
        $admin->name = 'Staff';
        $admin->email = 'staff_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = $role->id;
        $admin->save();

        return $admin->refresh();
    }

    private function as(Admin $admin): self
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->actingAs($admin, 'admin');
    }

    public function test_a_role_with_no_permission_row_gets_403_everywhere(): void
    {
        $admin = $this->roleAdmin(false, false);
        foreach (['', '/print', '/pdf', '/csv'] as $suffix) {
            $this->as($admin)->get($this->url($suffix) . '?from=2031-03-01&to=2031-03-31')->assertForbidden();
        }
    }

    public function test_browse_alone_opens_the_page_but_not_the_outputs(): void
    {
        $admin = $this->roleAdmin(true, false);
        $this->as($admin)->get($this->url())->assertOk();
        foreach (['/print', '/pdf', '/csv'] as $suffix) {
            $this->as($admin)->get($this->url($suffix) . '?from=2031-03-01&to=2031-03-31')->assertForbidden();
        }
    }

    /** The on-page preview shows the same totals and customers the outputs do. */
    public function test_browse_alone_gets_no_preview_of_the_figures(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer(['username' => 'preview_secret_customer']);
        $this->order($user, $variation, ['total' => '77.125', 'cost' => '61.500000', 'at' => '2031-03-05 10:00:00']);
        $admin = $this->roleAdmin(true, false);

        $page = $this->as($admin)->get($this->url() . '?run=1&from=2031-03-01&to=2031-03-31')->assertOk();

        $page->assertViewHas('preview', null);
        $page->assertDontSee('preview_secret_customer')->assertDontSee('77.125')->assertDontSee('61.5');
        $this->assertSame(0, DB::table('cms_logs')->where('admin_id', $admin->id)->count());
    }

    public function test_a_preview_is_shown_to_a_reader_and_logged(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer(['username' => 'preview_shown_customer']);
        $this->order($user, $variation, ['total' => '77.125', 'cost' => '61.500000', 'at' => '2031-03-05 10:00:00']);
        $admin = $this->roleAdmin(true, true);

        $this->as($admin)->get($this->url() . '?run=1&from=2031-03-01&to=2031-03-31')->assertOk()->assertSee('preview_shown_customer');

        $this->assertSame(1, DB::table('cms_logs')->where('admin_id', $admin->id)->where('action', 'previewed')->count());
    }

    public function test_the_outputs_work_and_are_logged_for_a_permitted_admin(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer(['username' => '=cmd|calc', 'business_name' => null]);
        $this->order($user, $variation, ['total' => '3.500', 'cost' => '1.000000', 'at' => '2031-03-05 10:00:00']);
        $admin = $this->superAdmin();
        $q = '?from=2031-03-01&to=2031-03-31&users[]=' . $user->id;

        $csv = $this->as($admin)->get($this->url('/csv') . $q)->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString("\"'=cmd|calc\"", $body, 'a formula in a name is neutralised');
        $this->assertStringContainsString('"3.500","1.000"', str_replace('1.000000', '1.000', $body) ?: $body);

        $print = $this->as($admin)->get($this->url('/print') . $q)->assertOk();
        $print->assertSee('Sales report')->assertSee('Super Report');

        $pdf = $this->as($admin)->get($this->url('/pdf') . $q)->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->assertSame(3, DB::table('cms_logs')->where('admin_id', $admin->id)->whereIn('action', ['exported-csv', 'printed', 'exported-pdf'])->count());
    }

    public function test_vendor_list_filters_are_refused_on_the_outputs(): void
    {
        $this->as($this->superAdmin())
            ->get($this->url('/csv') . '?from=2031-03-01&to=2031-03-31&custom_search=x')
            ->assertStatus(302);
    }

    public function test_a_period_longer_than_the_limit_is_refused(): void
    {
        $this->as($this->superAdmin())
            ->get($this->url('/csv') . '?from=2029-01-01&to=2031-03-31')
            ->assertSessionHasErrors('to');
    }

    public function test_the_orders_list_links_to_the_report(): void
    {
        $this->as($this->superAdmin())
            ->get('/' . config('hellotree.cms_route_prefix') . '/orders')
            ->assertOk()->assertSee('Print / export');
    }

    public function test_the_preview_renders_totals_for_the_period(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer();
        $this->order($user, $variation, ['total' => '3.500', 'cost' => '1.000000', 'at' => '2031-03-05 10:00:00']);

        $this->as($this->superAdmin())
            ->get($this->url() . '?run=1&from=2031-03-01&to=2031-03-31&users[]=' . $user->id)
            ->assertOk()
            ->assertSee('1 order(s) in this report')
            ->assertSee('3.500');
    }

    /** When the clocks go back, 23:00 to midnight happens twice. The second hour was in no day at all. */
    public function test_every_moment_of_the_year_belongs_to_exactly_one_day(): void
    {
        $day = CarbonImmutable::parse('2031-01-01');
        while ($day->year === 2031) {
            [, $end] = (new OrdersReport(['from' => $day->format('Y-m-d'), 'to' => $day->format('Y-m-d')]))->bounds();
            $next = $day->addDay();
            [$start] = (new OrdersReport(['from' => $next->format('Y-m-d'), 'to' => $next->format('Y-m-d')]))->bounds();

            $this->assertSame($start->format('Y-m-d H:i:s'), $end->addSecond()->format('Y-m-d H:i:s'), $day->format('Y-m-d'));
            $day = $next;
        }
    }

    public function test_an_order_in_the_repeated_hour_is_reported_on_the_day_it_shows(): void
    {
        $variation = $this->createVariation();
        $user = $this->customer();
        // The clocks go back on 26 October 2031, so 21:30 UTC is the second 23:30 of the 25th.
        $this->order($user, $variation, ['total' => '4.000', 'at' => '2031-10-25 21:30:00']);

        $report = $this->report($user, ['from' => '2031-10-01', 'to' => '2031-10-25']);

        $this->assertSame('4.000', $report->totals()['sales']);
        $this->assertSame('2031-10-25 23:30', $report->rows()->first()['date']);
        $this->assertSame(0, $this->report($user, ['from' => '2031-10-26', 'to' => '2031-10-31'])->count());
    }

    public function test_the_print_view_links_the_logo_and_shows_no_server_path(): void
    {
        $html = $this->as($this->superAdmin())->get($this->url('/print') . '?from=2031-03-01&to=2031-03-31')->assertOk()->getContent();

        $this->assertStringContainsString('src="' . asset(config('hellotree.logo')) . '"', $html);
        $this->assertStringNotContainsString(public_path(), $html);
    }

    /** mPDF reads the file from disk: a link would make the server call itself. */
    public function test_the_pdf_reads_the_logo_from_disk_and_closes_with_its_page_footer_only(): void
    {
        $html = $this->body(true);

        $this->assertStringContainsString('src="' . public_path(config('hellotree.logo')) . '"', $html);
        $this->assertStringNotContainsString('Generated by', $html);
        $this->assertStringContainsString('Generated by', $this->body(false));
    }

    /** The PDF was drawn as the print view: its flag was set after the one that says otherwise. */
    public function test_the_pdf_link_draws_the_pdf_version_and_print_the_other(): void
    {
        $drawn = [];
        View::composer('cms::pages/orders-report/_report', function ($view) use (&$drawn) {
            $drawn[] = $view->getData()['forPdf'];
        });
        $admin = $this->superAdmin();

        $this->as($admin)->get($this->url('/pdf') . '?from=2031-03-01&to=2031-03-31')->assertOk();
        $this->as($admin)->get($this->url('/print') . '?from=2031-03-01&to=2031-03-31')->assertOk();

        $this->assertSame([true, false], $drawn);
    }

    /** mPDF reorders a line that mixes both directions: the start date moved before the Arabic label. */
    public function test_the_period_and_its_arabic_label_are_on_lines_of_their_own(): void
    {
        foreach ([true, false] as $forPdf) {
            $html = $this->body($forPdf);

            $this->assertSame(1, preg_match('#<div[^>]*>([^<]*<strong>2031-03-01</strong> to <strong>2031-03-31</strong>.*?)</div>#s', $html, $line));
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $line[1]);
            $this->assertMatchesRegularExpression('#<div[^>]*dir="rtl"[^>]*>[^<]*الفترة[^<]*</div>#u', $html);
        }
    }

    /** On a line after the table it could fall alone on an extra page of the PDF. The table is kept in one piece. */
    public function test_the_statuses_line_stays_with_the_totals(): void
    {
        $variation = $this->createVariation();
        foreach ([Order::STATUS_APPROVED, Order::STATUS_PENDING] as $status) {
            $this->order($this->customer(), $variation, ['total' => '3.500', 'status' => $status, 'at' => '2031-03-05 10:00:00']);
        }

        $html = $this->body(true, ['statuses' => [1, 3]]);

        $this->assertSame(1, preg_match('#<table[^>]*page-break-inside:avoid[^>]*>(?:(?!</table>).)*Totals(?:(?!</table>).)*All statuses in this period(?:(?!</table>).)*</table>\s*$#s', $html));
        $this->assertStringContainsString('Pending 1 (3.500 USD)', $html);
    }

    private function body(bool $forPdf, array $extra = []): string
    {
        $report = new OrdersReport(OrdersReport::criteria($extra + ['from' => '2031-03-01', 'to' => '2031-03-31']));

        return view('cms::pages/orders-report/_report', [
            'criteria' => $report->criteria, 'totals' => $report->totals(), 'rows' => $report->rows(), 'company' => FixedSetting::current(),
            'generatedBy' => 'Staff', 'generatedAt' => '2031-04-01 10:00', 'reference' => 'SR-1', 'fingerprint' => 'abc',
            'forPdf' => $forPdf, 'logoPath' => public_path(config('hellotree.logo')),
        ])->render();
    }

    /** What Print, PDF and CSV refuse, the preview showed. */
    public function test_the_preview_refuses_a_period_longer_than_the_limit(): void
    {
        $admin = $this->superAdmin();

        $this->as($admin)->get($this->url() . '?run=1&from=2029-01-01&to=2031-03-31')
            ->assertOk()->assertViewHas('preview', null)->assertSee('at most 366 days');
        $this->assertSame(0, DB::table('cms_logs')->where('admin_id', $admin->id)->count());

        // A leap year is exactly the limit.
        $this->as($admin)->get($this->url() . '?run=1&from=2032-01-01&to=2032-12-31')->assertOk()->assertSee('order(s) in this report');
    }
}
