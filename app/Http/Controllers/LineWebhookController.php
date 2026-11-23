<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessLineEvent;
use App\Models\LineWebhookEvent;
use App\Services\Line\LineSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * LINE の Webhook の受け口。
 * 1) 署名を検証 2) webhookEventId で二重処理を防ぎ 3) 処理はキューに渡してすぐ 200 を返す。
 * （応答が遅いと LINE 側でタイムアウト・再送になるため、AI の呼び出しはここでは行わない）
 */
class LineWebhookController extends Controller
{
    public function __invoke(Request $request)
    {
        $body = $request->getContent();

        if (! LineSignature::verify($body, $request->header('X-Line-Signature'), config('line.channel_secret'))) {
            Log::warning('[LINE] 署名が一致しない Webhook を拒否しました', ['ip' => $request->ip()]);

            return response()->json(['message' => 'invalid signature'], 401);
        }

        foreach ((array) $request->json('events', []) as $event) {
            if (! is_array($event)) {
                continue;
            }
            $id = $event['webhookEventId'] ?? null;
            if ($id) {
                // 一意キーで記録できたときだけ処理する（再送・重複配信は捨てる）
                $record = LineWebhookEvent::createOrFirst(['webhook_event_id' => $id], [
                    'event_type' => (string) ($event['type'] ?? ''),
                    'is_redelivery' => (bool) ($event['deliveryContext']['isRedelivery'] ?? false),
                ]);
                if (! $record->wasRecentlyCreated) {
                    continue;
                }
            }

            ProcessLineEvent::dispatch($event);
        }

        // 「検証」ボタン（events が空）にも 200 を返す
        return response()->json([]);
    }
}
