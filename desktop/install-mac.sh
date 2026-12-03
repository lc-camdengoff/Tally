#!/bin/bash
# Tally desktop sync - installer for macOS. install.php sends this with the
# server's address, this computer's key and tally-sync.sh filled in; it's run
# by the command on Desktop sync, in Tally:
#
#   curl -fsSL '<install.php address>' | bash
#
# Files go to ~/Movies/Tally (or $TALLY_FOLDER), with a shortcut to it on the
# Desktop. Not in the Desktop itself: macOS doesn't let a background task
# write there without asking, and a background task can't ask.

tally_install() {
  set -eu
  local SERVER='__TALLY_SERVER__'
  local KEY='__TALLY_KEY__'
  local APP="$HOME/Library/Application Support/Tally Sync"
  local FOLDER="${TALLY_FOLDER:-$HOME/Movies/Tally}"
  local LABEL='church.creativemedia.tally-sync'
  local PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"

  echo "Setting up Tally desktop sync..."
  mkdir -p "$APP" "$FOLDER" "$HOME/Library/LaunchAgents"

  # Set up here before: stop it, and disconnect its old key.
  launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null || true
  if [ -f "$APP/config" ]; then
    local OLD_KEY
    OLD_KEY="$(sed -n "s/^KEY='\(.*\)'$/\1/p" "$APP/config")"
    if [ -n "$OLD_KEY" ] && [ "$OLD_KEY" != "$KEY" ]; then
      curl -sS --max-time 20 -X POST -H "Authorization: Bearer $OLD_KEY" "${SERVER}sync.php?action=disconnect" >/dev/null 2>&1 || true
    fi
  fi

  cat > "$APP/tally-sync.sh" <<'TALLY_SYNC_SCRIPT_END'
__TALLY_SYNC_SCRIPT__
TALLY_SYNC_SCRIPT_END
  chmod 755 "$APP/tally-sync.sh"

  # The key only reads your Tally files, but it's yours: only you can read it.
  ( umask 077
    { printf "SERVER='%s'\n" "$SERVER"
      printf "KEY='%s'\n" "$KEY"
      printf 'FOLDER=%q\n' "$FOLDER"; } > "$APP/config" )
  rm -f "$APP/state" "$APP/sync.log"

  cat > "$APP/uninstall.sh" <<'TALLY_UNINSTALL_END'
#!/bin/bash
# Stops Tally desktop sync on this Mac and disconnects it. Your Tally folder is kept.
APP="$HOME/Library/Application Support/Tally Sync"
LABEL='church.creativemedia.tally-sync'
launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null || true
rm -f "$HOME/Library/LaunchAgents/$LABEL.plist"
if [ -f "$APP/config" ]; then
  . "$APP/config"
  curl -sS --max-time 20 -X POST -H "Authorization: Bearer $KEY" "${SERVER}sync.php?action=disconnect" >/dev/null 2>&1 || true
fi
rm -rf "$APP"
echo "Tally desktop sync is off, and this Mac is disconnected. Your Tally folder is still there."
TALLY_UNINSTALL_END
  chmod 755 "$APP/uninstall.sh"

  cat > "$PLIST" <<PLIST_END
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>$LABEL</string>
  <key>ProgramArguments</key>
  <array><string>/bin/bash</string><string>$APP/tally-sync.sh</string></array>
  <key>RunAtLoad</key><true/>
  <key>StartInterval</key><integer>60</integer>
  <key>ProcessType</key><string>Background</string>
  <key>StandardOutPath</key><string>/dev/null</string>
  <key>StandardErrorPath</key><string>$APP/errors.log</string>
</dict>
</plist>
PLIST_END

  # A shortcut on the Desktop, unless something else is called Tally there.
  if [ ! -e "$HOME/Desktop/Tally" ] || [ -L "$HOME/Desktop/Tally" ]; then
    ln -sfn "$FOLDER" "$HOME/Desktop/Tally" 2>/dev/null || true
  fi

  # So Desktop sync lists this Mac by its own name.
  curl -sS --max-time 20 -X POST -H "Authorization: Bearer $KEY" \
       --data-urlencode "name=$(scutil --get ComputerName 2>/dev/null || hostname -s)" \
       "${SERVER}sync.php?action=hello" >/dev/null 2>&1 || true

  echo "Fetching your saved sessions..."
  QUIET=1 /bin/bash "$APP/tally-sync.sh" || true
  if grep -q 'disconnected\|access' "$APP/sync.log" 2>/dev/null; then
    tail -n 1 "$APP/sync.log"
  fi
  launchctl bootstrap "gui/$(id -u)" "$PLIST"

  local n
  n=0
  [ -f "$APP/state" ] && n="$(wc -l < "$APP/state" | tr -d ' ')"
  echo
  echo "Done. $n session(s) are in $FOLDER, and a Tally shortcut is on your Desktop."
  echo "New and changed sessions arrive there within a minute, whenever this Mac is on."
  echo "To stop: \"$APP/uninstall.sh\""
  open "$FOLDER" 2>/dev/null || true
}

# Only once all of it has arrived: a dropped connection mid-download runs nothing.
tally_install
