#!/usr/bin/env bash
# HTTP 端到端冒烟：需要先启动 `php -S 127.0.0.1:8791 -t public public/index.php`
# 用法: bash tests/http_smoke.sh [BASE_URL]
set -euo pipefail
BASE="${1:-http://127.0.0.1:8791}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

jget() { php -r '$d=json_decode(file_get_contents($argv[1]),true); foreach(array_slice($argv,2) as $k){$d=$d[$k]??null;} echo $d===null?"":(is_scalar($d)?$d:json_encode($d,JSON_UNESCAPED_UNICODE));' "$1" "${@:2}"; }

echo "== 1. healthz =="
curl -sS "$BASE/healthz" | php -r 'echo json_decode(stream_get_contents(STDIN),true)["ok"]?"health OK\n":"health BAD\n";'

echo "== 2. 一次性抽签（examples/sample_request.json）=="
curl -sS -X POST "$BASE/api/draws" -H 'Content-Type: application/json' \
  --data-binary @"$ROOT/examples/sample_request.json" -o "$TMP/draw.json"
DID="$(jget "$TMP/draw.json" id)"
CK="$(jget "$TMP/draw.json" checksum)"
echo "draw id=$DID checksum=${CK:0:16}... assignment=$(jget "$TMP/draw.json" assignment | php -r 'echo count(json_decode(stream_get_contents(STDIN),true));')"
[ -n "$DID" ] && [ ${#CK} -eq 64 ]

echo "== 3. 查询记录 =="
curl -sS "$BASE/api/draws/$DID" -o "$TMP/get.json"
[ "$(jget "$TMP/get.json" id)" = "$DID" ] && echo "GET OK"

echo "== 4. replay 复现 =="
curl -sS -X POST "$BASE/api/draws/$DID/replay" -o "$TMP/replay.json"
cat "$TMP/replay.json" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["verified"]?"replay verified=true depth={$d["depthAchieved"]}\n":"replay FAILED\n"; exit($d["verified"]?0:1);'

echo "== 5. checksum 校验 =="
curl -sS -X POST "$BASE/api/draws/$DID/verify" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["checksumMatches"]?"verify OK\n":"verify BAD\n"; exit($d["checksumMatches"]?0:1);'

echo "== 6. 错误请求映射 400 =="
code=$(curl -sS -o "$TMP/bad.json" -w '%{http_code}' -X POST "$BASE/api/draws" -H 'Content-Type: application/json' \
  --data '{"eventName":"bad","config":{"drawSize":30},"players":[]}')
echo "status=$code error=$(jget "$TMP/bad.json" error)"
[ "$code" = "400" ]

echo "== 7. 仪式会话全流程 =="
curl -sS -X POST "$BASE/api/sessions" -H 'Content-Type: application/json' \
  --data-binary @"$ROOT/examples/session_request.json" -o "$TMP/sess.json"
SID="$(jget "$TMP/sess.json" id)"
echo "session id=$SID plan=$(jget "$TMP/sess.json" plan | php -r 'echo count(json_decode(stream_get_contents(STDIN),true));')"
guard=0
while :; do
  curl -sS "$BASE/api/sessions/$SID" -o "$TMP/sst.json"
  complete="$(jget "$TMP/sst.json" complete)"
  [ "$complete" = "1" ] && break
  curl -sS -X POST "$BASE/api/sessions/$SID/next" -o /dev/null
  guard=$((guard+1)); [ $guard -lt 20 ] || { echo "session loop stuck"; exit 1; }
done
echo "all stages drawn ($guard next calls)"
curl -sS -X POST "$BASE/api/sessions/$SID/finalize" -o "$TMP/final.json"
FID="$(jget "$TMP/final.json" id)"
MODE="$(jget "$TMP/final.json" mode)"
echo "final record=$FID mode=$MODE checksum=${CK:0:0}$(jget "$TMP/final.json" checksum | cut -c1-16)..."
[ "$MODE" = "staged" ] && [ ${#FID} -gt 0 ]
curl -sS -X POST "$BASE/api/draws/$FID/verify" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["checksumMatches"]?"session record verify OK\n":"session verify BAD\n"; exit($d["checksumMatches"]?0:1);'

echo "== 8. 会话回滚 + 末阶段重抽 =="
curl -sS -X POST "$BASE/api/sessions" -H 'Content-Type: application/json' \
  --data-binary @"$ROOT/examples/session_request.json" -o "$TMP/s2.json"
SID2="$(jget "$TMP/s2.json" id)"
curl -sS -X POST "$BASE/api/sessions/$SID2/next" -o /dev/null
curl -sS -X POST "$BASE/api/sessions/$SID2/next" -o "$TMP/redraw.json"
phase="$(jget "$TMP/redraw.json" stage phaseId)"
curl -sS -X POST "$BASE/api/sessions/$SID2/redraw-last" -o "$TMP/redraw2.json"
phase2="$(jget "$TMP/redraw2.json" stage phaseId)"
echo "before redraw stage=$phase after redraw stage=$phase2"
[ "$phase" = "seed-tier-2" ] && [ "$phase2" = "seed-tier-2" ]

echo
echo "ALL HTTP SMOKE CHECKS PASSED"
