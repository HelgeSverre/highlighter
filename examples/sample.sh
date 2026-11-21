#!/usr/bin/env bash
# Rotate and compress application logs, then report what was done.
set -euo pipefail

readonly LOG_DIR="${LOG_DIR:-/var/log/myapp}"
readonly KEEP_DAYS=14
VERBOSE=0
declare -a rotated=()

usage() {
    cat <<EOF
Usage: ${0##*/} [-v] [--keep DAYS] <target>...
Logs are read from $LOG_DIR; archives older than $KEEP_DAYS days are removed.
EOF
}

function log {
    local level=$1 message="${*:2}"
    [[ $level == debug && $VERBOSE -eq 0 ]] && return
    printf '%s [%s] %s\n' "$(date +%H:%M:%S)" "$level" "$message" >&2
}

rotate() {
    local file=$1 stamp
    stamp=$(date -r "$file" +%Y%m%d 2>/dev/null || echo unknown)
    if gzip -c "$file" > "$file.$stamp.gz"; then
        : > "$file"
        rotated+=("$file")
    else
        log error "could not compress $file"
        return 1
    fi
}

while (( $# > 0 )); do
    case "$1" in
        -v|--verbose) VERBOSE=1 ;;
        --keep) shift; keep=${1:?--keep needs a number} ;;
        -h|--help) usage; exit 0 ;;
        --) shift; break ;;
        -*) log error "unknown option: $1"; exit 2 ;;
        *) break ;;
    esac
    shift
done

for target in "$@"; do
    for file in "$LOG_DIR/$target"/*.log; do
        [ -s "$file" ] || continue
        size=$(wc -c < "$file")
        log debug "rotating $file ($(( size / 1024 )) KiB)"
        rotate "$file" || log error "skipped $file"
    done
done

find "$LOG_DIR" -name '*.gz' -mtime +"${keep:-$KEEP_DAYS}" -print0 | xargs -0 rm -f --
grep -c . <<< "${rotated[*]}" > /dev/null && echo "rotated ${#rotated[@]} file(s)" | tee -a "$LOG_DIR/rotate.log"
echo $'done\t'"$(date)" `hostname`
