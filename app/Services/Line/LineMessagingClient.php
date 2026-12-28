<?php

namespace App\Services\Line;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Messaging API の呼び出し。使う API が少ないため公式SDKは使わず、
 * Laravel の HTTP クライアントで直接呼ぶ（テストでは Http::fake で差し替える）。
 *
 * アクセストークン未設定のときは実際には送らず、ログに残して 'dry_run' を返す
 * （LINE公式アカウントがなくてもローカルで一連の流れを試せるようにするため）。
 */
class LineMessagingClient
{
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const DRY_RUN = 'dry_run';

    public function isConfigured(): bool
    {
        return filled(config('line.channel_access_token'));
    }

    /** Reply API（無料枠の通数に数えない）。返信トークンは1回だけ使える */
    public function reply(string $replyToken, array $messages): string
    {
        return $this->send('/v2/bot/message/reply', [
            'replyToken' => $replyToken,
            'messages' => $messages,
        ]);
    }

    /**
     * Push API（無料枠の通数に数える）。呼ぶ前に PushQuota で残りを確認すること。
     * X-Line-Retry-Key をつけ、通信エラーで再送しても二重に届かないようにする。
     */
    public function push(string $to, array $messages, ?string $retryKey = null): string
    {
        return $this->send('/v2/bot/message/push', [
            'to' => $to,
            'messages' => $messages,
        ], ['X-Line-Retry-Key' => $retryKey ?? (string) Str::uuid()]);
    }

    /** 「入力中…」の表示（AIの応答を待つ間に出す。通数には数えない） */
    public function showLoading(string $userId, int $seconds = 20): void
    {
        if (! $this->isConfigured()) {
            return;
        }
        // 補助的な表示なので、失敗しても応答の処理は止めない
        rescue(fn () => $this->request()->post('/v2/bot/chat/loading/start', [
            'chatId' => $userId,
            'loadingSeconds' => $seconds,
        ]), report: false);
    }

    /** @return array{displayName?: string, pictureUrl?: string}|null */
    public function profile(string $userId): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }
        $response = rescue(fn () => $this->request()->get('/v2/bot/profile/' . urlencode($userId)), report: false);

        return $response?->successful() ? $response->json() : null;
    }

    /** 友だちか（ブロック中も「友だちでない」になる）。確かめられなければ null */
    public function isFriend(string $userId): ?bool
    {
        if (! $this->isConfigured()) {
            return null;
        }
        $response = rescue(fn () => $this->request()->get('/v2/bot/profile/' . urlencode($userId)), report: false);

        return match (true) {
            $response?->successful() => true,
            $response?->status() === 404 => false,
            default => null,
        };
    }

    /** Push するメッセージの形が正しいかを LINE に確かめてもらう（だれにも送らない）。問題があれば例外 */
    public function validatePush(array $messages): void
    {
        $this->ensure($this->request()->post('/v2/bot/message/validate/push', ['messages' => $messages]), 'お知らせの形の検証');
    }

    /** 今月すでに使った通数（LINE側の集計）。取れなければ null */
    public function monthlyUsage(): ?int
    {
        if (! $this->isConfigured()) {
            return null;
        }
        $response = rescue(fn () => $this->request()->get('/v2/bot/message/quota/consumption'), report: false);

        return $response?->successful() ? (int) $response->json('totalUsage') : null;
    }

    // ---- リッチメニュー ----

    public function validateRichMenu(array $richMenu): void
    {
        $this->ensure($this->request()->post('/v2/bot/richmenu/validate', $richMenu), 'リッチメニューの検証');
    }

    public function createRichMenu(array $richMenu): string
    {
        $response = $this->ensure($this->request()->post('/v2/bot/richmenu', $richMenu), 'リッチメニューの作成');

        return $response->json('richMenuId');
    }

    public function uploadRichMenuImage(string $richMenuId, string $path): void
    {
        $mime = str_ends_with(strtolower($path), '.png') ? 'image/png' : 'image/jpeg';
        $response = $this->request(config('line.data_api_base'))
            ->withBody(file_get_contents($path), $mime)
            ->post('/v2/bot/richmenu/' . $richMenuId . '/content');
        $this->ensure($response, 'リッチメニュー画像のアップロード');
    }

    public function setDefaultRichMenu(string $richMenuId): void
    {
        $this->ensure($this->request()->post('/v2/bot/user/all/richmenu/' . $richMenuId), '既定のリッチメニューの設定');
    }

    /** @return list<array{richMenuId: string, name: string}> */
    public function listRichMenus(): array
    {
        return $this->ensure($this->request()->get('/v2/bot/richmenu/list'), 'リッチメニューの一覧')->json('richmenus', []);
    }

    public function deleteRichMenu(string $richMenuId): void
    {
        $this->ensure($this->request()->delete('/v2/bot/richmenu/' . $richMenuId), 'リッチメニューの削除');
    }

    /** 全員に表示する既定のリッチメニュー。未登録なら null */
    public function defaultRichMenuId(): ?string
    {
        $response = $this->request()->get('/v2/bot/user/all/richmenu');
        if ($response->status() === 404) {
            return null;
        }

        return $this->ensure($response, '既定のリッチメニューの取得')->json('richMenuId');
    }

    public function richMenu(string $richMenuId): array
    {
        return $this->ensure($this->request()->get('/v2/bot/richmenu/' . $richMenuId), 'リッチメニューの取得')->json();
    }

    // ---- Webhook の状態（line:check で使う） ----

    /** @return array{endpoint: string, active: bool} */
    public function webhookEndpoint(): array
    {
        $response = $this->request()->get('/v2/bot/channel/webhook/endpoint');
        if ($response->status() === 404) {
            return ['endpoint' => '未登録', 'active' => false];
        }
        $this->ensure($response, 'Webhook の設定の取得');

        return ['endpoint' => (string) $response->json('endpoint'), 'active' => (bool) $response->json('active')];
    }

    /** LINE から登録済みの URL へ、空の Webhook を送ってもらう。@return array{success: bool, statusCode: int, reason: string} */
    public function testWebhook(): array
    {
        $response = $this->ensure(
            $this->request()->timeout(20)->withBody('{}')->post('/v2/bot/channel/webhook/test'),
            'Webhook の接続テスト',
        );

        return [
            'success' => (bool) $response->json('success'),
            'statusCode' => (int) $response->json('statusCode'),
            'reason' => (string) $response->json('reason'),
        ];
    }

    // ---- 内部 ----

    private function send(string $path, array $payload, array $headers = []): string
    {
        if (! $this->isConfigured()) {
            Log::info('[LINE dry-run] ' . $path, $payload);

            return self::DRY_RUN;
        }

        try {
            $response = $this->request()->withHeaders($headers)->post($path, $payload);
        } catch (ConnectionException $e) {
            Log::warning('[LINE] 接続できませんでした', ['path' => $path, 'message' => $e->getMessage()]);

            return self::FAILED;
        }

        // 409 = 同じ Retry-Key で送信済み（＝届いている）
        if ($response->successful() || $response->status() === 409) {
            return self::SENT;
        }

        Log::warning('[LINE] 送信に失敗しました', [
            'path' => $path,
            'status' => $response->status(),
            'body' => $response->json() ?? $response->body(),
        ]);

        return self::FAILED;
    }

    private function request(?string $baseUrl = null): PendingRequest
    {
        return Http::baseUrl($baseUrl ?? config('line.api_base'))
            ->withToken((string) config('line.channel_access_token'))
            ->acceptJson()
            ->timeout(10);
    }

    private function ensure(Response $response, string $what): Response
    {
        if (! $response->successful()) {
            throw new RuntimeException("{$what}に失敗しました（HTTP {$response->status()}）: {$response->body()}");
        }

        return $response;
    }
}
