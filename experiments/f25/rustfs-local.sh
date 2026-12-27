#!/usr/bin/env bash
set -euo pipefail

# Run only after approval to create an isolated local instance and destroy its data.
[[ ${F25_ISOLATED_RUSTFS:-} == 1 && $# -ge 2 && $# -le 3 && -f $1 && -d $2 ]] || {
  echo 'Usage: F25_ISOLATED_RUSTFS=1 bash experiments/f25/rustfs-local.sh SDK_AUTOLOAD PRIVATE_PARENT [native-probe|native-perf|native-core|native|probe|large|fail-start|fail-mid]' >&2
  exit 2
}
mode=${3:-full}
case "$mode" in full|probe|large|fail-start|fail-mid|native-probe|native-perf|native-core|native) ;; *) exit 2 ;; esac
[[ -z ${DOCKER_HOST:-} && -z ${DOCKER_CONTEXT:-} ]]
context=${F25_DOCKER_CONTEXT:-$(docker context show)}
[[ $(docker context inspect --format '{{.Endpoints.docker.Host}}' -- "$context") == unix://* ]]
export DOCKER_CONTEXT="$context"
root=$(mktemp -d "$(cd "$2" && pwd -P)/f25-isolated-XXXXXX")
printf '%s\n' "$root"
umask 077
sdk=$(cd "$(dirname "$1")" && printf '%s/%s\n' "$(pwd -P)" "$(basename "$1")")
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
unset PYTHONOPTIMIZE
shasum -a 256 experiments/f25/*.{php,py,sh} > "$root/scripts.sha256"
image=sha256:ed9210d6411d77ffceb70d94b964a3cb7d225983368bc25bebe01e995293dcc2
F25_LIVE_PORT=19045
if [[ $mode == native* ]]; then
  image=rustfs/rustfs@sha256:502109e401e377cb4bfb3fd3e2980aebaadbe21fd9db859deb967030107e6af7
  F25_LIVE_PORT=${F25_NATIVE_PORT:-19046}
  [[ $F25_LIVE_PORT == 19046 || $F25_LIVE_PORT == 19047 ]]
fi
export F25_LIVE_PORT
docker image inspect "$image" --format '{{.Id}} {{.Os}}/{{.Architecture}}' > "$root/image"
port_free() { python3 -c 'import os,socket; s=socket.socket(); s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); s.bind(("127.0.0.1",int(os.environ["F25_LIVE_PORT"]))); s.listen(); s.close()'; }
port_free
RUSTFS_ACCESS_KEY=$(openssl rand -hex 12)
RUSTFS_SECRET_KEY=$(openssl rand -hex 24)
F25_LIVE_ID=$(openssl rand -hex 8)
F25_LIVE_CHECKPOINT_KEY=$(openssl rand -hex 32)
export RUSTFS_ACCESS_KEY RUSTFS_SECRET_KEY F25_LIVE_ID F25_LIVE_CHECKPOINT_KEY
container=
name=${root##*/}
cleanup() {
  local result=$? attempt
  trap - EXIT
  unset RUSTFS_ACCESS_KEY RUSTFS_SECRET_KEY F25_LIVE_CHECKPOINT_KEY
  if [[ -z $container ]]; then
    container=$(docker ps -aq --filter "name=^/${name}$" --filter "label=f25.run=${name}") || result=1
  fi
  if [[ -n $container ]]; then
    if [[ $(docker inspect --format '{{index .Config.Labels "f25.run"}}' "$container") != "$name" ]]; then exit 1; fi
    if [[ -z $volume ]]; then
      volume=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/data"}}{{.Name}}{{end}}{{end}}' "$container") || result=1
    fi
    if ! docker rm -fv "$container" > "$root/container-removed"; then result=1; fi
    local remaining
    remaining=$(docker ps -aq --filter "id=$container") || result=1
    if [[ -n $remaining ]]; then result=1; fi
    remaining=$(docker volume ls -q --filter "name=^${volume}$") || result=1
    if [[ -z $volume || -n $remaining ]]; then result=1; fi
    for ((attempt=0; attempt<30; attempt++)); do
      if port_free 2>/dev/null; then break; fi
      sleep 0.2
    done
    if ((attempt == 30)); then result=1; fi
  fi
  printf 'exit=%s\n' "$result" > "$root/cleanup.out"
  exit "$result"
}
volume=
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
entrypoint=()
if [[ $mode == fail-start ]]; then entrypoint=(--entrypoint /f25-intentionally-missing-entrypoint); fi
container=$(docker create --pull=never --name "$name" --label "f25.run=$name" ${entrypoint[@]+"${entrypoint[@]}"} \
  --memory 3g --cpus 4 --pids-limit 256 --log-driver none -p "127.0.0.1:$F25_LIVE_PORT:9000" \
  -e RUSTFS_ACCESS_KEY -e RUSTFS_SECRET_KEY -e RUSTFS_VOLUMES=/data -e RUSTFS_CONSOLE_ENABLE=false -v /data "$image")
volume=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/data"}}{{.Name}}{{end}}{{end}}' "$container")
[[ -n $volume ]]
docker start "$container" > "$root/container-started"
docker inspect --format '{{.Id}} {{.Image}} {{.State.Pid}} {{range .Mounts}}{{.Name}} {{.Destination}}{{end}} {{json .NetworkSettings.Ports}}' "$container" > "$root/container-scope"
curl --noproxy '*' -fsS --retry 12 --retry-all-errors --retry-delay 1 "http://127.0.0.1:$F25_LIVE_PORT/health/ready" > "$root/health"
docker exec "$container" rustfs --version > "$root/server-version.out"
docker exec "$container" df -k /data > "$root/volume-space.out"
if [[ $mode == native* ]]; then
  revision=$(awk '/^git commit/ {print $NF}' "$root/server-version.out")
  [[ $revision == 6fcef9a75995e4e97ac5c65b07c06ab853b0b8af ]]
  grep -qx 'rustfs 1.1.0' "$root/server-version.out"
  export F25_RUN_CONTAINER="$container"
  if [[ $mode == native || $mode == native-perf ]]; then
    awk 'END {exit !($4 >= 120*1024*1024)}' "$root/volume-space.out"
  fi
fi
php experiments/f25/rustfs-capabilities.php "$sdk" > "$root/capabilities.ndjson"
if [[ $mode == fail-mid ]]; then exit 42; fi
if [[ $mode == large ]]; then
  php experiments/f25/rustfs-inspect.php "$sdk" setup
  F25_MULTIPART_QUALIFICATION=strict_unsupported python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/large" large > "$root/large.ndjson"
  php experiments/f25/rustfs-inspect.php "$sdk" inventory > "$root/inventory-final.ndjson"
  exit 0
fi
php experiments/f25/rustfs-multipart.php "$sdk" > "$root/multipart.ndjson"
php experiments/f25/rustfs-races.php "$sdk" > "$root/races.ndjson"
php experiments/f25/rustfs-inspect.php "$sdk" setup
if [[ $mode == probe || $mode == native-probe ]]; then
  php experiments/f25/rustfs-inspect.php "$sdk" inventory > "$root/inventory-final.ndjson"
  exit 0
fi
F25_MULTIPART_QUALIFICATION=$(python3 -c 'import json,sys; rows=[json.loads(line) for line in open(sys.argv[1])]; print(next(row["classification"] for row in rows if row["case"]=="multipart-capability"))' "$root/multipart.ndjson")
export F25_MULTIPART_QUALIFICATION
if [[ $mode == native* ]]; then
  [[ $F25_MULTIPART_QUALIFICATION == strict_supported ]]
  python3 -c 'import sys,json; last=json.loads(list(open(sys.argv[1]))[-1]); assert last["counts"]["matchedChecksums"] == 24 and last["completeCases"] == 20' "$root/multipart.ndjson"
else
  [[ $F25_MULTIPART_QUALIFICATION == strict_unsupported ]]
fi
if [[ $mode != native-perf ]]; then
  python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/transfer" > "$root/transfer.ndjson"
  python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/ownership" ownership > "$root/ownership.ndjson"
  if [[ $mode == native* ]]; then
    python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/large" large > "$root/large.ndjson"
    docker exec "$container" du -sk /data > "$root/core-disk-kib.out"
  fi
fi
if [[ $mode != native-core ]]; then
  python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/perf" perf > "$root/perf.ndjson"
fi
if [[ $mode != native-perf ]]; then
  F25_ASSET_RUSTFS=1 python3 experiments/f25/asset-media.py "$sdk" "$root/media-live" > "$root/media-live.out"
  python3 experiments/f25/asset-audit.py "$root/media-live" > "$root/media-live-audit.out"
  php experiments/f25/rustfs-range.php "$sdk" "$root/transfer" > "$root/range-live.ndjson"
  git archive 21fbccf7 src/FFMpeg/Format/Hls/Workflow | tar -x -C "$root"
  git archive 3c841468 src/FFMpeg/Storage | tar -x -C "$root"
  python3 experiments/f25/legacy-media.py "$sdk" "$root/src/FFMpeg/Format/Hls/Workflow" \
    "$root/media-live/V1/input.mp4" "$root/legacy" "$root/src/FFMpeg/Storage" > "$root/legacy.out"
fi
php experiments/f25/rustfs-inspect.php "$sdk" inventory > "$root/inventory-final.ndjson"
docker exec "$container" du -sk /data > "$root/server-disk-kib.out"
