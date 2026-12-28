<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LineMessage;
use App\Models\LineUser;
use App\Models\MailLog;
use App\Models\Reservation;
use App\Models\ReservationNotice;
use App\Models\Service;
use App\Models\User;
use App\Services\Line\Liff;
use App\Services\Line\LineSignature;
use App\Services\Line\ReservationNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** 公式LINE 第2段階：LIFFの本人確認・LINEからの予約とキャンセル・予約のお知らせ */
class LineBookingTest extends TestCase
{
    use RefreshDatabase;

    private const USER_ID = 'U0123456789abcdef0123456789abcdef';

    private Service $cut;

    protected function setUp(): void
    {
        parent::setUp();
        // 2026-11-24(火) 09:00
        CarbonImmutable::setTestNow('2026-11-24 09:00:00');
        config([
            'line.liff.id' => '1234567890-AbcdEfgh',
            'line.liff.channel_id' => null,
            'line.channel_secret' => 'test-channel-secret',
            'line.channel_access_token' => 'test-access-token',
            'line.ai.api_key' => null,
            'line.push.monthly_limit' => 200,
            'line.push.safety_margin' => 10,
        ]);
        $this->cut = Service::create(['name' => 'カット', 'duration_minutes' => 30, 'price' => 4400, 'sort_order' => 1]);
        $this->fakeLine();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function fakeLine(array $extra = []): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake($extra + [
            'api.line.me/oauth2/v2.1/verify' => Http::response(['sub' => self::USER_ID, 'aud' => '1234567890', 'name' => 'はなこ']),
            'api.line.me/v2/bot/profile/*' => Http::response(['displayName' => 'はなこ', 'pictureUrl' => '']),
            'api.line.me/v2/bot/message/quota/consumption' => Http::response(['totalUsage' => 0]),
            'api.line.me/*' => Http::response([]),
        ]);
    }

    private function login(string $to = 'booking')
    {
        return $this->post(route('liff.login'), ['id_token' => 'dummy-id-token', 'to' => $to]);
    }

    private function book(array $overrides = [])
    {
        return $this->post(route('booking.store', $this->cut), array_merge([
            'date' => '2026-11-26', 'time' => '11:00', 'name' => '架空 花子', 'phone' => '090-0000-1234',
        ], $overrides));
    }

    private function lineUser(string $id = self::USER_ID, array $attributes = []): LineUser
    {
        return LineUser::create($attributes + ['line_user_id' => $id, 'display_name' => 'はなこ']);
    }

    private function reservation(?LineUser $user, array $attributes = []): Reservation
    {
        $customer = Customer::firstOrCreate(['phone' => '09000001234'], ['name' => '架空 花子']);

        return Reservation::create($attributes + [
            'code' => Reservation::generateCode(), 'customer_id' => $customer->id, 'service_id' => $this->cut->id,
            'date' => '2026-11-26', 'starts_at' => '11:00', 'ends_at' => '11:30', 'status' => 'pending', 'line_user_id' => $user?->id,
        ]);
    }

    /** Push された通知（altText） */
    private function pushed(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/v2/bot/message/push'))
            ->map(fn ($pair) => $pair[0]->data()['messages'][0]['altText'] ?? $pair[0]->data()['messages'][0]['text'])
            ->values()->all();
    }

    private function changeStatus(Reservation $reservation, string $status)
    {
        return $this->actingAs(User::first() ?? User::factory()->create())
            ->patch(route('admin.reservations.status', $reservation), ['status' => $status]);
    }

    private function webhook(array $event): void
    {
        $body = json_encode(['events' => [$event + [
            'webhookEventId' => (string) Str::ulid(), 'replyToken' => 'reply-' . Str::random(8),
            'source' => ['type' => 'user', 'userId' => self::USER_ID],
        ]]]);
        $this->call('POST', '/api/line/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => LineSignature::sign($body, 'test-channel-secret'),
        ], $body)->assertOk();
    }

    // ---- 本人確認 ----

    public function test_IDトークンをLINEに検証してもらい本人として開く(): void
    {
        $this->get('/liff?to=reservations')->assertOk()->assertSee('1234567890-AbcdEfgh');

        $this->login('reservations')->assertRedirect(route('line.reservations'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth2/v2.1/verify')
            && $r['id_token'] === 'dummy-id-token' && $r['client_id'] === '1234567890');
        $this->assertSame('active', LineUser::firstWhere('line_user_id', self::USER_ID)->status);
        $this->get(route('line.reservations'))->assertOk()->assertSee('はなこ さんとして');
    }

    public function test_検証に失敗したトークンや行き先の細工では入れない(): void
    {
        $this->fakeLine(['api.line.me/oauth2/v2.1/verify' => Http::response(['error_description' => 'IdToken expired.'], 400)]);
        $this->login()->assertRedirect(route('liff.entry', ['to' => 'booking']))->assertSessionHas('error');
        // 失敗した画面では自動でやり直さない（繰り返しを防ぐ）
        $this->get(route('liff.entry'))->assertOk()->assertDontSee('liff.init');
        $this->assertSame(0, LineUser::count());
        $this->get(route('line.reservations'))->assertRedirect(route('liff.entry', ['to' => 'reservations']));

        $this->fakeLine();
        $this->login('https://evil.example/')->assertRedirect(route('booking.index'));
    }

    public function test_LIFFが未設定なら予約の機能を出さず_ローカルでだけ架空の友だちで試せる(): void
    {
        config(['line.liff.id' => null]);

        $this->get('/')->assertOk()->assertDontSee('LINEで予約する');
        $this->login()->assertNotFound();
        $this->post(route('liff.dev_login'))->assertRedirect(route('booking.index'));

        $this->app['env'] = 'production';
        $this->assertFalse(Liff::allowsDevLogin());
        $this->get('/liff')->assertOk()->assertSee('準備中')->assertDontSee('デモ 太郎 として開く');
    }

    public function test_友だちでない人は予約できるがPushは使わず友だち追加をすすめる(): void
    {
        config(['line.add_friend_url' => 'https://lin.ee/demo']);
        $this->fakeLine(['api.line.me/v2/bot/profile/*' => Http::response(['message' => 'Not found'], 404)]);

        $this->login();
        $this->book();

        $reservation = Reservation::sole();
        $this->assertSame('not_friend', $reservation->lineUser->status);
        $this->assertSame([], $this->pushed());
        $this->assertSame('skipped', $reservation->notices()->sole()->status);
        $this->get(route('booking.complete', $reservation->code))->assertSee('友だち追加する');

        // あとから友だちになれば、確定のお知らせは届く
        $this->webhook(['type' => 'follow']);
        $this->changeStatus($reservation, 'confirmed');
        $this->assertCount(1, $this->pushed());
    }

    // ---- 予約 ----

    public function test_LINEから予約すると本人と結びつき受付のお知らせが届く(): void
    {
        $this->login();
        $this->get(route('booking.form', [$this->cut, 'date' => '2026-11-26', 'time' => '11:00']))->assertSee('value="はなこ"', false);
        $this->book();

        $reservation = Reservation::sole();
        $user = $reservation->lineUser;
        $this->assertSame(self::USER_ID, $user->line_user_id);
        $this->assertSame($reservation->customer_id, $user->customer_id);
        $this->assertSame(['ご予約を受け付けました（2026年11月26日(木) 11:00〜11:30）'], $this->pushed());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/message/push')
            && $r->hasHeader('X-Line-Retry-Key')
            && data_get($r->data(), 'messages.0.contents.footer.contents.0.action.uri') === 'https://liff.line.me/1234567890-AbcdEfgh?to=reservations');
        $this->assertSame('sent', $reservation->notices()->sole()->status);
        $this->get(route('booking.complete', $reservation->code))->assertSee('LINEのトークにも');

        // 次の予約では、前回の入力内容が入っている
        $this->get(route('booking.form', [$this->cut, 'date' => '2026-11-27', 'time' => '11:00']))
            ->assertSee('value="架空 花子"', false)->assertSee('value="090-0000-1234"', false);
    }

    public function test_Webからの予約ではLINEに何も送らない(): void
    {
        $this->book();

        $this->changeStatus(Reservation::sole(), 'confirmed');
        $this->assertSame([], $this->pushed());
        $this->assertSame(0, ReservationNotice::count());
    }

    public function test_他人の電話番号で予約してもその人の予約や連絡先は見えない(): void
    {
        $victim = Customer::create(['name' => '被害 太郎', 'phone' => '09099998888', 'email' => 'victim@example.com']);
        $other = $this->reservation(null, ['customer_id' => $victim->id, 'date' => '2026-11-28']);

        $this->login();
        $this->book(['phone' => '090-9999-8888', 'name' => '別人']);

        $this->get(route('line.reservations'))->assertOk()->assertDontSee($other->code);
        $this->get(route('booking.form', [$this->cut, 'date' => '2026-11-27', 'time' => '11:00']))->assertDontSee('victim@example.com');
        $this->post(route('line.reservations.cancel', $other->code))->assertNotFound();
        $this->assertSame('pending', $other->fresh()->status);
    }

    public function test_LINEから同時に取れる予約の件数に上限がある(): void
    {
        config(['line.max_upcoming_reservations' => 1]);
        $this->login();
        $this->book();
        $this->book(['time' => '14:00'])->assertSessionHas('error');

        $this->assertSame(1, Reservation::count());
    }

    public function test_ほかの予約の処理中は順番を待ち_待ちきれなければ予約しない(): void
    {
        CarbonImmutable::setTestNow(); // 実際の時計で待つ
        $lock = Cache::lock('reservations', 60);
        $lock->get();
        $date = CarbonImmutable::tomorrow()->isMonday() ? CarbonImmutable::tomorrow()->addDay() : CarbonImmutable::tomorrow();

        $this->book(['date' => $date->toDateString()])->assertSessionHas('error');
        $this->assertSame(0, Reservation::count());

        $lock->release();
        $this->book(['date' => $date->toDateString()])->assertSessionMissing('error');
        $this->assertSame(1, Reservation::count());
    }

    // ---- 確認・キャンセル ----

    public function test_前日までなら自分の予約をLINEでキャンセルでき枠が空く(): void
    {
        $this->login();
        $this->book();
        $reservation = Reservation::sole();

        $this->get(route('line.reservations'))->assertSee($reservation->code)->assertSee('キャンセルを確定する');
        $this->post(route('line.reservations.cancel', $reservation->code))->assertSessionHas('success');

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertSame('line', $reservation->fresh()->cancelled_via);
        $this->assertCount(1, $this->pushed()); // 受付だけ。本人のキャンセルには通数を使わない
        $this->assertSame(1, LineMessage::where('message_type', 'cancel')->count());

        $this->post(route('line.reservations.cancel', $reservation->code))->assertSessionHas('error');
        $this->book()->assertSessionMissing('error');
    }

    public function test_当日の予約はLINEからキャンセルできない(): void
    {
        $this->login();
        $reservation = $this->reservation(LineUser::sole(), ['date' => '2026-11-24', 'starts_at' => '15:00', 'ends_at' => '15:30']);

        $this->get(route('line.reservations'))->assertSee($reservation->code)->assertDontSee('キャンセルを確定する');
        $this->post(route('line.reservations.cancel', $reservation->code))->assertSessionHas('error');
        $this->assertSame('pending', $reservation->fresh()->status);
    }

    public function test_Webで取った予約を予約番号と電話番号の下4桁で登録できる(): void
    {
        $reservation = $this->reservation(null, ['code' => 'RAB12CD3']);
        $taken = $this->reservation($this->lineUser('Uother'), ['code' => 'RZZ99ZZ9', 'starts_at' => '15:00', 'ends_at' => '15:30']);
        $this->login();

        $this->post(route('line.reservations.attach'), ['code' => 'RAB12CD3', 'phone_last4' => '9999'])->assertSessionHas('error');
        $this->assertNull($reservation->fresh()->line_user_id);

        $this->post(route('line.reservations.attach'), ['code' => 'rab12cd3', 'phone_last4' => '１２３４'])->assertSessionHas('success');
        $this->assertSame(self::USER_ID, $reservation->fresh()->lineUser->line_user_id);

        // 別の人のLINEに登録ずみの予約は奪えない
        $this->post(route('line.reservations.attach'), ['code' => 'RZZ99ZZ9', 'phone_last4' => '1234'])->assertSessionHas('error');
        $this->assertSame('Uother', $taken->fresh()->lineUser->line_user_id);

        // 登録でも、同時に持てる件数の上限を超えられない
        config(['line.max_upcoming_reservations' => 1]);
        $more = $this->reservation(null, ['code' => 'RMORE123', 'starts_at' => '16:00', 'ends_at' => '16:30']);
        $this->post(route('line.reservations.attach'), ['code' => 'RMORE123', 'phone_last4' => '1234'])->assertSessionHas('error');
        $this->assertNull($more->fresh()->line_user_id);
    }

    public function test_きょう始まった予約もこれまでの予約に出る(): void
    {
        $this->login();
        $this->reservation(LineUser::sole(), ['date' => '2026-11-24', 'starts_at' => '10:00', 'ends_at' => '10:30']);
        CarbonImmutable::setTestNow('2026-11-24 10:05:00');

        $this->get(route('line.reservations'))->assertSee('これまでの予約')->assertSee('10:00〜10:30');
    }

    public function test_リッチメニューの予約の確認で自分の予約を無料のReplyで返す(): void
    {
        $user = $this->lineUser();
        $this->webhook(['type' => 'postback', 'postback' => ['data' => 'action=my_reservation']]);
        $this->assertStringContainsString('ご予約はありません', $user->messages()->latest('id')->first()->text);

        $reservation = $this->reservation($user);
        $this->webhook(['type' => 'postback', 'postback' => ['data' => 'action=my_reservation']]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/message/reply')
            && $r['messages'][0]['type'] === 'flex' && str_contains(json_encode($r['messages']), $reservation->code));
        $this->assertSame([], $this->pushed());
    }

    public function test_AIが本人の予約を調べキャンセルは画面へ案内する(): void
    {
        $reservation = $this->reservation($this->lineUser());
        $this->webhook(['type' => 'message', 'message' => ['type' => 'text', 'text' => '予約をキャンセルしたい']]);

        $reply = LineMessage::where('sender', 'ai')->sole();
        $this->assertSame(['list_my_reservations'], $reply->meta['tools']);
        $this->assertStringContainsString('11:00〜11:30', $reply->text);
        $this->assertStringContainsString('?to=reservations', $reply->text);
        $this->assertSame('pending', $reservation->fresh()->status);
    }

    // ---- お店からの変更 ----

    public function test_管理画面で確定やキャンセルをするとお知らせが届く(): void
    {
        $reservation = $this->reservation($this->lineUser());

        $this->changeStatus($reservation, 'confirmed')->assertSessionHas('success');
        $this->changeStatus($reservation, 'confirmed'); // 変わらなければ送らない
        $this->changeStatus($reservation, 'cancelled');

        $this->assertSame([
            'ご予約が確定しました（2026年11月26日(木) 11:00〜11:30）',
            'ご予約をキャンセルしました（2026年11月26日(木) 11:00〜11:30）',
        ], $this->pushed());
        $this->assertSame('shop', $reservation->fresh()->cancelled_via);

        $this->changeStatus($reservation, 'pending'); // キャンセルの取り消し
        $this->assertStringStartsWith('ご予約を元に戻しました', $this->pushed()[2]);
        $this->assertNull($reservation->fresh()->cancelled_via);
        $this->get(route('admin.reservations'))->assertOk()->assertSee('お店からのキャンセル：送信済み');
        $this->get(route('admin.line.show', $reservation->line_user_id))->assertOk()->assertSee($reservation->code)
            ->assertDontSee(self::USER_ID);
        $this->get(route('admin.customers.show', $reservation->customer_id))->assertOk();
    }

    public function test_過ぎた予約の変更や切り替えの繰り返しでは送らない(): void
    {
        $user = $this->lineUser();
        $this->changeStatus($this->reservation($user, ['date' => '2026-11-20']), 'cancelled');
        $this->assertSame([], $this->pushed());

        $reservation = $this->reservation($user);
        foreach (range(1, 5) as $i) {
            $this->changeStatus($reservation, 'confirmed');
            $this->changeStatus($reservation, 'cancelled');
        }
        $this->assertLessThanOrEqual(ReservationNotifier::MAX_PER_RESERVATION, count($this->pushed()));
        $this->assertSame(ReservationNotifier::MAX_PER_RESERVATION, $reservation->notices()->count());
    }

    public function test_埋まった枠のキャンセルは取り消せない(): void
    {
        $cancelled = $this->reservation(null, ['status' => 'cancelled']);
        $other = $this->reservation(null, ['starts_at' => '11:00']);

        $this->changeStatus($cancelled, 'confirmed')->assertSessionHas('error');
        $this->assertSame('cancelled', $cancelled->fresh()->status);

        $other->update(['status' => 'cancelled']);
        $this->changeStatus($cancelled, 'confirmed')->assertSessionHas('success');
        $this->assertSame('confirmed', $cancelled->fresh()->status);
    }

    // ---- 前日のお知らせ ----

    public function test_前日のお知らせは対象の予約に1回だけ送る(): void
    {
        $user = $this->lineUser();
        CarbonImmutable::setTestNow('2026-11-23 12:00:00');
        $target = $this->reservation($user, ['date' => '2026-11-25']);
        $this->reservation($user, ['date' => '2026-11-26']);                                                        // あさって
        $this->reservation($user, ['date' => '2026-11-25', 'status' => 'cancelled', 'starts_at' => '12:00']);       // キャンセル済み
        $this->reservation(null, ['date' => '2026-11-25', 'starts_at' => '13:00']);                                 // Webの予約
        CarbonImmutable::setTestNow('2026-11-24 18:00:00');
        $today = $this->reservation($user, ['date' => '2026-11-25', 'starts_at' => '14:00', 'ends_at' => '14:30']); // きょう取った予約
        $today->notices()->create(['type' => 'received', 'dedupe_key' => 'r', 'retry_key' => (string) Str::uuid(), 'status' => 'sent']);

        $this->artisan('line:remind', ['--dry-run' => true])->expectsOutputToContain($target->code)->assertSuccessful();
        $this->assertSame([], $this->pushed());

        $this->artisan('line:remind')->assertSuccessful();
        $this->artisan('line:remind')->assertSuccessful();

        $this->assertSame(['明日のご予約のお知らせ（2026年11月25日(水) 11:00〜11:30）'], $this->pushed());
    }

    public function test_きょう登録した予約や受付が届かなかった予約にも前日のお知らせを送る(): void
    {
        $reservation = $this->reservation($this->lineUser(), ['date' => '2026-11-25']);
        $reservation->notices()->create(['type' => 'received', 'dedupe_key' => 'r', 'retry_key' => (string) Str::uuid(), 'status' => 'skipped']);

        $this->artisan('line:remind')->assertSuccessful();
        $this->assertCount(1, $this->pushed());
    }

    public function test_前日のお知らせに失敗したら時間をおいて同じRetryKeyで送り直す(): void
    {
        $this->reservation($this->lineUser(), ['date' => '2026-11-25']);
        $this->fakeLine(['api.line.me/v2/bot/message/push' => Http::sequence()->push([], 500)->push([])]);

        CarbonImmutable::setTestNow('2026-11-24 18:00:00');
        $this->artisan('line:remind');
        CarbonImmutable::setTestNow('2026-11-24 18:10:00');
        $this->artisan('line:remind'); // ジョブ自身が送り直している間は積まない
        $this->assertCount(1, $this->pushed());

        CarbonImmutable::setTestNow('2026-11-24 18:50:00');
        $this->artisan('line:remind');
        $this->artisan('line:remind');
        $this->assertCount(2, $this->pushed());
        $this->assertSame('sent', ReservationNotice::sole()->status);
    }

    public function test_キューが遅れて当日になったら前日のお知らせは送らない(): void
    {
        $reservation = $this->reservation($this->lineUser(), ['date' => '2026-11-25']);
        $notice = $reservation->notices()->create(['type' => 'reminder', 'dedupe_key' => 'x', 'retry_key' => (string) Str::uuid()]);

        CarbonImmutable::setTestNow('2026-11-25 08:00:00');
        $this->assertTrue(app(ReservationNotifier::class)->deliver($notice));

        $this->assertSame('skipped', $notice->fresh()->status);
        $this->assertSame([], $this->pushed());
    }

    // ---- 送信の失敗・通数 ----

    public function test_送信に失敗しても予約は成立し同じRetryKeyで送り直す(): void
    {
        $this->fakeLine(['api.line.me/v2/bot/message/push' => Http::sequence()->push([], 500)->push([])]);
        $this->login();
        $this->book()->assertRedirect(route('booking.complete', Reservation::sole()->code));

        $notice = ReservationNotice::sole();
        $this->assertSame('failed', $notice->status);
        $this->assertTrue(app(ReservationNotifier::class)->deliver($notice));

        $keys = Http::recorded()->filter(fn ($p) => str_ends_with($p[0]->url(), '/message/push'))->map(fn ($p) => $p[0]->header('X-Line-Retry-Key')[0]);
        $this->assertCount(2, $keys);
        $this->assertCount(1, $keys->unique());
        $this->assertSame(1, LineMessage::where('message_type', 'notice')->count());
    }

    public function test_残りが少ないときは受付を止め確定などの大事なお知らせに回す(): void
    {
        $this->fakeLine(['api.line.me/v2/bot/message/quota/consumption' => Http::response(['totalUsage' => 195])]);
        $this->login();
        $this->book();
        $reservation = Reservation::sole();
        $this->assertSame('今月のPushの上限', $reservation->notices()->sole()->reason);
        $this->get(route('booking.complete', $reservation->code))->assertDontSee('LINEのトークにも');

        $this->changeStatus($reservation, 'confirmed');
        $this->assertCount(1, $this->pushed());
    }

    public function test_スタッフ返信のPushには1日の上限がある(): void
    {
        config(['line.push.staff_daily_limit' => 1]);
        $user = $this->lineUser();
        $this->actingAs(User::factory()->create());

        $this->post(route('admin.line.reply', $user), ['text' => '1通目'])->assertSessionHas('success');
        $this->post(route('admin.line.reply', $user), ['text' => '2通目'])->assertSessionHas('error');
        $this->assertSame(['1通目'], $this->pushed());
    }

    public function test_予約とキャンセルや切り替えを繰り返しても1日の上限で止まる(): void
    {
        $this->login();
        foreach (range(1, 7) as $i) {
            $this->book();
            $this->post(route('line.reservations.cancel', Reservation::latest('id')->first()->code));
        }
        $this->assertCount(5, $this->pushed());
        $this->get(route('booking.complete', Reservation::oldest('id')->first()->code))->assertSee('受付のお知らせをお送りします');
        $this->get(route('booking.complete', Reservation::latest('id')->first()->code))->assertDontSee('受付のお知らせをお送りします');
        $this->assertSame(2, ReservationNotice::where('reason', '本日のお知らせの上限')->count());

        // お店からのキャンセルは、受付の上限に達していても届く
        $this->book();
        $this->changeStatus(Reservation::latest('id')->first(), 'cancelled');
        $this->assertStringStartsWith('ご予約をキャンセルしました', $this->pushed()[5]);
    }

    public function test_データベースのエラーは画面に出さず異常として扱う(): void
    {
        // 予約の途中で本物のDBエラーを起こす（表を消すと、MySQL ではその時点で取り消せなくなる）
        MailLog::creating(fn () => DB::table('no_such_table')->insert(['x' => 1]));

        $this->book()->assertStatus(500)->assertSessionMissing('error');
        $this->assertSame(0, Reservation::count());
    }

    // ---- 対応待ち ----

    public function test_引き継いだ直後から対応待ちになり自動の案内やお知らせでは消えない(): void
    {
        $this->webhook(['type' => 'message', 'message' => ['type' => 'text', 'text' => 'スタッフと話したい']]);
        $user = LineUser::sole();
        $waiting = fn () => $this->assertTrue($user->fresh()->isWaitingForStaff() && LineUser::query()->waitingForStaff()->exists());
        $waiting();

        $this->webhook(['type' => 'postback', 'postback' => ['data' => 'action=menu']]);
        $this->changeStatus($this->reservation($user), 'confirmed');
        $waiting();

        $this->post(route('admin.line.reply', $user), ['text' => 'お待たせしました']);
        $this->assertFalse($user->fresh()->isWaitingForStaff());
        // 返信したあとのボタン操作では、対応待ちに戻さない
        $this->webhook(['type' => 'postback', 'postback' => ['data' => 'action=menu']]);
        $this->assertFalse($user->fresh()->isWaitingForStaff());
    }

    public function test_スタッフが自分で有人対応に切り替えただけでは対応待ちにしない(): void
    {
        $this->webhook(['type' => 'message', 'message' => ['type' => 'text', 'text' => '料金を教えて']]);
        $user = LineUser::sole();
        $user->switchToHuman('スタッフが手動で切り替え');

        $this->assertFalse($user->fresh()->isWaitingForStaff());
    }
}
