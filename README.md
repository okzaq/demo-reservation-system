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

## 設計の要点

- **ダブルブッキング防止**: 予約確定はトランザクション内で空き枠を再確認
  （画面表示後に他の予約が入ったケースを検知してエラーに）
- **顧客の名寄せ**: 電話番号を正規化（全角・ハイフン揺れを吸収）して既存顧客と自動で紐付け。
  リピーターの履歴がカルテに蓄積されます
- **空き枠ロジックの集約**: 営業時間・定休日・枠計算は `AvailabilityService` に集約し、
  店舗ごとの営業条件の変更が1箇所で済む構造
- **ビルド工程なし**: Blade + 素のCSSのみで、Node/npm不要。
  レンタルサーバー/VPSへのデプロイがシンプル

## 技術構成

- PHP 8.4 / Laravel 13 / MySQL（ローカル開発はSQLite）
- Blade テンプレート + 素のCSS（フロントエンドのビルド工程なし）
- GitHub Actions による Xserver VPS への自動デプロイ（テスト通過後にrsync + migrate）
- Feature テスト12件（予約の競合・定休日・名寄せ・管理操作・認可）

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

## デプロイ（Xserver VPS）

`main` ブランチへのpushで GitHub Actions が起動し、テスト通過後にVPSへ rsync + `php artisan migrate` を実行します
（[.github/workflows/deploy.yml](.github/workflows/deploy.yml)）。
必要なSecrets: `VPS_HOST` / `VPS_USER` / `VPS_SSH_KEY` / `VPS_PATH`

## 制作

OKZAQ — Webアプリケーション開発 / AIを活用した業務自動化
Laravel + Stripe によるサブスクリプションサービス、医療機関向け予約システム等の開発実績あり。

## ライセンス

MIT
