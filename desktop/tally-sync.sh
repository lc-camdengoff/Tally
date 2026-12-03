#!/bin/bash
# Tally desktop sync for macOS: keeps a folder with every session saved to your
# filmmaking account, as Resolve EDL, CSV and text list. launchd runs it once a
# minute (see install-mac.sh); it fetches only sessions that changed.
#
# Each session gets a folder of its own, inside a folder per Tally folder.
# Never deletes your files: a session deleted in Tally keeps its files here. A
# renamed session or folder moves the files this made for it.
#
# Settings are in config beside it (SERVER, KEY, FOLDER); what it has fetched
# is in state, a line per session: id TAB rev TAB path. The log is sync.log.

set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=/dev/null
. "$HERE/config"
STATE="$HERE/state"
LOG="$HERE/sync.log"
EXTS="edl csv txt"

# Each session has a folder of its own, named like its files, inside its
# Tally folder's: PATH "Easter/Interview_A" is Easter/Interview_A/Interview_A.edl.
base() { printf '%s/%s/%s' "$FOLDER" "$1" "${1##*/}"; }

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >> "$LOG"; }

# The log stays small: the last 1000 lines once it passes 2000.
if [ -f "$LOG" ] && [ "$(wc -l < "$LOG")" -gt 2000 ]; then
  tail -n 1000 "$LOG" > "$LOG.tmp" && mv "$LOG.tmp" "$LOG"
fi

# One at a time: a slow fetch can outlast the minute. A lock left by a run
# that died is cleared after 10 minutes.
LOCK="$HERE/lock"
if ! mkdir "$LOCK" 2>/dev/null; then
  if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +10 2>/dev/null)" ]; then
    rmdir "$LOCK" 2>/dev/null; mkdir "$LOCK" 2>/dev/null || exit 0
  else
    exit 0
  fi
fi
WORK="$HERE/work"
rm -rf "$WORK"; mkdir -p "$WORK"
trap 'rm -rf "$WORK"; rmdir "$LOCK" 2>/dev/null' EXIT

# get QUERY OUTFILE: prints the HTTP status, or nothing with no connection.
get() {
  curl -sS --max-time 60 -A 'TallySync/1 (macOS)' -H "Authorization: Bearer $KEY" \
       -o "$2" -w '%{http_code}' "${SERVER}sync.php?$1" 2>/dev/null
}

code="$(get 'action=list' "$WORK/list")"
case "$code" in
  200) ;;
  401) log "This computer was disconnected from Tally. Set it up again on Desktop sync."; exit 0 ;;
  403) log "$(head -n 1 "$WORK/list")"; exit 0 ;;
  ''|000) exit 0 ;;   # offline: try again next minute
  *) log "The server answered $code. Trying again next minute."; exit 0 ;;
esac
if [ "$(head -n 1 "$WORK/list")" != 'tally-sync 1' ]; then
  log "The server's answer wasn't a session list. Trying again next minute."
  exit 0
fi

mkdir -p "$FOLDER" || { log "Can't make $FOLDER"; exit 0; }
touch "$STATE"
tail -n +2 "$WORK/list" > "$WORK/sessions"
cut -f 3 "$WORK/sessions" > "$WORK/paths"
: > "$WORK/state"
added=0

while IFS="$(printf '\t')" read -r rev id path; do
  # Only ids and paths the server makes: letters, digits, _ and -, one folder deep.
  [[ "$id" =~ ^[A-Za-z0-9_-]+$ && "$rev" =~ ^[0-9]+$ && "$path" =~ ^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)?$ ]] || continue
  old="$(awk -F '\t' -v id="$id" '$1 == id { print; exit }' "$STATE")"
  oldrev="$(printf '%s' "$old" | cut -f 2)"
  oldpath="$(printf '%s' "$old" | cut -f 3)"

  if [ "$oldrev" = "$rev" ] && [ "$oldpath" = "$path" ]; then
    have=1
    for ext in $EXTS; do [ -f "$(base "$path").$ext" ] || have=0; done
    if [ "$have" = 1 ]; then printf '%s\n' "$old" >> "$WORK/state"; continue; fi
  fi

  ok=1
  for ext in $EXTS; do
    [ "$(get "action=file&id=$id&fmt=$ext" "$WORK/$id.$ext")" = 200 ] || { ok=0; break; }
  done
  if [ "$ok" != 1 ]; then
    # Keep what we had, and try this one again next minute.
    [ -n "$old" ] && printf '%s\n' "$old" >> "$WORK/state"
    continue
  fi

  mkdir -p "$FOLDER/$path"
  for ext in $EXTS; do mv -f "$WORK/$id.$ext" "$(base "$path").$ext"; done
  # Renamed: take away the files this made under the old name, unless another
  # session has that name now.
  if [ -n "$oldpath" ] && [ "$oldpath" != "$path" ] && ! grep -qxF "$oldpath" "$WORK/paths"; then
    for ext in $EXTS; do rm -f "$(base "$oldpath").$ext"; done
    # Its folder too, and its Tally folder's, once they're empty: rmdir leaves anything else.
    rmdir "$FOLDER/$oldpath" 2>/dev/null
    case "$oldpath" in */*) rmdir "$FOLDER/${oldpath%/*}" 2>/dev/null ;; esac
  fi
  printf '%s\t%s\t%s\n' "$id" "$rev" "$path" >> "$WORK/state"
  if [ -z "$old" ]; then added=$((added + 1)); fi
done < "$WORK/sessions"

mv -f "$WORK/state" "$STATE"
if [ "$added" -gt 0 ]; then
  log "$added new session(s)."
  if [ "${QUIET:-}" != 1 ]; then
    if [ "$added" = 1 ]; then msg='1 new session'; else msg="$added new sessions"; fi
    osascript -e "display notification \"$msg in your Tally folder\" with title \"Tally\"" >/dev/null 2>&1 || true
  fi
fi
