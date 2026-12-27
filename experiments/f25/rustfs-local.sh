#!/usr/bin/env bash
set -euo pipefail

# Run only after approval to create an isolated local instance and destroy its data.
[[ ${F25_ISOLATED_RUSTFS:-} == 1 && $# == 2 && -f $1 && -d $2 ]] || {
  echo 'Usage: F25_ISOLATED_RUSTFS=1 bash experiments/f25/rustfs-local.sh SDK_AUTOLOAD PRIVATE_PARENT' >&2
  exit 2
}
[[ -z ${DOCKER_HOST:-} && -z ${DOCKER_CONTEXT:-} && $(docker context inspect --format '{{.Endpoints.docker.Host}}') == unix://* ]]
root=$(mktemp -d "$2/f25-round3-XXXXXX")
printf '%s\n' "$root"
umask 077
sdk=$1
image=sha256:ed9210d6411d77ffceb70d94b964a3cb7d225983368bc25bebe01e995293dcc2
docker image inspect "$image" --format '{{.Id}} {{.Os}}/{{.Architecture}}' > "$root/image"
python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",19045)); s.close()'
RUSTFS_ACCESS_KEY=$(openssl rand -hex 12)
RUSTFS_SECRET_KEY=$(openssl rand -hex 24)
F25_LIVE_ID=$(openssl rand -hex 8)
F25_LIVE_CHECKPOINT_KEY=$(openssl rand -hex 32)
export RUSTFS_ACCESS_KEY RUSTFS_SECRET_KEY F25_LIVE_ID F25_LIVE_CHECKPOINT_KEY
container=
cleanup() {
  local result=$?
  trap - EXIT
  if [[ -n $container ]]; then
    if ! docker rm -fv "$container" > "$root/container-removed"; then result=1; fi
    if docker container inspect --format '{{.Id}}' "$container" >/dev/null 2>&1; then result=1; fi
    if [[ -n $volume ]] && docker volume inspect --format '{{.Name}}' "$volume" >/dev/null 2>&1; then result=1; fi
    if lsof -nP -iTCP:19045 -sTCP:LISTEN > "$root/listeners-after"; then result=1; fi
  fi
  exit "$result"
}
volume=
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
container=$(docker run --pull=never --rm -d --name "${root##*/}" --label "f25.run=${root##*/}" \
  --memory 3g --cpus 4 --pids-limit 256 --log-driver none -p 127.0.0.1:19045:9000 \
  -e RUSTFS_ACCESS_KEY -e RUSTFS_SECRET_KEY -e RUSTFS_VOLUMES=/data -e RUSTFS_CONSOLE_ENABLE=false -v /data "$image")
volume=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/data"}}{{.Name}}{{end}}{{end}}' "$container")
docker inspect --format '{{.Id}} {{.Image}} {{.State.Pid}} {{range .Mounts}}{{.Name}} {{.Destination}}{{end}} {{json .NetworkSettings.Ports}}' "$container" > "$root/container-scope"
curl --noproxy '*' -fsS --retry 12 --retry-all-errors --retry-delay 1 http://127.0.0.1:19045/health/ready > "$root/health"
docker exec "$container" rustfs --version > "$root/server-version.out"
php experiments/f25/rustfs-capabilities.php "$sdk" > "$root/capabilities.ndjson"
php experiments/f25/rustfs-races.php "$sdk" > "$root/races.ndjson"
php experiments/f25/rustfs-inspect.php "$sdk" setup
python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/transfer" > "$root/transfer.ndjson"
python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/ownership" ownership > "$root/ownership.ndjson"
python3 experiments/f25/rustfs-transfer.py "$sdk" "$root/perf" perf > "$root/perf.ndjson"
F25_ASSET_RUSTFS=1 python3 experiments/f25/asset-media.py "$sdk" "$root/media-live" > "$root/media-live.out"
python3 experiments/f25/asset-audit.py "$root/media-live" > "$root/media-live-audit.out"
php experiments/f25/rustfs-range.php "$sdk" "$root/transfer" > "$root/range-live.ndjson"
php experiments/f25/rustfs-inspect.php "$sdk" inventory > "$root/inventory-final.ndjson"
docker exec "$container" du -sk /data > "$root/server-disk-kib.out"
