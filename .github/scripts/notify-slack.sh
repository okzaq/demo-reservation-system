#!/usr/bin/env bash
# 本番の異常を Slack に知らせる（deploy.yml / monitor.yml から呼ぶ）
#   SLACK_WEBHOOK_URL=... bash .github/scripts/notify-slack.sh <見出し> [確認の出力を保存したファイル...]
#
# 送るのは見出し・NG の行・実行ログへのリンクだけ。SLACK_WEBHOOK_URL が未設定なら、送らずに警告を残す
set -uo pipefail

title="${1:?使い方: notify-slack.sh <見出し> [ファイル...]}"
shift

if [[ -z "${SLACK_WEBHOOK_URL:-}" ]]; then
  echo '::warning::SLACK_WEBHOOK_URL が未設定のため、Slack には知らせていません'
  exit 0
fi

details=''
for file in "$@"; do
  if [[ -f "$file" ]]; then
    details+=$(grep -E '^(::error::|NG )' "$file" | sed -E 's/^(::error::|NG +)/• /')$'\n'
  fi
done

run_url="${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY:-}/actions/runs/${GITHUB_RUN_ID:-}"
# Slack の記法で特別な意味を持つ文字（& < >）は置き換える。長すぎるときは先頭だけ送る
payload=$(jq -n --arg title "$title" --arg details "$details" --arg url "$run_url" '
  def esc: gsub("&"; "&amp;") | gsub("<"; "&lt;") | gsub(">"; "&gt;");
  {text: ([$title | esc, ($details | gsub("^\\s+|\\s+$"; "") | .[0:2000] | esc), "<\($url)|実行ログを見る>"]
          | map(select(. != "")) | join("\n"))}')

# 失敗したときに URL（秘密の値）がログに出ないよう、curl のエラー文は出さない
if curl -fs -m 15 --retry 3 --retry-delay 3 -o /dev/null \
  -X POST -H 'Content-Type: application/json' --data "$payload" "$SLACK_WEBHOOK_URL" 2>/dev/null; then
  echo 'Slack に知らせました'
else
  echo '::error::Slack に知らせられませんでした（SLACK_WEBHOOK_URL が有効か確認）'
  exit 1
fi
