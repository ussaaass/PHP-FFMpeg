#!/bin/bash
# Pass through tool identity, normalization and all unrelated stages.
if [ "$1" = -nostats ]; then
    for arg do
        case "$arg" in
            init_*.mp4)
                if [ -n "$F24_ENCODER_TRACE" ]; then
                    printf '%s %s\n' "$$" "$arg" >> "$F24_ENCODER_TRACE"
                fi
                if [ "$F24_TRUNCATE" = all ] || [ "$arg" = "init_$F24_TRUNCATE.mp4" ]; then
                    limit=${F24_LIMIT:-4}
                    case "$F24_FAULT" in
                        audio) exec ffmpeg "${@:1:$(($#-1))}" -af "atrim=duration=$limit" "${@: -1}" ;;
                        no-audio)
                            args=()
                            while [ "$#" -gt 0 ]; do
                                case "$1" in
                                    -map) if [ "$2" != 0:a:0 ]; then args+=("$1" "$2"); fi; shift 2 ;;
                                    -c:a:0|-b:a:0) shift 2 ;;
                                    -var_stream_map) args+=("$1" "${2/,a:0/}"); shift 2 ;;
                                    *) args+=("$1"); shift ;;
                                esac
                            done
                            exec ffmpeg "${args[@]}"
                            ;;
                        audio-offset) exec ffmpeg "${@:1:$(($#-1))}" -af 'asetpts=PTS+0.5/TB' "${@: -1}" ;;
                        audio-gap) exec ffmpeg "${@:1:$(($#-1))}" -af 'aselect=not(between(t\,1\,1.5))' "${@: -1}" ;;
                        audio-extra) exec ffmpeg "${@:1:$(($#-1))}" -af 'apad=pad_dur=1' "${@: -1}" ;;
                        no-output) exit 0 ;;
                        encoder-error) exit 79 ;;
                        video|video-extra|video-gap)
                            args=("$@")
                            for ((i=0; i<${#args[@]}; i++)); do
                                if [ "${args[i]}" = -filter_complex ]; then
                                    case "$F24_FAULT" in
                                        video) filter="trim=duration=$limit" ;;
                                        video-extra) filter='tpad=stop_mode=clone:stop_duration=1' ;;
                                        video-gap) filter='select=not(between(t\,1\,1.5))' ;;
                                    esac
                                    args[i+1]="${args[i+1]/setsar=1/setsar=1,$filter}"
                                    break
                                fi
                            done
                            if [ "$F24_FAULT" = video-gap ]; then
                                exec ffmpeg "${args[@]:0:${#args[@]}-1}" -fps_mode passthrough "${args[@]: -1}"
                            fi
                            exec ffmpeg "${args[@]}"
                            ;;
                        *) exec ffmpeg -t "$limit" "$@" ;;
                    esac
                fi
                ;;
        esac
    done
fi
exec ffmpeg "$@"
