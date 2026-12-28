# demo-reservation-system

クラウドワークス応募用ポートフォリオの自主制作デモ。
**架空の理容室「BARBER KAKU」の予約・顧客管理システムであり、実案件の納品物ではない**
（画面・READMEに明記済み。外さないこと）。

## 何のデモか

コーパス最頻出の「予約・顧客管理系業務システム」案件（理容室・サロン・スタジオ等）に共通する機能構成:

- **顧客側**: メニュー選択 → 空き枠カレンダー → 情報入力 → 予約完了（確認メールはmail_logsに記録）
- **管理側**（要ログイン）: ダッシュボード / 予約一覧・ステータス変更 / 顧客カルテ（履歴+メモ）/ 送信メールログ / LINE会話
- **公式LINE「BARBER KAKU（デモ）」**（第1段階＝AIボット 2026-11、第2段階＝LINEからの予約とお知らせ 2026-12）: リッチメニュー、Claude Haiku＋tool use の応答、
  人への引き継ぎ、管理画面での会話ログ・有人切替・スタッフ返信、LIFFでの予約・確認・キャンセル、予約のお知らせ（Push）。
  仕様の正本は `C:/projects/develop/2026/20260802_クラウドワークス_AIアシスタント_ver2/output/portfolio-plan-line-2026-11-18.md`

## アーキテクチャの要点

- **空き枠計算は `app/Services/AvailabilityService.php` に集約**（営業10:00-19:00・月曜定休・30分刻み・1席）。
  営業条件を変える場合はここだけ触る
- **予約確定は `app/Services/ReservationBooker.php`、ステータスの変更は `ReservationStatusChanger.php`**。
  どちらも `ReservationLock` で1件ずつ処理し、その中で空きを再確認してダブルブッキングを防ぐ
  （トランザクションだけでは MySQL で同時の予約が重なる）。枠の空きを変える処理を足すときも、必ずこの鍵の中で行う。顧客は電話番号（正規化済み）で名寄せ
- **画面に出すエラーは `UserFacingException` で投げ、それだけを捕まえる**。`RuntimeException` を捕まえて `getMessage()` を出すと、
  DBエラー（`QueryException`）の SQL と個人情報まで画面に出る
- **確認メールは実送信せず mail_logs テーブルに記録**（デモの意図的な設計。
  実案件では Mailable + キューに置き換える、とREADMEで説明済み）。実送信機能を勝手に足さない
- **Node/npmビルドなし**。Blade + `public/css/app.css` の素のCSSで完結させている
  （VPSデプロイを単純に保つ意図）。Vite・Tailwind等を導入しない

### LINE ボット（`app/Services/Line/`）

- 入口は `LineWebhookController`（`POST /api/line/webhook`）: 署名検証 → `webhookEventId` で重複排除（`line_webhook_events`）
  → `ProcessLineEvent` ジョブへ。イベント処理の本体は `LineEventHandler`
- AI は `Ai/ShopAssistant` インターフェース。`ANTHROPIC_API_KEY` があれば `ClaudeShopAssistant`（公式PHP SDK・手動の tool use ループ）、
  なければ `MockShopAssistant`（キーワードで同じ道具を呼ぶ）。切り替えは `AppServiceProvider`
- 道具は `Ai/ShopTools` に集約（空き枠は `AvailabilityService` を呼ぶ）。**道具は読み取り専用のまま**にし、予約の確定・キャンセルを
  AI にさせない（誤予約防止。予約画面・電話へ案内する）。例外は有人切替（`handoff_to_staff`）だけ
- LINE API は公式SDKを使わず `LineMessagingClient`（Laravel HTTP クライアント）で直接呼ぶ。トークン未設定なら送信せずログのみ（dry_run）
- Claude SDK の通信は `Http::buildClient()`（Guzzle）を transporter に渡しているので、テストでは LINE も Claude も `Http::fake` で差し替える
- **ボットの応答は必ず Reply API**。Push（無料プランは月200通）を使うのはスタッフ返信と予約のお知らせだけで、`PushQuota` で上限前に止める。
  Push を使う機能を足すときは必ず `PushQuota::canPush()` を通す（余白まで使ってよいのは、届かないと困るお知らせだけ）
- **LIFF は入口（`/liff`）で1回だけ使う**: IDトークンをサーバーで検証（`LiffLogin`）→ `LineSession` でセッションに結びつけ、
  あとは普通の予約画面を使う。ほかの画面に LIFF SDK を足さない。`LINE_LIFF_ID` が空なら機能ごと出ない（`Liff::enabled()`）
- **予約の持ち主は `reservations.line_user_id` だけで判定する**。電話番号の名寄せ（`customer_id`）を使って、LINEの人に予約や連絡先を
  見せない（他人の電話番号を入れた人に、その人の情報が見えてしまう）。入力の初期値も `line_users.booking_profile`（本人が入れた値）から出す
- 予約のお知らせは `ReservationNotifier`（記録は `reservation_notices`）、文面は `ReservationMessage`。前日のお知らせは `line:remind`
- 「対応待ち」は `LineUser::latestTalk()`（お客様・AI・スタッフの発言だけ）で判定する。自動の案内・お知らせを足すときは、
  `sender=system` にするか `NOT_TALK_TYPES` に種類を足す（足さないと、スタッフ待ちの表示が消える）
- モデルは `claude-haiku-5-5`、effort は `medium`（`config/line.php`）。どちらかを変えたら、よくある質問・空き確認・答えられない質問の
  3種類を実APIで確かめる（モデルごとに答え方の癖が変わる。テストは `Http::fake` なので、答えの質は分からない）
- **道具の往復中は `system`・`tools`・前のメッセージを変えない**（thinking ブロックを送り返すとき、それより前が変わっていると
  APIエラーになりうる。現在日時も最初に1回だけ作る）
- AI 応答の回数制限は `AiUsageLimiter`（会話ログの sender=ai の件数で数える）
- 設定は `config/line.php`。キー類は `.env` だけに置く（リポジトリ・GitHub Secrets に入れない）
- 本番はキューワーカー常駐と cron（`schedule:run`。`line_webhook_events` を14日で削除）が前提。VPS では systemd の
  `demo-reservation-queue.service` と `/etc/cron.d/demo-reservation-system` で動かしている（リポジトリの外。公開では変わらない）
- `line:check` が、本番のキー・Webhook・リッチメニュー・AIのモデル・キューワーカーを公開のたびに確かめる（deploy.yml）。
  LINE の動作に必要な設定を増やしたら、ここにも確認を足す
- 同じ確認を `monitor.yml` が1日1回 GitHub から行い、異常なら Slack に知らせる（Secrets の `SLACK_WEBHOOK_URL`）。
  公開リポジトリなので実行ログはだれでも見られる。確認の出力に、キーや会話の内容を出さない
- 友だち追加のあいさつは `LineEventHandler::GREETING` が送る。LINE 側の「あいさつメッセージ」はオンにしない（二重に届く）
- 管理画面の見本の会話は `LineDemoSeeder`（デプロイのたびに流す。userId が `demo-` で始まる行だけを作り直し、
  実際の友だちには触らない。見本の相手には LINE では送れない）
- ローカル確認: `php artisan line:simulate "明日の午後空いてる？"`（署名つきWebhookを自分に送る・LINEには送らない）

## 制約

- デモ用管理アカウント: admin@example.com / demo-password（シーダーで作成・公開前提）
- サンプルデータはすべて架空。実在の人名・店舗を入れない
- 予約は30日先まで・過去/定休日/営業時間外は不可（AvailabilityServiceが単一の判定箇所）
- 公式LINEは「作らないもの」を守る: ステップ配信・絞り込み配信などの配信ツール、決済、複数店舗対応は作らない

## 開発

```bash
composer install
php artisan migrate --seed   # SQLite（database/database.sqlite）
php artisan serve            # http://localhost:8000
php artisan test             # Feature 78件（うちLINE 66件）
php artisan line:simulate "明日の午後空いてる？"   # LINEボットをキーなしで試す
```

## デプロイ

Xserver VPS + GitHub Actions（`.github/workflows/deploy.yml`）。
本番は MySQL（.env の DB_CONNECTION=mysql）。Secrets は VPS_HOST / VPS_USER / VPS_SSH_KEY / VPS_PATH。

依存ライブラリは Dependabot（`.github/dependabot.yml`）が週1回更新し、`pull-request.yml` がテスト成功後に自動でマージ →
`workflow_dispatch` で `deploy.yml` を起動する（`GITHUB_TOKEN` でのマージは push イベントを起こさないため）。

- 自動でマージしないもの（メジャー更新・`anthropic-ai/sdk`・composer 以外の変更）の判定は
  `.github/scripts/dependabot-review-reasons.php`。手で確かめたいパッケージは `MANUAL_PACKAGES` に足し、
  `dependabot.yml` の `exclude-patterns` にも足す（まとめPR全体が止まらないように）
- `anthropic-ai/sdk` のPRは、`ANTHROPIC_API_KEY` を入れた環境で `line:simulate` を試してからマージする
- 公開リポジトリなので、`pull-request.yml` を `pull_request_target` / `workflow_run` に変えない・Secrets を使わない
