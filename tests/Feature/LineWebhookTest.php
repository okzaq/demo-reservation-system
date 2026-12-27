<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LineMessage;
use App\Models\LineUser;
use App\Models\LineWebhookEvent;
use App\Models\Reservation;
use App\Models\Service;
use App\Services\Line\Ai\ClaudeShopAssistant;
use App\Services\Line\LineEventHandler;
use App\Services\Line\LineSignature;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LINE Webhook → イベント処理 → AI応答 → Reply の流れ。
 * LINE と Claude の HTTP はすべて Http::fake で差し替える（キューは sync）。
 */
class LineWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-channel-secret';
    private const USER_ID = 'U0123456789abcdef0123456789abcdef';

    private Service $cut;

    protected function setUp(): void
    {
        parent::setUp();

        // 2026-11-24(火) 09:00 に固定（翌日は水曜で営業日）
        CarbonImmutable::setTestNow('2026-11-24 09:00:00');

        config([
            'line.channel_secret' => self::SECRET,
            'line.channel_access_token' => 'test-access-token',
            'line.ai.api_key' => null,
            'line.booking_url' => 'https://demo.example.test/',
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
        Http::fake($extra + [
            'api.line.me/v2/bot/profile/*' => Http::response(['displayName' => 'テスト 花子', 'pictureUrl' => '']),
            'api.line.me/v2/bot/message/quota/consumption' => Http::response(['totalUsage' => 0]),
            'api.line.me/*' => Http::response([]),
        ]);
    }

    private function event(string $type, array $fields = []): array
    {
        return array_merge([
            'type' => $type,
            'webhookEventId' => (string) Str::ulid(),
            'timestamp' => now()->getTimestampMs(),
            'source' => ['type' => 'user', 'userId' => self::USER_ID],
            'replyToken' => 'reply-' . Str::random(10),
            'mode' => 'active',
            'deliveryContext' => ['isRedelivery' => false],
        ], $fields);
    }

    private function textEvent(string $text): array
    {
        return $this->event('message', ['message' => ['type' => 'text', 'id' => '1', 'text' => $text]]);
    }

    private function postWebhook(array $events, ?string $signature = null)
    {
        $body = json_encode(['destination' => 'Ubot', 'events' => $events], JSON_UNESCAPED_UNICODE);

        return $this->call('POST', '/api/line/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => $signature ?? LineSignature::sign($body, self::SECRET),
        ], $body);
    }

    /** LINE の Reply API に送られたテキスト */
    private function repliedTexts(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/v2/bot/message/reply'))
            ->map(fn ($pair) => $pair[0]->data()['messages'][0]['text'])
            ->values()
            ->all();
    }

    private function claudeResponse(array $content, string $stopReason): array
    {
        return [
            'id' => 'msg_' . Str::random(8),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5',
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
        ];
    }

    // ---- 署名・冪等性 ----

    public function test_署名が不正なWebhookは401で拒否し何も処理しない(): void
    {
        $this->postWebhook([$this->textEvent('こんにちは')], 'invalid-signature')->assertStatus(401);

        $this->assertSame(0, LineUser::count());
        Http::assertNothingSent();
    }

    public function test_検証ボタンの空のWebhookには200を返す(): void
    {
        $this->postWebhook([])->assertOk();
    }

    public function test_同じwebhookEventIdの再送は一度だけ処理する(): void
    {
        $event = $this->event('follow', ['follow' => ['isUnblocked' => false]]);

        $this->postWebhook([$event])->assertOk();
        $redelivered = $event;
        $redelivered['deliveryContext']['isRedelivery'] = true;
        $this->postWebhook([$redelivered])->assertOk();

        $this->assertSame(1, LineWebhookEvent::count());
        $this->assertCount(1, $this->repliedTexts());
    }

    // ---- follow / unfollow / postback ----

    public function test_友だち追加でプロフィールを保存しあいさつをReplyで返す(): void
    {
        $event = $this->event('follow', ['follow' => ['isUnblocked' => false]]);
        $this->postWebhook([$event])->assertOk();

        $user = LineUser::firstWhere('line_user_id', self::USER_ID);
        $this->assertSame('テスト 花子', $user->display_name);
        $this->assertSame('active', $user->status);
        $this->assertSame([LineEventHandler::GREETING], $this->repliedTexts());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/bot/message/reply')
            && $r['replyToken'] === $event['replyToken']
            && $r->hasHeader('Authorization', 'Bearer test-access-token'));
        // 応答は Reply のみ（Push は使わない）
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/message/push'));
    }

    public function test_ブロックされたら状態をブロック中にする(): void
    {
        $this->postWebhook([$this->event('follow')]);
        $unfollow = $this->event('unfollow');
        unset($unfollow['replyToken']);
        $this->postWebhook([$unfollow])->assertOk();

        $this->assertTrue(LineUser::firstWhere('line_user_id', self::USER_ID)->isBlocked());
    }

    public function test_リッチメニューのメニュー料金ボタンでメニューを返す(): void
    {
        $this->postWebhook([$this->event('postback', ['postback' => ['data' => 'action=menu']])])->assertOk();

        $reply = $this->repliedTexts()[0];
        $this->assertStringContainsString('カット（30分）¥4,400', $reply);
        $this->assertStringContainsString('https://demo.example.test/', $reply);
    }

    // ---- AI 応答（モック：APIキー未設定時） ----

    public function test_APIキー未設定でもモックAIが実データの空き枠で答える(): void
    {
        $customer = Customer::create(['name' => '山田 太郎', 'phone' => '09011112222']);
        Reservation::create([
            'code' => 'RTEST001', 'customer_id' => $customer->id, 'service_id' => $this->cut->id,
            'date' => '2026-11-25', 'starts_at' => '14:00', 'ends_at' => '14:30', 'status' => 'confirmed',
        ]);

        $this->postWebhook([$this->textEvent('明日の午後空いてる？')])->assertOk();

        $reply = $this->repliedTexts()[0];
        $this->assertStringContainsString('11月25日', $reply);
        $this->assertStringContainsString('13:30 / 14:30', $reply); // 予約済みの 14:00 は出ない
        $ai = LineMessage::where('sender', 'ai')->first();
        $this->assertSame(['search_availability'], $ai->meta['tools']);
        $this->assertSame('mock', $ai->meta['engine']);
    }

    // ---- AI 応答（Claude） ----

    public function test_Claudeが道具で空き枠を調べてReplyで答える(): void
    {
        config(['line.ai.api_key' => 'test-anthropic-key']);
        $this->fakeLine([
            'api.anthropic.com/*' => Http::sequence()
                ->push($this->claudeResponse([
                    ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'search_availability',
                     'input' => ['date' => '2026-11-25', 'period' => 'afternoon']],
                ], 'tool_use'))
                ->push($this->claudeResponse([
                    ['type' => 'text', 'text' => '明日11月25日(水)の午後は12:00から空いています。'],
                ], 'end_turn')),
        ]);

        $this->postWebhook([$this->textEvent('明日の午後空いてる？')])->assertOk();

        $this->assertSame(['明日11月25日(水)の午後は12:00から空いています。'], $this->repliedTexts());

        $claudeCalls = Http::recorded()->filter(fn ($p) => str_contains($p[0]->url(), 'api.anthropic.com'))->values();
        $this->assertCount(2, $claudeCalls);
        $first = $claudeCalls[0][0];
        $this->assertTrue($first->hasHeader('Authorization', 'Bearer test-anthropic-key'));
        $this->assertSame('claude-haiku-5-5', $first['model']);
        $this->assertSame(['effort' => 'medium'], $first['output_config']);
        $this->assertSame(4096, $first['max_tokens']); // 考える分も含む上限
        $this->assertSame('明日の午後空いてる？', $first['messages'][0]['content']);
        // 2回目のリクエストに道具の結果（実データの空き枠）が入っている
        $toolResult = collect($claudeCalls[1][0]['messages'])->last()['content'][0];
        $this->assertSame('tool_result', $toolResult['type']);
        $this->assertSame('toolu_01', $toolResult['tool_use_id']);
        $this->assertStringContainsString('"12:00"', $toolResult['content']);

        $this->assertSame(['search_availability'], LineMessage::where('sender', 'ai')->first()->meta['tools']);
    }

    public function test_道具の往復ではthinkingをそのまま返し前に送った内容を変えない(): void
    {
        config(['line.ai.api_key' => 'test-anthropic-key']);
        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'EqQBCg+sig/abc=='];
        $responses = [
            $this->claudeResponse([
                $thinking,
                ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_menu', 'input' => new \stdClass()],
            ], 'tool_use'),
            $this->claudeResponse([
                $thinking,
                ['type' => 'text', 'text' => 'カットは4,400円です。'],
            ], 'end_turn'),
        ];
        $this->fakeLine(['api.anthropic.com/*' => function () use (&$responses) {
            // 応答を待つ間に時計が進んでも、2回目に送る system は1回目と同じでなければならない
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());

            return Http::response(array_shift($responses));
        }]);

        $this->postWebhook([$this->textEvent('カットはいくら？')])->assertOk();

        $this->assertSame(['カットは4,400円です。'], $this->repliedTexts());

        [$first, $second] = Http::recorded()
            ->filter(fn ($p) => str_contains($p[0]->url(), 'api.anthropic.com'))
            ->map(fn ($p) => json_decode($p[0]->body()))
            ->values()
            ->all();
        $this->assertStringContainsString('2026年11月24日(火) 09:00', $first->system[1]->text);
        $this->assertEquals($first->system, $second->system);
        $this->assertEquals($first->tools, $second->tools);
        $this->assertEquals($first->messages, array_slice($second->messages, 0, count($first->messages)));

        $assistant = $second->messages[count($first->messages)];
        $this->assertSame('assistant', $assistant->role);
        $this->assertEquals((object) $thinking, $assistant->content[0]);
        $this->assertEquals(new \stdClass(), $assistant->content[1]->input); // 空の入力は [] ではなく {} のまま
    }

    /** @return array<string, array{string, list<array<string, mixed>>}> */
    public static function 答えになっていない応答(): array
    {
        return [
            '安全上の理由で断られた' => ['refusal', []],
            '断られる前の文がある' => ['refusal', [['type' => 'text', 'text' => 'ご質問の件ですが、']]],
            '考えるだけで上限に達した' => ['max_tokens', [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']]],
            '文の途中で上限に達した' => ['max_tokens', [['type' => 'text', 'text' => '当日のキャンセルは']]],
            '本文が空のまま終わった' => ['end_turn', [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']]],
        ];
    }

    #[DataProvider('答えになっていない応答')]
    public function test_答えになっていない応答は途中の文を送らず定型文で返しAI回数に数える(string $stopReason, array $content): void
    {
        config(['line.ai.api_key' => 'test-anthropic-key']);
        $this->fakeLine(['api.anthropic.com/*' => Http::response($this->claudeResponse($content, $stopReason))]);

        $this->postWebhook([$this->textEvent('当日でもキャンセルできる？')])->assertOk();

        $this->assertSame([ClaudeShopAssistant::FALLBACK], $this->repliedTexts());
        // API の費用はかかっているので、1日の回数上限の対象にする
        $this->assertSame(1, LineMessage::where('sender', 'ai')->count());
    }

    public function test_人と話したいと言われたら有人対応に切り替え以後AIは返信しない(): void
    {
        config(['line.ai.api_key' => 'test-anthropic-key']);
        $this->fakeLine([
            'api.anthropic.com/*' => Http::response($this->claudeResponse([
                ['type' => 'tool_use', 'id' => 'toolu_02', 'name' => 'handoff_to_staff',
                 'input' => ['reason' => 'request_human', 'summary' => 'スタッフとの会話を希望']],
            ], 'tool_use')),
        ]);

        $this->postWebhook([$this->textEvent('スタッフと話したいです')])->assertOk();

        $user = LineUser::firstWhere('line_user_id', self::USER_ID);
        $this->assertFalse($user->ai_enabled);
        $this->assertStringContainsString('スタッフとの会話を希望', $user->handoff_reason);
        $this->assertSame([LineEventHandler::HANDOFF_MESSAGE], $this->repliedTexts());

        // 有人対応中のメッセージには返信せず、返信トークンを残す
        $event = $this->textEvent('よろしくお願いします');
        $this->postWebhook([$event])->assertOk();
        $this->assertCount(1, $this->repliedTexts());
        $this->assertSame($event['replyToken'], LineMessage::latest('id')->first()->reply_token);
        $this->assertTrue($user->fresh()->isWaitingForStaff());
    }

    public function test_Claude_APIのエラー時は定型文で返しAI回数に数えない(): void
    {
        config(['line.ai.api_key' => 'test-anthropic-key']);
        $this->fakeLine(['api.anthropic.com/*' => fn () => Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'x']], 500)]);

        $this->postWebhook([$this->textEvent('料金は？')])->assertOk();

        $this->assertSame([ClaudeShopAssistant::FALLBACK], $this->repliedTexts());
        $this->assertSame(0, LineMessage::where('sender', 'ai')->count());
    }

    // ---- 回数制限 ----

    public function test_1人1日のAI応答上限を超えたら定型文で返す(): void
    {
        config(['line.ai.daily_limit_per_user' => 1]);

        $this->postWebhook([$this->textEvent('料金を教えて')]);
        $this->postWebhook([$this->textEvent('駐車場はある？')]);

        $replies = $this->repliedTexts();
        $this->assertStringContainsString('カット', $replies[0]);
        $this->assertSame(LineEventHandler::USER_LIMIT_MESSAGE, $replies[1]);
        $this->assertSame(1, LineMessage::where('sender', 'ai')->count());
    }

    public function test_全体の1日のAI応答上限を超えたら定型文で返す(): void
    {
        config(['line.ai.daily_limit_total' => 0]);

        $this->postWebhook([$this->textEvent('料金を教えて')]);

        $this->assertSame([LineEventHandler::TOTAL_LIMIT_MESSAGE], $this->repliedTexts());
    }

    public function test_予約番号と電話番号の下4桁で本人の予約を確認できる(): void
    {
        $customer = Customer::create(['name' => '山田 太郎', 'phone' => '09011112222']);
        Reservation::create([
            'code' => 'RAB12CD3', 'customer_id' => $customer->id, 'service_id' => $this->cut->id,
            'date' => '2026-11-26', 'starts_at' => '10:30', 'ends_at' => '11:00', 'status' => 'confirmed',
        ]);

        $this->postWebhook([$this->textEvent('RAB12CD3 9999')]);
        $this->postWebhook([$this->textEvent('RAB12CD3 2222')]);

        $replies = $this->repliedTexts();
        $this->assertStringContainsString('見つかりませんでした', $replies[0]);
        $this->assertStringContainsString('10:30〜11:00', $replies[1]);
    }
}
