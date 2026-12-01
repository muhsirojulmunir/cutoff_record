<?php

namespace Tests\Feature;

use App\Models\CutOffOrder;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SalesSummaryReportTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $superRole = Role::firstOrCreate(
            ['name' => 'Super Admin'],
            ['description' => 'Akses penuh sistem']
        );

        $adminRole = Role::firstOrCreate(
            ['name' => 'Admin'],
            ['description' => 'Admin operasional']
        );

        $this->superAdmin = User::create([
            'name'     => 'Super Admin Test',
            'email'    => 'superadmin@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $superRole->id,
        ]);

        $this->adminUser = User::create([
            'name'     => 'Admin Test',
            'email'    => 'admin@test.local',
            'password' => Hash::make('password'),
            'role_id'  => $adminRole->id,
        ]);
    }

    public function test_non_super_admin_cannot_access_sales_summary(): void
    {
        $this->actingAs($this->adminUser)
            ->get('/reports/sales-summary')
            ->assertForbidden();
    }

    public function test_super_admin_can_view_sales_summary_with_real_cut_off_aggregates(): void
    {
        $today = now('Asia/Jakarta')->toDateString();

        CutOffOrder::create([
            'channel'                => 'SH',
            'order_number'           => 'SH-SS-1',
            'order_date'             => $today . ' 09:00:00',
            'processed_at'           => $today . ' 09:05:00',
            'sku_utama'              => 'RECORD-BLANCO-H-39',
            'product_name'           => 'RECORD BLANCO',
            'qty'                    => 2,
            'est_net_income'         => 300000,
            'marketplace_net_payout' => 280000,
            'shipping_courier'       => 'SPX Express',
            'order_status'           => 'Selesai',
        ]);

        CutOffOrder::create([
            'channel'                => 'TT',
            'order_number'           => 'TT-SS-1',
            'order_date'             => $today . ' 10:00:00',
            'processed_at'           => $today . ' 10:10:00',
            'sku_utama'              => 'RECORD-ALPHA-H-40',
            'product_name'           => 'RECORD ALPHA',
            'qty'                    => 3,
            'est_net_income'         => 450000,
            'marketplace_net_payout' => 420000,
            'shipping_courier'       => 'J&T Express',
            'order_status'           => 'Dikirim',
        ]);

        // Batal harus masuk cancelled_orders, tidak masuk valid omset/qty
        CutOffOrder::create([
            'channel'        => 'TT',
            'order_number'   => 'TT-SS-BATAL',
            'order_date'     => $today . ' 11:00:00',
            'processed_at'   => $today . ' 11:05:00',
            'sku_utama'      => 'RECORD-ALPHA-H-40',
            'product_name'   => 'RECORD ALPHA',
            'qty'            => 5,
            'est_net_income' => 999999,
            'order_status'   => 'Batal',
        ]);

        $this->actingAs($this->superAdmin)
            ->get('/reports/sales-summary?date_from=' . $today . '&date_to=' . $today)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/SalesSummary')
                ->where('summary.total_orders', 2)
                ->where('summary.total_qty', 5)
                ->where('summary.total_omset', 750000)
                ->where('summary.cancelled_orders', 1)
                ->has('storeSummary', 2)
                ->where('storeSummary.0.total_invoice', 1)
                ->where('storeSummary.0.total_quantity', 3)
                ->where('storeSummary.0.total_price', 450000)
                ->where('storeSummary.0.biaya_admin', 31500)
                ->where('storeSummary.0.total_akhir', 418500)
                ->has('topProducts', 2)
                ->where('topProducts.0.sku', 'RECORD-ALPHA-H-40')
                ->where('topProducts.0.qty', 3)
            );
    }
}
