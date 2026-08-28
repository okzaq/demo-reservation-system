<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MailLog;
use App\Models\Reservation;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = Service::create([
            'name' => 'カット', 'duration_minutes' => 30, 'price' => 4400,
        ]);
        // 火曜 10:00 を「現在」に固定（月曜=定休日のテストがしやすい）
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-01 10:00'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function book(array $overrides = [])
    {
        return $this->post(route('booking.store', $this->service), array_merge([
            'date' => '2026-09-02', 'time' => '11:00',
            'name' => 'テスト 太郎', 'kana' => 'テスト タロウ',
            'phone' => '090-1234-5678', 'email' => 'test@example.com',
            'request_note' => '',
        ], $overrides));
    }

    public function test_トップページにメニューが表示される(): void
    {
        $this->get('/')->assertOk()->assertSee('カット');
    }

    public function test_予約が作成され確認メールが記録される(): void
    {
        $response = $this->book();

        $reservation = Reservation::first();
        $this->assertNotNull($reservation);
        $response->assertRedirect(route('booking.complete', $reservation->code));

        $this->assertSame('pending', $reservation->status);
        $this->assertSame('11:30', $reservation->ends_at);
        $this->assertSame('09012345678', $reservation->customer->phone); // 電話番号は正規化される
        $this->assertSame(1, MailLog::count());
    }

    public function test_同じ枠は二重予約できない(): void
    {
        $this->book();
        $this->book(['name' => '別の 客', 'phone' => '080-0000-1111'])
            ->assertRedirect(route('booking.slots', $this->service))
            ->assertSessionHas('error');

        $this->assertSame(1, Reservation::count());
    }

    public function test_所要時間が重なる枠も予約できない(): void
    {
        $this->book(['time' => '11:00']);
        // 60分メニューで 10:30 開始 → 11:00〜11:30 と重なる
        $longer = Service::create(['name' => 'ロング', 'duration_minutes' => 60, 'price' => 8000]);
        $this->post(route('booking.store', $longer), [
            'date' => '2026-09-02', 'time' => '10:30',
            'name' => '別の 客', 'phone' => '080-0000-1111',
        ])->assertSessionHas('error');

        $this->assertSame(1, Reservation::count());
    }

    public function test_定休日と過去の枠は予約できない(): void
    {
        // 月曜（定休日）
        $this->book(['date' => '2026-09-07'])->assertSessionHas('error');
        // 過去
        $this->book(['date' => '2026-08-31', 'time' => '15:00'])->assertSessionHas('error');
        // 営業時間外
        $this->book(['time' => '19:00'])->assertSessionHas('error');

        $this->assertSame(0, Reservation::count());
    }

    public function test_キャンセル済みの枠は再予約できる(): void
    {
        $this->book();
        Reservation::first()->update(['status' => 'cancelled']);

        $this->book(['name' => '別の 客', 'phone' => '080-0000-1111']);
        $this->assertSame(2, Reservation::count());
    }

    public function test_同じ電話番号の顧客は名寄せされる(): void
    {
        $this->book(['time' => '11:00', 'phone' => '090-1234-5678']);
        $this->book(['time' => '14:00', 'phone' => '０９０１２３４５６７８']); // 全角でも同一視

        $this->assertSame(1, Customer::count());
        $this->assertSame(2, Reservation::count());
    }
}
