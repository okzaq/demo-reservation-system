# demo-reservation-system

クラウドワークス応募用ポートフォリオの自主制作デモ。
**架空の理容室「BARBER KAKU」の予約・顧客管理システムであり、実案件の納品物ではない**
（画面・READMEに明記済み。外さないこと）。

## 何のデモか

コーパス最頻出の「予約・顧客管理系業務システム」案件（理容室・サロン・スタジオ等）に共通する機能構成:

- **顧客側**: メニュー選択 → 空き枠カレンダー → 情報入力 → 予約完了（確認メールはmail_logsに記録）
- **管理側**（要ログイン）: ダッシュボード / 予約一覧・ステータス変更 / 顧客カルテ（履歴+メモ）/ 送信メールログ

## アーキテクチャの要点

- **空き枠計算は `app/Services/AvailabilityService.php` に集約**（営業10:00-19:00・月曜定休・30分刻み・1席）。
  営業条件を変える場合はここだけ触る
- **予約確定は `app/Services/ReservationBooker.php`**。トランザクション内で空きを再確認して
  ダブルブッキングを防ぐ。顧客は電話番号（正規化済み）で名寄せ
- **確認メールは実送信せず mail_logs テーブルに記録**（デモの意図的な設計。
  実案件では Mailable + キューに置き換える、とREADMEで説明済み）。実送信機能を勝手に足さない
- **Node/npmビルドなし**。Blade + `public/css/app.css` の素のCSSで完結させている
  （VPSデプロイを単純に保つ意図）。Vite・Tailwind等を導入しない

## 制約

- デモ用管理アカウント: admin@example.com / demo-password（シーダーで作成・公開前提）
- サンプルデータはすべて架空。実在の人名・店舗を入れない
- 予約は30日先まで・過去/定休日/営業時間外は不可（AvailabilityServiceが単一の判定箇所）

## 開発

```bash
composer install
php artisan migrate --seed   # SQLite（database/database.sqlite）
php artisan serve            # http://localhost:8000
php artisan test             # Feature 12件
```

## デプロイ

Xserver VPS + GitHub Actions（`.github/workflows/deploy.yml`）。
本番は MySQL（.env の DB_CONNECTION=mysql）。Secrets は VPS_HOST / VPS_USER / VPS_SSH_KEY / VPS_PATH。
