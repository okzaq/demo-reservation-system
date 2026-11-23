<?php

namespace App\Console\Commands;

use App\Models\LineMessage;
use App\Models\LineUser;
use App\Services\Line\LineSignature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 署名つきのテスト用 Webhook を自分のアプリに送り、Webhook→AI応答→会話ログの流れを試す。
 * LINE公式アカウントがなくても動く（LINEへの送信は必ずログのみ＝dry-run にする）。
 *
 * 例:
 *   php artisan line:simulate --follow
 *   php artisan line:simulate "明日の午後空いてる？"
 *   php artisan line:simulate --postback=menu
 *   php artisan line:simulate "スタッフと話したい"
 */
class LineSimulateCommand extends Command
{
    protected $signature = 'line:simulate
        {text? : 送るテキスト}
        {--user=Udemo0000000000000000000000000001 : LINEの userId（架空）}
        {--name=デモ 太郎 : 表示名（架空）}
        {--follow : 友だち追加イベントを送る}
        {--unfollow : ブロックイベントを送る}
        {--postback= : リッチメニューの postback（menu / my_reservation / ask_ai）}';

    protected $description = '署名つきのテスト用 Webhook を送って LINE ボットの動きを確かめる（LINE には送信しない）';

    public function handle(Kernel $kernel): int
    {
        // 本物の LINE には送らない・処理はその場で行う
        config([
            'line.channel_access_token' => null,
            'line.channel_secret' => config('line.channel_secret') ?: 'local-simulate-secret',
            'queue.default' => 'sync',
        ]);

        $userId = (string) $this->option('user');
        $base = [
            'webhookEventId' => (string) Str::ulid(),
            'timestamp' => now()->getTimestampMs(),
            'source' => ['type' => 'user', 'userId' => $userId],
            'replyToken' => Str::random(32),
            'mode' => 'active',
            'deliveryContext' => ['isRedelivery' => false],
        ];

        $event = match (true) {
            (bool) $this->option('follow') => $base + ['type' => 'follow', 'follow' => ['isUnblocked' => false]],
            (bool) $this->option('unfollow') => array_diff_key($base, ['replyToken' => true]) + ['type' => 'unfollow'],
            filled($this->option('postback')) => $base + ['type' => 'postback', 'postback' => ['data' => 'action=' . $this->option('postback')]],
            filled($this->argument('text')) => $base + ['type' => 'message', 'message' => [
                'type' => 'text', 'id' => (string) random_int(10 ** 15, 10 ** 16 - 1), 'text' => (string) $this->argument('text'),
            ]],
            default => null,
        };

        if (! $event) {
            $this->error('テキスト、または --follow / --unfollow / --postback= のどれかを指定してください');

            return self::FAILURE;
        }

        $lastId = (int) LineMessage::max('id');
        $body = json_encode(['destination' => 'Udemo-bot', 'events' => [$event]], JSON_UNESCAPED_UNICODE);
        $request = Request::create('/api/line/webhook', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => LineSignature::sign($body, config('line.channel_secret')),
        ], content: $body);

        $response = $kernel->handle($request);
        url()->forceRootUrl(config('app.url')); // 内部リクエストで変わった URL の基点を戻す
        $this->line("Webhook: HTTP {$response->getStatusCode()}");

        $user = LineUser::where('line_user_id', $userId)->first();
        if ($user && $user->display_name === '') {
            $user->update(['display_name' => (string) $this->option('name')]);
        }

        foreach (LineMessage::where('id', '>', $lastId)->orderBy('id')->get() as $m) {
            $this->line(sprintf('[%s] %s', $m->senderLabel(), $m->text));
        }
        if ($user) {
            $this->line('管理画面: ' . route('admin.line.show', $user));
        }

        return self::SUCCESS;
    }
}
