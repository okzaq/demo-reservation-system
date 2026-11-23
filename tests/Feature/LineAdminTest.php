<?php

namespace Tests\Feature;

use App\Models\LineMessage;
use App\Models\LineUser;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 管理画面の LINE 会話：表示・有人対応の切り替え・スタッフ返信・Push 上限・コマンド */
class LineAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private LineUser $lineUser;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'line.channel_access_token' => 'test-access-token',
            'line.push.monthly_limit' => 200,
            'line.push.safety_margin' => 10,
        ]);
        Http::fake([
            'api.line.me/v2/bot/message/quota/consumption' => Http::response(['totalUsage' => 0]),
            'api.line.me/v2/bot/richmenu' => Http::response(['richMenuId' => 'richmenu-new']),
            'api.line.me/v2/bot/richmenu/list' => Http::response(['richmenus' => [['richMenuId' => 'richmenu-old', 'name' => '旧']]]),
            '*' => Http::response([]),
        ]);

        $this->admin = User::factory()->create();
        $this->lineUser = LineUser::create(['line_user_id' => 'Uadmin0000000000000000000000000001', 'display_name' => 'テスト 次郎']);
        $this->lineUser->messages()->create(['direction' => 'in', 'sender' => 'user', 'text' => '明日空いてますか？']);
        $this->lineUser->messages()->create(['direction' => 'out', 'sender' => 'ai', 'text' => '明日は10:00から空いています。', 'delivery' => 'reply', 'status' => 'sent']);
    }

    private function pushRequests()
    {
        return Http::recorded()->filter(fn ($p) => str_ends_with($p[0]->url(), '/v2/bot/message/push'));
    }

    public function test_未ログインではLINE会話を見られない(): void
    {
        $this->get(route('admin.line'))->assertRedirect(route('login'));
        $this->get(route('admin.line.show', $this->lineUser))->assertRedirect(route('login'));
        $this->post(route('admin.line.reply', $this->lineUser), ['text' => 'x'])->assertRedirect(route('login'));
    }

    public function test_会話の一覧と履歴を表示できる(): void
    {
        $this->actingAs($this->admin)->get(route('admin.line'))
            ->assertOk()->assertSee('テスト 次郎')->assertSee('明日は10:00から空いています。');

        $this->actingAs($this->admin)->get(route('admin.line.show', $this->lineUser))
            ->assertOk()->assertSee('明日空いてますか？')->assertSee('AI応答');
    }

    public function test_有人対応とAI応答を切り替えられる(): void
    {
        $this->actingAs($this->admin)->patch(route('admin.line.mode', $this->lineUser), ['ai_enabled' => 0])
            ->assertSessionHas('success');
        $this->assertFalse($this->lineUser->fresh()->ai_enabled);

        $this->actingAs($this->admin)->patch(route('admin.line.mode', $this->lineUser), ['ai_enabled' => 1]);
        $this->assertTrue($this->lineUser->fresh()->ai_enabled);
    }

    public function test_返信トークンがなければPushで送り有人対応に切り替える(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.line.reply', $this->lineUser), ['text' => 'スタッフの岡田です。ご来店お待ちしています。'])
            ->assertSessionHas('success');

        $this->assertCount(1, $this->pushRequests());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/message/push')
            && $r['to'] === $this->lineUser->line_user_id
            && $r->hasHeader('X-Line-Retry-Key'));

        $log = LineMessage::where('sender', 'staff')->first();
        $this->assertSame('push', $log->delivery);
        $this->assertSame('sent', $log->status);
        $this->assertFalse($this->lineUser->fresh()->ai_enabled);
    }

    public function test_受信直後なら返信トークンを使い無料のReplyで送る(): void
    {
        $this->lineUser->switchToHuman('テスト');
        $this->lineUser->messages()->create(['direction' => 'in', 'sender' => 'user', 'text' => 'まだですか？', 'reply_token' => 'fresh-token']);

        $this->actingAs($this->admin)->post(route('admin.line.reply', $this->lineUser), ['text' => 'お待たせしました']);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/message/reply') && $r['replyToken'] === 'fresh-token');
        $this->assertCount(0, $this->pushRequests());
        $this->assertSame('reply', LineMessage::where('sender', 'staff')->first()->delivery);
        // 使った返信トークンは消す
        $this->assertSame(0, LineMessage::whereNotNull('reply_token')->count());
    }

    public function test_Pushの月間上限が近いと送信を止める(): void
    {
        config(['line.push.monthly_limit' => 3, 'line.push.safety_margin' => 1]);
        foreach ([1, 2] as $i) {
            $this->lineUser->messages()->create(['direction' => 'out', 'sender' => 'staff', 'text' => "過去の送信{$i}", 'delivery' => 'push', 'status' => 'sent']);
        }

        $this->actingAs($this->admin)
            ->post(route('admin.line.reply', $this->lineUser), ['text' => '送れないはず'])
            ->assertSessionHas('error');

        $this->assertCount(0, $this->pushRequests());
        $this->assertSame(0, LineMessage::where('text', '送れないはず')->count());
    }

    public function test_ブロック中のお客様には送信できない(): void
    {
        $this->lineUser->update(['status' => 'blocked']);

        $this->actingAs($this->admin)
            ->post(route('admin.line.reply', $this->lineUser), ['text' => 'こんにちは'])
            ->assertSessionHas('error');

        $this->assertCount(0, $this->pushRequests());
    }

    public function test_リッチメニューを登録して既定にし古いメニューを消す(): void
    {
        $this->artisan('line:richmenu')->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/bot/richmenu/validate') && count($r['areas']) === 4);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api-data.line.me/v2/bot/richmenu/richmenu-new/content'
            && $r->hasHeader('Content-Type', 'image/png'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/bot/user/all/richmenu/richmenu-new'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/v2/bot/richmenu/richmenu-old'));
    }

    public function test_simulateコマンドでキーなしでも会話の流れを試せる(): void
    {
        config(['line.channel_secret' => null, 'line.ai.api_key' => null]);
        Service::create(['name' => 'カット', 'duration_minutes' => 30, 'price' => 4400]);

        $this->artisan('line:simulate', ['text' => '料金を教えて', '--user' => 'Usim0000000000000000000000000001'])
            ->assertSuccessful();

        $user = LineUser::firstWhere('line_user_id', 'Usim0000000000000000000000000001');
        $this->assertSame('デモ 太郎', $user->display_name);
        $reply = $user->messages()->where('sender', 'ai')->first();
        $this->assertStringContainsString('カット', $reply->text);
        $this->assertSame('dry_run', $reply->status);
        // 本物の LINE には送らない
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/message/reply'));
    }
}
