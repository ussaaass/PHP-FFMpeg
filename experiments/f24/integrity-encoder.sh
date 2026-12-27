#!/bin/sh
# Pass through tool identity, normalization and all unrelated stages.
if [ "$1" = -nostats ]; then
    for arg do
        case "$arg" in
            init_"$F24_TRUNCATE".mp4|init_*.mp4)
                if [ "$F24_TRUNCATE" = all ] || [ "$arg" = "init_$F24_TRUNCATE.mp4" ]; then
                    exec ffmpeg -t "${F24_LIMIT:-4}" "$@"
                fi
                ;;
        esac
    done
fi
exec ffmpeg "$@"
