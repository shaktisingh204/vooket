<?php

namespace Tests\Feature;

use App\Models\Payout;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorOnboardingFeeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorOnboardingFeeTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_can_commit_to_prepay_and_mark_the_invoice_paid(): void
    {
        config(['onboarding.fee_amount' => 2500]);

        $vendor = $this->makeVendor();
        Sanctum::actingAs($vendor->user);

        $choose = $this->postJson('/api/v1/vendor/onboarding-fee/choose', ['mode' => 'prepay']);
        $choose->assertOk();
        $this->assertSame('prepay', $vendor->fresh()->onboarding_fee_mode);
        $this->assertDatabaseHas('vendor_fee_invoices', [
            'vendor_id' => $vendor->id,
            'kind' => 'prepay',
            'status' => 'pending',
            'amount' => '2500.00',
        ]);

        $mark = $this->postJson('/api/v1/vendor/onboarding-fee/mark-paid', []);
        $mark->assertOk()->assertJsonPath('data.fee.status', 'prepaid');
        $this->assertSame('2500.00', $vendor->fresh()->onboarding_fee_paid);
    }

    public function test_vendor_can_commit_to_an_emi_schedule(): void
    {
        config(['onboarding.fee_amount' => 3000, 'onboarding.emi_months' => [3, 6, 12]]);

        $vendor = $this->makeVendor();
        Sanctum::actingAs($vendor->user);

        $r = $this->postJson('/api/v1/vendor/onboarding-fee/choose', ['mode' => 'emi', 'emi_months' => 3]);
        $r->assertOk();
        $fresh = $vendor->fresh();
        $this->assertSame('emi_active', $fresh->onboarding_fee_status);
        $this->assertSame(3, (int) $fresh->onboarding_fee_emi_months);
        $this->assertSame('1000.00', $fresh->onboarding_fee_per_installment);
    }

    public function test_emi_installment_is_collected_from_a_payout(): void
    {
        config(['onboarding.fee_amount' => 3000, 'onboarding.emi_months' => [3]]);

        $vendor = $this->makeVendor();
        app(VendorOnboardingFeeService::class)->chooseEmi($vendor->refresh(), 3);

        $payout = Payout::create([
            'payout_number' => 'PY-TEST-1',
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'amount' => 4000.00,
            'status' => 'SUCCESS',
            'method' => 'bank',
        ]);

        $invoice = app(VendorOnboardingFeeService::class)
            ->collectInstallmentFromPayout($vendor->fresh(), $payout->id, 4000.00);

        $this->assertNotNull($invoice);
        $this->assertSame('1000.00', (string) $invoice->amount);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(1, (int) $invoice->installment_number);
        $this->assertSame('1000.00', $vendor->fresh()->onboarding_fee_paid);
    }

    public function test_choose_rejects_a_second_commitment(): void
    {
        config(['onboarding.fee_amount' => 2500]);

        $vendor = $this->makeVendor();
        Sanctum::actingAs($vendor->user);

        $this->postJson('/api/v1/vendor/onboarding-fee/choose', ['mode' => 'prepay'])->assertOk();
        $this->postJson('/api/v1/vendor/onboarding-fee/choose', ['mode' => 'emi', 'emi_months' => 3])
            ->assertStatus(422);
    }

    private function makeVendor(string $status = 'approved'): Vendor
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $user = User::factory()->create(['user_type' => 'vendor']);
        $user->roles()->attach($role->id);
        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Test Kirana',
            'vendor_type' => 'grocery',
            'owner_name' => 'Owner',
            'phone' => '9000000'.str_pad((string) random_int(100, 999), 3, '0'),
            'status' => $status,
        ]);
        $user->setRelation('vendor', $vendor);

        return $vendor;
    }
}
