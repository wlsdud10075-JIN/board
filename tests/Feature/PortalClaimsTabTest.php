<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * 포털 「클레임」 탭(2026-12-03 Jin «클레임 받았던 바이어들만 얼마를 받았는지») — board 클레임 표만 본다(ERP 호출 없음).
 * 받은 금액 = 최종 승인 확정 금액(통화별 합). 진행 중·반려는 금액에 안 넣는다. 다른 영업의 클레임은 안 보인다.
 */
class PortalClaimsTabTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function claim(User $s, array $attrs): Claim
    {
        return Claim::create(array_merge([
            'car_erp_vehicle_id' => ++$this->seq, 'vehicle_number' => '12가'.(3000 + $this->seq),
            'salesman_user_id' => $s->id, 'created_by_user_id' => $s->id,
            'arrived_at' => '2026-11-01', 'received_km' => 1000, 'content' => '엔진 소음',
            'claim_currency' => 'EUR',
        ], $attrs));
    }

    public function test_groups_by_buyer_and_sums_only_approved_confirmed_amounts(): void
    {
        $s = User::create(['name' => '김영업', 'email' => 'k@t.test', 'password' => 'password', 'role' => 'sales', 'permission' => 'user', 'is_active' => true]);
        $other = User::create(['name' => '이영업', 'email' => 'l@t.test', 'password' => 'password', 'role' => 'sales', 'permission' => 'user', 'is_active' => true]);

        $this->claim($s, ['car_erp_buyer_id' => 7, 'buyer_name' => 'ALPHA TRADING', 'status' => 'approved', 'decision' => 'approved', 'claim_amount' => 1950, 'confirmed_amount' => 400]);
        $this->claim($s, ['car_erp_buyer_id' => 7, 'buyer_name' => 'ALPHA TRADING', 'status' => 'closed', 'decision' => 'approved', 'claim_amount' => 500, 'confirmed_amount' => 250.5]);
        $this->claim($s, ['car_erp_buyer_id' => 7, 'buyer_name' => 'ALPHA TRADING', 'status' => 'rejected', 'decision' => 'rejected', 'claim_amount' => 900]);
        $this->claim($s, ['car_erp_buyer_id' => 9, 'buyer_name' => 'BETA MOTORS', 'status' => 'reviewing', 'claim_amount' => 300, 'claim_currency' => 'USD']);
        $this->claim($other, ['car_erp_buyer_id' => 11, 'buyer_name' => 'GAMMA LTD', 'status' => 'approved', 'decision' => 'approved', 'confirmed_amount' => 999]);

        $this->actingAs($s);
        $c = Volt::test('portal.index')->call('setTab', 'claims')
            ->assertSee('ALPHA TRADING')->assertSee('BETA MOTORS')->assertDontSee('GAMMA LTD')
            ->assertSee('EUR 650.50')->assertSee(__('portal.claims_in_progress', ['count' => 1]))
            ->assertSee(__('portal.claims_rejected', ['count' => 1]))->assertSee(__('portal.claims_none_paid'));

        $groups = collect($c->instance()->claimBuyers())->keyBy('buyer');
        $this->assertSame(['EUR' => 650.5], $groups['ALPHA TRADING']['received']);
        $this->assertSame([], $groups['BETA MOTORS']['received']);
    }

    public function test_search_filters_by_buyer_plate_or_vin(): void
    {
        $s = User::create(['name' => '김영업', 'email' => 'k@t.test', 'password' => 'password', 'role' => 'sales', 'permission' => 'user', 'is_active' => true]);
        $this->claim($s, ['car_erp_buyer_id' => 7, 'buyer_name' => 'ALPHA TRADING', 'vehicle_number' => '12가 3456', 'vin' => 'KMHAAA111']);
        $this->claim($s, ['car_erp_buyer_id' => 9, 'buyer_name' => 'BETA MOTORS', 'vehicle_number' => '34나5678', 'vin' => 'KMHBBB222']);

        $this->actingAs($s);
        $t = Volt::test('portal.index')->call('setTab', 'claims');
        $this->assertSame(['ALPHA TRADING'], collect($t->set('claimSearch', 'alpha')->instance()->claimBuyers())->pluck('buyer')->all());
        $this->assertSame(['ALPHA TRADING'], collect($t->set('claimSearch', '12가3456')->instance()->claimBuyers())->pluck('buyer')->all());
        $this->assertSame(['BETA MOTORS'], collect($t->set('claimSearch', 'bbb222')->instance()->claimBuyers())->pluck('buyer')->all());
        $t->set('claimSearch', '없는값')->assertSee(__('portal.claims_search_empty'));
    }

    public function test_empty_when_no_claims(): void
    {
        $s = User::create(['name' => '김영업', 'email' => 'k@t.test', 'password' => 'password', 'role' => 'sales', 'permission' => 'user', 'is_active' => true]);
        $this->actingAs($s);
        Volt::test('portal.index')->call('setTab', 'claims')->assertSee(__('portal.claims_empty'));
    }
}
