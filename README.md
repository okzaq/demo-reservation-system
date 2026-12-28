# BARBER KAKU 予約・顧客管理システム（自主制作デモ）

> **本リポジトリは自主制作のポートフォリオです。** 架空の理容室「BARBER KAKU」を題材にしたデモであり、
> 実案件の納品物ではありません。実在の店舗・人物とは関係ありません。

理容室・サロン・スタジオ等の店舗を想定した、Web予約と顧客管理（カルテ）の一体型システムです。

**デモURL**: https://demo-reservation.okzaq.net
**管理画面デモアカウント**: `admin@example.com` / `demo-password`

## 機能

### 顧客側（予約フロー）

1. メニュー選択（施術内容・所要時間・料金）
2. 空き枠カレンダー — 営業時間10:00〜19:00・月曜定休・30分刻み。
   **メニューの所要時間ぶんの連続空きがある枠だけ**が選択可能になります
3. お客様情報の入力 → 予約完了（予約番号発行）
4. 予約確認メールの自動送信
   （デモでは実送信せず「送信メールログ」に記録し、管理画面から内容を確認できます）

### 管理側（要ログイン）

- **ダッシュボード**: 本日の予約・未確定件数・今週の予約・顧客数
- **予約一覧**: 日付・ステータスで絞り込み、ステータス変更（受付→確定→来店済/キャンセル）
- **顧客カルテ**: 検索（名前・カナ・電話番号）、来店履歴、施術メモの記録
- **送信メールログ**: 自動送信された確認メールの内容確認
- **LINE会話**: 公式LINEの会話ログ、AI応答／有人対応の切り替え、スタッフからの返信（下記）

### 公式LINE「BARBER KAKU（デモ）」— AIボットと、LINEからの予約

LINE Messaging API で、友だちからのメッセージに AI（Claude Haiku 5.5）が答えます。

- **リッチメニュー**: 予約する／予約の確認・キャンセル／メニュー・料金／AIに質問
- **AI応答（tool use）**: 「明日の午後空いてる？」に、予約画面と同じ空き枠計算（`AvailabilityService`）の実データで回答。
  使える道具は 空き枠検索・メニューと料金・店舗FAQ・本人の予約確認（LINEから取った予約、または予約番号＋電話番号下4桁）。
  **予約の確定はAIにさせず予約画面へ案内**（誤予約を防ぐ）。直近10件の会話を踏まえて答えます
- **人への引き継ぎ**: 「人と話したい」・クレーム・答えられない質問は、AIが有人対応モードに切り替え、
  管理画面に「対応待ち」として表示。スタッフが管理画面から返信できます
- **LINEからの予約（LIFF）**: Web予約の画面をLINEの中でそのまま開き、LINEの表示名（2回目からは前回の入力内容）を最初から入れておきます
- **予約の確認・キャンセル**: LINEから取った予約を一覧で確認し、前日までキャンセルできます。Webで取った予約も、
  予約番号と電話番号の下4桁で自分のLINEに登録できます
- **予約のお知らせ**: 受付・確定・お店からのキャンセルとその取り消し・前日（18時台〜20時台）にPushで通知。送った結果は管理画面の予約一覧に出ます
- **ブロック・ブロック解除**の状態管理、スタンプ・画像などテキスト以外への応答

公開デモの管理画面には、架空のお客様との見本の会話を入れてあります。
LINE に接続していない環境では、スタッフの返信は記録だけで送信されません。

#### 設計の要点（LINE）

- **署名検証**: `X-Line-Signature` をチャネルシークレットの HMAC-SHA256 で検証（`hash_equals` で比較）
- **冪等性**: `webhookEventId` を一意キーで記録し、LINEの再送・重複配信を二重に処理しない
- **非同期処理**: Webhook はすぐ 200 を返し、AI呼び出しなどはキュー（`ProcessLineEvent`）で処理
- **画面に内部の情報を出さない**: 画面に出すエラーは専用の例外（`UserFacingException`）だけ。データベースなどのエラーは汎用のエラー画面にして、ログに残す
- **LINEの本人確認**: 画面から届いた userId は信用せず、IDトークンを LINE に検証してもらってからセッションに結びつける
- **ほかの人の予約を見せない**: 予約の持ち主は「LINEから予約した人」で判定し、電話番号の名寄せは使わない
  （他人の電話番号を入れても、その人の予約・連絡先は見えず、キャンセルもできない）。
  なお公開デモでは管理画面も公開しているため、予約番号と電話番号は秘密の情報ではない
- **お知らせの二重送信防止**: お知らせは1件ずつ記録し、前日のお知らせは予約ごとに一意キーで1回だけ。失敗時は同じ `X-Line-Retry-Key` で送り直す。
  送る直前に予約と友だちの状態を確かめ直し、キャンセル済みの予約や当日になったお知らせは送らない
- **通数と費用の管理**: ボットの応答はすべて無料の Reply API。数に入る Push はスタッフ返信と予約のお知らせだけで、
  月の送信数（自前の記録とLINE側の集計の大きいほう）が上限近くになると止める。
  スタッフ返信も、お客様のメッセージ直後なら Reply で送って通数を節約。Push には `X-Line-Retry-Key` をつけ二重送信を防止
  残りが少なくなったら、受付のお知らせとスタッフ返信を先に止め、残りを確定・お店からのキャンセル・前日のお知らせに回す
- **悪用への備え**: LINEから同時に取れる予約は1人3件まで。予約のお知らせとスタッフ返信にも、1人・全体それぞれの1日の上限。AI応答は1人1日の回数上限＋全体の1日上限。店舗に関係ない依頼は断るよう指示。
  道具はすべて読み取り専用（有人切替を除く）。予約の照会は予約番号と電話番号下4桁の両方が必要
- **途中で切れた答えを送らない**: AIが最後まで書き終えなかったとき（長さの上限・応答の拒否）は、途中の文を送らず定型文で案内
- **キーなしで動く**: LINE・Anthropic のキーが未設定でも、署名つきのテスト用Webhook（`line:simulate`）で
  Webhook→AI応答（キーワードによるモック）→管理画面までローカルで確認できる

## 設計の要点

- **ダブルブッキング防止**: 予約・キャンセル・キャンセルの取り消しを `ReservationLock` で1件ずつ処理し、その中で空き枠を再確認
  （画面表示後に他の予約が入ったケースや、同じ枠への同時の予約をエラーに。MySQL 8 と MariaDB で同時実行を確認済み）
- **顧客の名寄せ**: 電話番号を正規化（全角・ハイフン揺れを吸収）して既存顧客と自動で紐付け。
  リピーターの履歴がカルテに蓄積されます
- **空き枠ロジックの集約**: 営業時間・定休日・枠計算は `AvailabilityService` に集約し、
  店舗ごとの営業条件の変更が1箇所で済む構造
- **ビルド工程なし**: Blade + 素のCSSのみで、Node/npm不要。
  レンタルサーバー/VPSへのデプロイがシンプル

## 技術構成

- PHP 8.4 / Laravel 13 / MySQL または MariaDB（ローカル開発はSQLite）
- Blade テンプレート + 素のCSS（フロントエンドのビルド工程なし）
- GitHub Actions による Xserver VPS への自動デプロイ（テスト通過後にrsync + migrate）
- LINE Messaging API（公式SDKは使わず Laravel の HTTP クライアントで直接呼び出し）、LIFF
- Claude API（Anthropic 公式 PHP SDK・tool use）
- Feature テスト78件（予約の競合・定休日・名寄せ・管理操作・認可、LINEの署名検証・再送・AI応答・回数制限・Push上限・本人確認・LINEからの予約とキャンセル・お知らせ など）

## ローカルで動かす

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
# → http://localhost:8000 （管理画面: /admin/login）
```

テスト:

```bash
php artisan test
```

### 公式LINEボットをローカルで試す（キー不要）

```bash
php artisan line:simulate --follow                  # 友だち追加
php artisan line:simulate "明日の午後空いてる？"      # AI応答（キー未設定時はモック）
php artisan line:simulate --postback=menu           # リッチメニュー「メニュー・料金」
php artisan line:simulate "スタッフと話したい"        # 有人対応への引き継ぎ
# → 管理画面 /admin/line で会話・対応待ち・返信を確認
```

LINEからの予約は、`LINE_LIFF_ID` が未設定なら `/liff` を開くと、架空の友だち「デモ 太郎」として試せます（ローカル環境だけ）。
前日のお知らせの対象は `php artisan line:remind --dry-run` で確かめられます。

LINE には送信せず、送信内容はログ（`storage/logs`）と会話ログに「未送信（LINE未接続）」として残ります。

### 公式LINEと接続する（`.env`）

| 項目 | 内容 |
|---|---|
| `LINE_CHANNEL_SECRET` | Messaging API チャネルのチャネルシークレット（署名検証に使用） |
| `LINE_CHANNEL_ACCESS_TOKEN` | チャネルアクセストークン（長期） |
| `LINE_ADD_FRIEND_URL` | 友だち追加URL（予約画面・管理画面に表示。任意） |
| `LINE_LIFF_ID` | LINEの中で予約画面を開くための LIFF ID（未設定なら、LINEからの予約・キャンセルの機能は出ない） |
| `LINE_BOOKING_URL` | `LINE_LIFF_ID` が無いときの、リッチメニュー「予約する」の遷移先（既定は `APP_URL`） |
| `LINE_PUSH_MONTHLY_LIMIT` / `LINE_PUSH_SAFETY_MARGIN` | Push の月間上限（無料プランは200）と、止めるまでの余白（既定10） |
| `ANTHROPIC_API_KEY` | Claude API キー（未設定ならモック応答） |
| `LINE_AI_DAILY_LIMIT_PER_USER` / `LINE_AI_DAILY_LIMIT_TOTAL` | AI応答の1人1日・全体1日の上限（既定20／300） |

- AIのモデル・`effort`・回答の上限は `config/line.php` で決めます（`.env` では変えられません。`main` へのpushで本番も切り替わります）
- Webhook URL: `https://<ドメイン>/api/line/webhook`
- LIFF: LINE Developers コンソールで、Messaging API と**同じプロバイダー**に「LINEミニアプリ」チャネルを作り、
  エンドポイントURLを `https://<ドメイン>/liff`、Scope を `openid` と `profile` にする。本番用の LIFF ID を `.env` に入れる
  （プロバイダーが違うと userId が別の値になり、友だちと結びつかない）
- リッチメニューの登録: `php artisan line:richmenu`（`LINE_LIFF_ID` を変えたときも登録し直す。画像は `resources/line/richmenu.png`。`--dry-run` で内容確認）
- 本番ではキューワーカー（`php artisan queue:work`）の常駐と、cron で `php artisan schedule:run` が必要
- つながっているかの確認: `php artisan line:check`（キー・Webhook・リッチメニューの行き先・お知らせの形・AIのモデル・キューワーカー。友だちには何も送らず、費用もかからない）

## デプロイ（Xserver VPS）

`main` ブランチへのpushで GitHub Actions が起動し、テスト通過後にVPSへ rsync + `php artisan migrate` を実行します
（[.github/workflows/deploy.yml](.github/workflows/deploy.yml)）。
必要なSecrets: `VPS_HOST` / `VPS_USER` / `VPS_SSH_KEY` / `VPS_PATH`

公開の最後に、本番の予約画面・管理画面のログイン・LINEの受け口が動いているかを自動で確かめ、異常があれば失敗として知らせます
（[.github/scripts/smoke-test.sh](.github/scripts/smoke-test.sh)。見るだけで、予約の作成やLINEへの送信はしません。前の版へは自動で戻しません）。
続けて `php artisan line:check` を本番で実行し、サイトは開くのに公式LINEだけ返事をしない、という状態も見つけます。

同じ確認を GitHub Actions から1日1回（9:17ごろ）も行い、異常があれば Slack に知らせます
（[.github/workflows/monitor.yml](.github/workflows/monitor.yml)。VPS の外から確かめるので、サーバーごと止まっても気づけます）。
通知先は Secrets の `SLACK_WEBHOOK_URL`（Slack の Incoming Webhook）です。

### 依存ライブラリの自動更新

Dependabot が週1回、更新をなるべく1つのPRにまとめて作ります。パッチ・マイナー更新だけなら、テスト成功後に自動でマージし、
本番への公開まで進みます（[.github/workflows/pull-request.yml](.github/workflows/pull-request.yml)）。

- **人の確認に残すもの**: メジャー更新（間接依存を含む）、`anthropic-ai/sdk`、ワークフローの変更。PRへのコメントで知らせます
- **判定は `composer.lock` の実際の差分で行う**: 親パッケージにつられた間接依存のメジャー更新も見逃しません
- **原則、公開から7日たった版だけを取り込む**: 出たばかりの版に不具合や不正なコードが見つかることに備えた、一般的な予防策です。脆弱性の修正は待たずにPRになります。ほかのライブラリにつられて上がるものには、この待ち時間は効きません
- **Secrets は増やさない**: `GITHUB_TOKEN` でのマージは push イベントを起こさないため、例外的に許されている
  `workflow_dispatch` で公開を起動。外部からのPRでは、テストだけが読み取り権限で動きます

## 制作

OKZAQ — Webアプリケーション開発 / AIを活用した業務自動化
Laravel + Stripe によるサブスクリプションサービス、医療機関向け予約システム等の開発実績あり。

## ライセンス

MIT
