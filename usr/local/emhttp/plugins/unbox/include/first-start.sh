#!/bin/bash
# first-start.sh - run by Unbox in a terminal window, as the claude user inside the
# sandbox: install Claude Code, log in, accept the bypass warning, turn on autostart.
# Passed to "bash -c" by the plugin; nothing of it is stored in the sandbox.
export PATH="$HOME/.local/bin:$PATH"
cd /workspace 2>/dev/null || cd || exit 1

say()  { printf '\n\e[1;36m%s\e[0m\n' "$*"; }
warn() { printf '\n\e[1;33m%s\e[0m\n' "$*"; }
bye()  { printf '\n'; read -rsn1 -p $'\e[92mPress any key to close this window.\e[0m'; exit "${1:-0}"; }
logged_in() { [ -s ~/.claude/.credentials.json ]; }
accepted()  { grep -qs '"skipDangerousModePermissionPrompt": *true' ~/.claude/settings.json; }

say "Unbox: setting up Claude Code in sandbox $HOSTNAME"

# Claude Code's offer of its fullscreen renderer would hold every later restart, with no
# one at the terminal, until answered. A tui setting ends the offer; "default" keeps the
# renderer as it is. One set by the user stays.
s=~/.claude/settings.json
if ! jq -e 'has("tui")' "$s" >/dev/null 2>&1; then
  mkdir -p ~/.claude
  [ -s "$s" ] || echo '{}' >"$s"
  if jq '.tui = "default"' "$s" >"$s.tmp"; then mv "$s.tmp" "$s"; else rm -f "$s.tmp"; fi
fi

if [ -f ~/.autostart ] && command -v claude >/dev/null && logged_in; then
  say "Claude Code is already set up here."
  echo "Close this window; Unbox restarts the sandbox if Claude isn't running yet."
  bye
fi

if ! command -v claude >/dev/null; then
  say "Step 1 of 3: installing Claude Code"
  echo "Please wait..."
  if ! curl -fsSL https://claude.ai/install.sh | bash; then
    warn "The installation failed. Check the sandbox's internet access and try again."
    bye 1
  fi
  hash -r
  command -v claude >/dev/null || { warn "claude was not found after the installation."; bye 1; }
else
  say "Step 1 of 3: Claude Code is installed ($(claude --version 2>/dev/null | head -1))"
fi

while ! logged_in || ! accepted; do
  say "Step 2 of 3: log in and accept the warning"
  cat <<'EOF'
Claude starts in a moment. In it:
  1. Pick a colour theme.
  2. Log in: open the link it shows, sign in, and paste the code back here.
  3. Confirm that you trust the folder /workspace.
  4. Accept the "Bypass Permissions mode" warning ("Yes, I accept").
     The sandbox is the boundary: the firewall keeps Claude out of your LAN.
  5. Type /exit to come back here.
EOF
  read -rp $'\nPress Enter to start Claude... '
  claude --dangerously-skip-permissions
  logged_in || warn "Not logged in yet."
  accepted  || warn "The warning wasn't accepted yet."
  if ! logged_in || ! accepted; then
    read -rp $'Press Enter to try again, or close this window to stop. '
  fi
done

say "Step 3 of 3: starting Claude for good"
touch ~/.autostart
cat <<'EOF'
Done. Close this window: Unbox restarts the sandbox, and Claude then runs on its
own with Remote Control, restarting whenever it stops. Open it from the Unbox page
("Open Remote Control") or at claude.ai/code.
EOF
bye
