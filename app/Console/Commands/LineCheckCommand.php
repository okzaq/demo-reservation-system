<?php

namespace App\Console\Commands;

use App\Services\Line\LineMessagingClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * 公式LINEのボットが返事をできる状態かを確かめる（公開のたびに deploy.yml から本番で実行する）。
 * サイトは開くのに LINE だけ返事をしない、という状態に気づくためのもの。
 *
 * 友だちには何も送らず、AI の応答も作らない（費用はかからない）。キーの値は表示しない。
 */
class LineCheckCommand extends Command
{
    protected $signature = 'line:check
        {--wait=30 : キューワーカーが動くのを待つ秒数}';

    protected $description = '公式LINEのボットが返事をできる状態か（キー・Webhook・AI・キューワーカー）を確かめる';

    public function handle(LineMessagingClient $line): int
    {
        // どれか1つがだめでも、残りも確かめて一度に知らせる
        $results = [
            $this->check('キーの設定', $this->keys(...)),
            $this->check('LINEのWebhook', fn () => $this->webhook($line)),
            $this->check('リッチメニュー', fn () => $line->defaultRichMenuId() ? null : '登録されていません（php artisan line:richmenu で登録）'),
            $this->check('AIのキーとモデル', $this->ai(...)),
            $this->check('キューワーカー', $this->worker(...)),
        ];

        return in_array(false, $results, true) ? self::FAILURE : self::SUCCESS;
    }

    /** @param callable(): ?string $check 問題があれば、その内容を返す */
    private function check(string $name, callable $check): bool
    {
        try {
            $problem = $check();
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }

        if ($problem !== null) {
            $this->error("NG   {$name}: {$problem}");

            return false;
        }
        $this->line("OK   {$name}");

        return true;
    }

    private function keys(): ?string
    {
        $missing = array_keys(array_filter([
            'LINE_CHANNEL_SECRET' => blank(config('line.channel_secret')),
            'LINE_CHANNEL_ACCESS_TOKEN' => blank(config('line.channel_access_token')),
            'ANTHROPIC_API_KEY' => blank(config('line.ai.api_key')),
        ]));

        return $missing ? '.env に ' . implode('・', $missing) . ' がありません' : null;
    }

    private function webhook(LineMessagingClient $line): ?string
    {
        $expected = rtrim((string) config('app.url'), '/') . '/api/line/webhook';
        $webhook = $line->webhookEndpoint();

        if ($webhook['endpoint'] !== $expected) {
            return "URLが違います（登録: {$webhook['endpoint']} / 正: {$expected}）";
        }
        if (! $webhook['active']) {
            return '「Webhookの利用」がオフです（LINE Developers で切り替える）';
        }

        // LINE から署名つきの空の Webhook を送ってもらう（チャネルシークレットが違えば 401 になる）
        $test = $line->testWebhook();

        return $test['success'] ? null : "LINEからの接続テストに失敗しました（{$test['statusCode']} {$test['reason']}）";
    }

    private function ai(): ?string
    {
        // モデルの情報を見るだけなので、費用はかからない
        $response = Http::withHeaders([
            'x-api-key' => (string) config('line.ai.api_key'),
            'anthropic-version' => '2023-06-01',
        ])->timeout(15)->get('https://api.anthropic.com/v1/models/' . config('line.ai.model'));

        return $response->successful()
            ? null
            : "HTTP {$response->status()} " . $response->json('error.type');
    }

    /** 小さなジョブを1つ流し、実際に処理されるかを見る */
    private function worker(): ?string
    {
        $key = 'line-check:' . Str::uuid();
        dispatch(static function () use ($key) {
            Cache::put($key, true, 300);
        });

        $wait = (int) $this->option('wait');
        for ($i = 0; ! Cache::has($key); $i++) {
            if ($i >= $wait) {
                return "{$wait}秒待っても処理されません（queue:work が動いているか確認）";
            }
            Sleep::for(1)->second();
        }
        Cache::forget($key);

        return null;
    }
}
