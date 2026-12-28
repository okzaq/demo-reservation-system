<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** 公開後の自動確認（line:check）。LINE と Claude の HTTP は Http::fake で差し替える */
class LineCheckTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://demo.example.test',
            'line.channel_secret' => 'test-channel-secret',
            'line.channel_access_token' => 'test-access-token',
            'line.ai.api_key' => 'test-anthropic-key',
            'line.booking_url' => 'https://demo.example.test',
            'line.liff.id' => null,
        ]);
    }

    private function fake(array $extra = []): void
    {
        Http::preventStrayRequests();
        Http::fake($extra + [
            'api.line.me/v2/bot/channel/webhook/endpoint' => Http::response(['endpoint' => 'https://demo.example.test/api/line/webhook', 'active' => true]),
            'api.line.me/v2/bot/channel/webhook/test' => Http::response(['success' => true, 'statusCode' => 200, 'reason' => 'OK']),
            'api.line.me/v2/bot/user/all/richmenu' => Http::response(['richMenuId' => 'richmenu-1']),
            'api.line.me/v2/bot/richmenu/richmenu-1' => Http::response(['areas' => [['action' => ['type' => 'uri', 'uri' => 'https://demo.example.test']]]]),
            'api.line.me/v2/bot/message/validate/push' => Http::response([]),
            'api.anthropic.com/v1/models/*' => Http::response(['id' => 'claude-haiku-5-5']),
        ]);
    }

    public function test_すべて整っていれば成功し友だちには何も送らない(): void
    {
        $this->fake();

        $this->artisan('line:check')->assertSuccessful();

        Http::assertNotSent(fn ($request) => preg_match('#/message/(push|reply|multicast|broadcast)#', $request->url()));
    }

    public function test_キーが無ければ名前だけを知らせて失敗する(): void
    {
        $this->fake();
        config(['line.channel_secret' => null, 'line.ai.api_key' => null]);

        $this->artisan('line:check')
            ->expectsOutputToContain('LINE_CHANNEL_SECRET・ANTHROPIC_API_KEY')
            ->doesntExpectOutputToContain('test-access-token')
            ->assertFailed();
    }

    public function test_Webhookの問題を見つける(): void
    {
        $url = 'api.line.me/v2/bot/channel/webhook/endpoint';
        $right = 'https://demo.example.test/api/line/webhook';

        foreach ([
            '未登録' => [$url => Http::response(['message' => 'Webhook endpoint not found'], 404)],
            'URLが違います' => [$url => Http::response(['endpoint' => 'https://old.example.test/', 'active' => true])],
            'オフです' => [$url => Http::response(['endpoint' => $right, 'active' => false])],
            '接続テストに失敗' => ['api.line.me/v2/bot/channel/webhook/test' => Http::response(['success' => false, 'statusCode' => 401, 'reason' => 'UNAUTHORIZED'])],
        ] as $message => $fake) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            $this->fake($fake);

            $this->artisan('line:check')->expectsOutputToContain($message)->assertFailed();
        }
    }

    public function test_メニューが未登録のときやAIのキーが無効なときは失敗する(): void
    {
        $this->fake(['api.line.me/v2/bot/user/all/richmenu' => Http::response([], 404)]);
        $this->artisan('line:check')->expectsOutputToContain('リッチメニュー: 登録されていません')->assertFailed();

        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'authentication_error']], 401)]);
        $this->artisan('line:check')->expectsOutputToContain('authentication_error')->assertFailed();
    }

    public function test_LIFFを設定したのにメニューを登録し直していなければ失敗する(): void
    {
        $this->fake();
        config(['line.liff.id' => '1234567890-AbcdEfgh']);

        $this->artisan('line:check')->expectsOutputToContain('行き先が違います')->assertFailed();
    }

    public function test_お知らせの形が正しくなければ失敗する(): void
    {
        $this->fake(['api.line.me/v2/bot/message/validate/push' => Http::response(['message' => 'invalid'], 400)]);

        $this->artisan('line:check')->expectsOutputToContain('予約のお知らせの形')->assertFailed();
    }

    public function test_キューワーカーが止まっていれば失敗する(): void
    {
        $this->fake();
        Queue::fake(); // ジョブは積まれるが、だれも処理しない
        Sleep::fake();

        $this->artisan('line:check', ['--wait' => 3])
            ->expectsOutputToContain('キューワーカー: 3秒待っても処理されません')
            ->assertFailed();

        Sleep::assertSleptTimes(3);
    }
}
