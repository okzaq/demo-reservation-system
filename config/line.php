<?php

/*
| 公式LINE（Messaging API）と AI 応答の設定。
| シークレット・トークン・APIキーは .env にだけ置き、リポジトリには入れない。
| いずれも未設定でもローカルで動く（LINE送信はログのみ・AIはモック応答）。
*/

return [

    // Messaging API チャネル（LINE Developers コンソールの値）
    'channel_secret' => env('LINE_CHANNEL_SECRET'),
    'channel_access_token' => env('LINE_CHANNEL_ACCESS_TOKEN'),

    'api_base' => env('LINE_API_BASE', 'https://api.line.me'),
    'data_api_base' => env('LINE_DATA_API_BASE', 'https://api-data.line.me'),

    // 友だち追加用のURL（例: https://lin.ee/xxxx）。管理画面・READMEの案内に使う
    'add_friend_url' => env('LINE_ADD_FRIEND_URL'),

    // LIFF（LINEの中で予約画面を開く）。LIFF ID が未設定なら、LINEからの予約・キャンセルの機能は出さない
    'liff' => [
        'id' => env('LINE_LIFF_ID'),
        // IDトークンの検証に使うチャネルID。空なら LIFF ID の前半（ハイフンの前）を使う
        'channel_id' => env('LINE_LIFF_CHANNEL_ID'),
        'base_url' => 'https://liff.line.me',
    ],

    // LINEから同時に取れる予約の件数（公開デモの枠と通数を、1人で使い切らないようにする）
    'max_upcoming_reservations' => 3,

    // リッチメニュー「予約する」から開くURL（LIFF ID があれば、そちらを使う）
    'booking_url' => env('LINE_BOOKING_URL', env('APP_URL', 'http://localhost:8000')),

    // Push（無料枠の通数に数える送信）の上限。無料プランは月200通
    'push' => [
        'monthly_limit' => (int) env('LINE_PUSH_MONTHLY_LIMIT', 200),
        // スタッフ返信と受付のお知らせは、この通数を残して止める（確定・キャンセル・前日のお知らせのための余白）
        'safety_margin' => (int) env('LINE_PUSH_SAFETY_MARGIN', 10),
        // スタッフ返信で1日に使える通数
        'staff_daily_limit' => 20,
        // 予約のお知らせで1日に使える通数（前日のお知らせを除く。全体・1人あたり）
        'notice_daily_limit' => 20,
        'notice_daily_limit_per_user' => 5,
    ],

    'ai' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        // モデルや effort を変えたら、答え方の癖も変わる。よくある質問・空き確認・答えられない質問を実APIで確かめること
        // モデル・effort・上限は組で決まるので .env では変えられない（サーバーに古い値が残っていても、公開すれば切り替わる）
        'model' => 'claude-haiku-5-5',
        // AIがどれだけ考えてから答えるか（low / medium / high / xhigh / max）
        'effort' => 'medium',
        // 1回の応答の上限。考える分も含むので、答えの長さより大きく取る（超えると定型文になる）
        'max_tokens' => 4096,
        // 1人1日あたりのAI応答回数・全体の1日あたりの回数
        'daily_limit_per_user' => (int) env('LINE_AI_DAILY_LIMIT_PER_USER', 20),
        'daily_limit_total' => (int) env('LINE_AI_DAILY_LIMIT_TOTAL', 300),
        // AIに渡す直近の会話の件数
        'history_messages' => 10,
        // tool use の往復の上限（無限ループ・費用の暴走を防ぐ）
        'max_tool_rounds' => 4,
    ],

];
