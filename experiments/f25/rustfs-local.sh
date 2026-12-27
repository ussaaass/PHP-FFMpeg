#!/usr/bin/env bash
set -euo pipefail

# Run only after approval to create an isolated local instance and destroy its data.
[[ ${F25_ISOLATED_RUSTFS:-} == 1 && $# -ge 2 && $# -le 3 && -f $1 && -d $2 ]] || {
  echo 'Usage: F25_ISOLATED_RUSTFS=1 bash experiments/f25/rustfs-local.sh SDK_AUTOLOAD PRIVATE_PARENT [probe|large|fail-start|fail-mid]' >&2
  exit 2
}
mode=${3:-full}
case "$mode" in full|probe|large|fail-start|fail-mid) ;; *) exit 2 ;; esac
[[ -z ${DOCKER_HOST:-} && -z ${DOCKER_CONTEXT:-} && $(docker context inspect --format '{{.Endpoints.docker.Host}}') == unix://* ]]
root=$(mktemp -d "$(cd "$2" && pwd -P)/f25-isolated-XXXXXX")
printf '%s\n' "$root"
umask 077
sdk=$(cd "$(dirname "$1")" && printf '%s/%s\n' "$(pwd -P)" "$(basename "$1")")
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
unset PYTHONOPTIMIZE
image=sha256:ed9210d6411d77ffceb70d94b964a3cb7d225983368bc25bebe01e995293dcc2
docker image inspect "$image" --format '{{.Id}} {{.Os}}/{{.Architecture}}' > "$root/image"
port_free() { python3 -c 'import socket; s=socket.socket(); s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); s.bind(("127.0.0.1",19045)); s.listen(); s.close()'; }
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
  --memory 3g --cpus 4 --pids-limit 256 --log-driver none -p 127.0.0.1:19045:9000 \
  -e RUSTFS_ACCESS_KEY -e RUSTFS_SECRET_KEY -e RUSTFS_VOLUMES=/data -e RUSTFS_CONSOLE_ENABLE=false -v /data "$image")
volume=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/data"}}{{.Name}}{{end}}{{end}}' "$container")
[[ -n $volume ]]
docker start "$container" > "$root/container-started"
docker inspect --format '{{.Id}} {{.Image}} {{.State.Pid}} {{range .Mounts}}{{.Name}} {{.Destination}}{{end}} {{json .NetworkSettings.Ports}}' "$container" > "$root/container-scope"
curl --noproxy '*' -fsS --retry 12 --retry-all-errors --retry-delay 1 http://127.0.0.1:19045/health/ready > "$root/health"
docker exec "$container" rustfs --version > "$root/server-version.out"
php experiments/f25/rustfs-capabilities.php "$sdk" > "$root/capabilities.ndjson"
if [[ $mode == fail-mid ]]; then exit 42; fi
if [[ $mode == large ]]; then
  php experiments/f25/rustfs-inspect.php "$sdk" setup
  python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/large" large > "$root/large.ndjson"
  php experiments/f25/rustfs-inspect.php "$sdk" inventory > "$root/inventory-final.ndjson"
  exit 0
fi
php experiments/f25/rustfs-multipart.php "$sdk" > "$root/multipart.ndjson"
php experiments/f25/rustfs-races.php "$sdk" > "$root/races.ndjson"
php experiments/f25/rustfs-inspect.php "$sdk" setup
if [[ $mode == probe ]]; then
  php experiments/f25/rustfs-inspect.php "$sdk" inventory > "$root/inventory-final.ndjson"
  exit 0
fi
python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/transfer" > "$root/transfer.ndjson"
python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/ownership" ownership > "$root/ownership.ndjson"
python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/perf" perf > "$root/perf.ndjson"
F25_ASSET_RUSTFS=1 python3 experiments/f25/asset-media.py "$sdk" "$root/media-live" > "$root/media-live.out"
python3 experiments/f25/asset-audit.py "$root/media-live" > "$root/media-live-audit.out"
php experiments/f25/rustfs-range.php "$sdk" "$root/transfer" > "$root/range-live.ndjson"
git archive 21fbccf7 src/FFMpeg/Format/Hls/Workflow | tar -x -C "$root"
git archive 3c841468 src/FFMpeg/Storage | tar -x -C "$root"
python3 experiments/f25/legacy-media.py "$sdk" "$root/src/FFMpeg/Format/Hls/Workflow" \
  "$root/media-live/V1/input.mp4" "$root/legacy" "$root/src/FFMpeg/Storage" > "$root/legacy.out"
php experiments/f25/rustfs-inspect.php "$sdk" inventory > "$root/inventory-final.ndjson"
docker exec "$container" du -sk /data > "$root/server-disk-kib.out"
