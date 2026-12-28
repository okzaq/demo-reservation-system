#!/usr/bin/env bash
# 公開後の本番サイトが正常に開くかを確かめる（deploy.yml の最後に実行。手元でも動かせる）
#   bash .github/scripts/smoke-test.sh https://demo-reservation.okzaq.net
#
# 見るだけで、予約の作成・ログイン・LINEへの送信はしない。
# HTTPの状態だけでなく画面の文言も見る（中身の違うページが 200 で返っても気づけるように）
set -uo pipefail

base="${1:?使い方: smoke-test.sh <サイトのURL>}"
base="${base%/}"
failed=0
body=''

ok() { echo "OK   $1"; }
ng() { echo "::error::$1"; failed=1; }

# check <名前> <パス> <画面にあるはずの文言>
# 公開直後の一時的なエラーで失敗にしないよう、少し待って4回まで試し直す
check() {
  if ! body=$(curl -fsS -m 15 --retry 4 --retry-delay 3 --retry-all-errors "$base$2"); then
    ng "$1 が開けません（$2）"
  elif [[ "$body" != *"$3"* ]]; then
    ng "$1 に「$3」がありません（$2）"
  else
    ok "$1"
    return 0
  fi
  return 1
}

# メニュー → 空き枠 → 入力画面と、お客様と同じ順にたどる（DBと空き枠の計算も通る）
if check 'トップ（メニュー選択）' '/' 'BARBER KAKU'; then
  if [[ "$body" =~ /booking/[0-9]+/slots ]]; then
    if check '空き枠の選択' "${BASH_REMATCH[0]}" '空き枠の選択'; then
      if [[ "$body" =~ /booking/[0-9]+/form\?[^\"]+ ]]; then
        amp='&' # 置き換え後の & は、bash 5.2 以降では特別な意味になるので変数で渡す
        form="${BASH_REMATCH[0]//&amp;/"$amp"}"
        check '予約の入力画面' "$form" 'お客様情報の入力'
      else
        echo '--   予約の入力画面: この1週間に空き枠が無いので飛ばす'
      fi
    fi
  else
    ng 'トップに予約できるメニューがありません'
  fi
fi

check 'LINEの中で開く画面（LIFFの入口）' '/liff' 'LINEを使わずに予約する'
check '管理画面のログイン' '/admin/login' 'type="password"'

# 署名の無いWebhookを 401 で断れば、LINEの受け口は動いている
status=$(curl -sS -m 15 --retry 4 --retry-delay 3 --retry-connrefused -o /dev/null -w '%{http_code}' \
  -X POST -H 'Content-Type: application/json' -d '{"events":[]}' "$base/api/line/webhook")
if [[ "$status" == 401 ]]; then ok 'LINEの受け口（署名の確認）'; else ng "LINEの受け口が 401 ではなく $status を返しました"; fi

exit "$failed"
