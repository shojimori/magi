#!/usr/bin/env bash
# 香里リンク専用SSH鍵の強制コマンド（authorized_keys の command= で指定）。
#
# 専用鍵ではこのゲートウェイ以外実行できない。受け付けるのは
#   kaori <verb> [--key value ...]
# の形だけで、verb は実行者用の一覧に限定する（stop/resume/cancel/
# approval-issue/approval-consume は運用者経路専用でここには無い）。
# 引数は許可文字だけに制限し、シェルを介さず直接 exec する。
# stdin はそのまま kaori-queue.php へ渡る（complete/fail 等のJSON）。
set -u

QUEUE_PHP=/usr/local/Auto/magi/PHP/app/kaori-queue.php

orig="${SSH_ORIGINAL_COMMAND:-}"
# 単語分割（グロブ展開は無効化する）
set -f
read -r -a parts <<< "$orig"
set +f

if [ "${#parts[@]}" -lt 2 ] || [ "${parts[0]}" != "kaori" ]; then
  echo '{"ok":false,"error_code":"bad_command","error":"command not allowed"}'
  exit 1
fi

verb="${parts[1]}"
case "$verb" in
  poll|claim|heartbeat|complete|fail|mark-unknown|resolve-unknown|reflect-retry|status|health-status|approval-verify|approval-consume) ;;
  *)
    echo '{"ok":false,"error_code":"forbidden_verb","error":"verb not allowed on this key"}'
    exit 1
    ;;
esac

# 残りの引数は --key と値の組だけを許可し、文字種を制限する
args=()
i=2
while [ "$i" -lt "${#parts[@]}" ]; do
  tok="${parts[$i]}"
  if [[ "$tok" =~ ^--[a-z][a-z-]*$ ]]; then
    args+=("$tok")
    i=$((i+1))
    if [ "$i" -ge "${#parts[@]}" ]; then
      echo '{"ok":false,"error_code":"bad_args","error":"missing value"}'
      exit 1
    fi
    val="${parts[$i]}"
    if [[ ! "$val" =~ ^[A-Za-z0-9._:/-]{1,500}$ ]]; then
      echo '{"ok":false,"error_code":"bad_args","error":"value not allowed"}'
      exit 1
    fi
    args+=("$val")
    i=$((i+1))
  else
    echo '{"ok":false,"error_code":"bad_args","error":"argument not allowed"}'
    exit 1
  fi
done

exec /usr/bin/sudo -n -u www-data /usr/bin/env KAORI_ACTOR=kaori-link /usr/bin/php "$QUEUE_PHP" "$verb" "${args[@]}"
