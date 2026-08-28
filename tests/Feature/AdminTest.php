<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
    }

    private function createReservation(): Reservation
    {
        $service = Service::create(['name' => 'カット', 'duration_minutes' => 30, 'price' => 4400]);
        $customer = Customer::create(['name' => '山田 太郎', 'phone' => '09011112222']);

        return Reservation::create([
            'code' => Reservation::generateCode(),
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'date' => '2026-09-02',
            'starts_at' => '11:00',
            'ends_at' => '11:30',
            'status' => 'pending',
        ]);
    }

    public function test_未ログインでは管理画面にアクセスできない(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
        $this->get(route('admin.reservations'))->assertRedirect(route('login'));
        $this->get(route('admin.customers'))->assertRedirect(route('login'));
    }

    public function test_ログインしてダッシュボードを表示できる(): void
    {
        $this->post(route('login.attempt'), [
            'email' => $this->admin->email,
            'password' => 'password',
        ])->assertRedirect(route('admin.dashboard'));

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('ダッシュボード');
    }

    public function test_予約のステータスを変更できる(): void
    {
        $reservation = $this->createReservation();

        $this->actingAs($this->admin)
            ->patch(route('admin.reservations.status', $reservation), ['status' => 'confirmed'])
            ->assertSessionHas('success');

        $this->assertSame('confirmed', $reservation->fresh()->status);
    }

    public function test_不正なステータスは拒否される(): void
    {
        $reservation = $this->createReservation();

        $this->actingAs($this->admin)
            ->from(route('admin.reservations'))
            ->patch(route('admin.reservations.status', $reservation), ['status' => 'hacked'])
            ->assertSessionHasErrors('status');

        $this->assertSame('pending', $reservation->fresh()->status);
    }

    public function test_顧客カルテの表示とメモ更新ができる(): void
    {
        $reservation = $this->createReservation();
        $customer = $reservation->customer;

        $this->actingAs($this->admin)
            ->get(route('admin.customers.show', $customer))
            ->assertOk()
            ->assertSee('山田 太郎')
            ->assertSee($reservation->code);

        $this->actingAs($this->admin)
            ->patch(route('admin.customers.note', $customer), ['note' => 'サイド短め希望'])
            ->assertSessionHas('success');

        $this->assertSame('サイド短め希望', $customer->fresh()->note);
    }
}
