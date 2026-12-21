#!/usr/bin/env bash
set -euo pipefail

# Opt-in: requires a local RustFS image, PHP AWS SDK and ~40 GiB free Docker storage.
[[ ${V2_LARGE:-} == 1 && $# == 2 && -f $1 && -f $2 ]] || {
  echo 'Usage: V2_LARGE=1 bash verify-rustfs.sh <composer-autoload.php> <stream.m4s-over-4-GiB>' >&2
  exit 2
}
export RUSTFS_ACCESS_KEY="$(openssl rand -hex 8)"
export RUSTFS_SECRET_KEY="$(openssl rand -hex 20)"
id=$(docker run --pull=never --rm -d -p 127.0.0.1::9000 -e RUSTFS_ACCESS_KEY -e RUSTFS_SECRET_KEY \
  -e RUSTFS_VOLUMES=/data -e RUSTFS_CONSOLE_ENABLE=false -v /data "${V2_RUSTFS_IMAGE:-rustfs/rustfs:1.0.4}")
trap 'docker rm -fv "$id" >/dev/null' EXIT
endpoint="http://$(docker port "$id" 9000/tcp)"
curl -fsS --retry 12 --retry-connrefused --retry-delay 1 "$endpoint/health" >/dev/null
php "$(dirname "$0")/verify-rustfs.php" "$1" "$2" "$endpoint"
