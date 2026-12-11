#!/bin/bash
# Switches off the host access an older Unbox could switch on (SSH from the sandbox
# into this host as root); Customs replaced it. Nothing switches it on any more.
# Run by Unbox as root, once per container (unbox_ha_retire in lib.php):
#   bash /usr/local/emhttp/plugins/unbox/include/host-access.sh <container> off|status
# Works with older images too (managed settings without a base, the autostart loop
# before SANDBOX_CONTINUE). HOST and PORT (the host's IP and sshd port) are detected;
# override via env.
#
# Host access was an ACCEPT for the host's sshd in the container's OUTPUT chain (a
# container restart re-applies the base rules without it) plus managed settings that
# forced permission prompts. "off" closes the firewall, resets the managed settings to
# the image's own and restarts Claude (see restart_claude; the container keeps running
# and the conversation continues), back in bypass mode. root's authorized_keys is never
# touched; the Unbox page tells the user which line can go.
#
# Nothing here executes binaries from the sandbox container itself (Claude could
# have planted them). iptables runs in a fresh container from the same image that
# joins the sandbox's network namespace; files go in via docker cp or a fresh,
# capability-less container (so symlinks in the home can't point at host files).
set -euo pipefail
usage() { echo "usage: host-access.sh <container> off|status" >&2; exit 2; }
[ $# -ge 1 ] || usage
NAME=$1 ACTION=${2:-status}
[ "$(id -u)" = 0 ] || { echo "run as root on the host" >&2; exit 1; }
docker inspect "$NAME" >/dev/null 2>&1 || { echo "no container named $NAME" >&2; exit 1; }
# The sandbox's home, from the container's config (set by root, not by Claude).
SBHOME=$(docker inspect -f \
  '{{range .Mounts}}{{if eq .Destination "/home/claude"}}{{.Source}}{{end}}{{end}}' "$NAME")
[ -n "$SBHOME" ] && [ -d "$SBHOME" ] ||
  { echo "$NAME has no /home/claude mount; not a claude sandbox?" >&2; exit 1; }
# The host's address on the default route, and its sshd port (on Unraid, port 22
# is often taken by something else, e.g. a Git server's SSH). awk reads to the end:
# exiting early would SIGPIPE the writer, and pipefail would end the script.
HOST=${HOST:-$(ip -4 route get 1.1.1.1 | awk '!h { for (i = 1; i < NF; i++) if ($i == "src") { h = $(i + 1); print h; break } }')}
PORT=${PORT:-$(sshd -T 2>/dev/null | awk 'tolower($1) == "port" && !p { print $2; p = 1 }')}
[ -n "$HOST" ] && [ -n "$PORT" ] || { echo "could not detect HOST/PORT; set them in the env" >&2; exit 1; }
MARK="$NAME-host-access"
RULE=(-d "$HOST" -p tcp --dport "$PORT" -m comment --comment "$MARK" -j ACCEPT)
MANAGED=/etc/claude-code/managed-settings.json
BASE=/usr/local/share/claude-sandbox/managed-settings.json

img=$(docker inspect -f '{{.Image}}' "$NAME")
ipt() {
  docker run --rm --network "container:$NAME" --cap-drop ALL --cap-add NET_ADMIN \
    --entrypoint iptables "$img" "$@"
}
in_home() {
  docker run --rm -i --network none --cap-drop ALL -u 99:100 \
    -v "$SBHOME:/home/claude" -e HOME=/home/claude --entrypoint bash "$img" -c "$@"
}
# Managed settings = the image's own (the SessionStart hook, see start.sh) plus $1,
# merged by jq in a fresh container from the image. Images before 2026.12.02.43096
# have no base: $1 alone.
set_managed() {
  local f; f=$(mktemp)
  if docker run --rm --network none --cap-drop ALL --entrypoint test "$img" -f "$BASE"; then
    docker run --rm --network none --cap-drop ALL --entrypoint jq "$img" ". * $1" "$BASE" > "$f" ||
      { rm -f "$f"; return 1; }
  else
    printf '%s\n' "$1" > "$f"
  fi
  chmod 644 "$f"; docker cp "$f" "$NAME:$MANAGED"; rm -f "$f"
}
# Restart Claude in the new permission mode without restarting the container.
# While ~/.switching exists, the autostart loop (build/start.sh) holds Claude back;
# once the switch is complete (see finish_switch) it continues the conversation.
# Every process of the sandbox user is stopped, not just Claude:
# anything a session in the old mode started (background jobs, daemons, other
# tmux windows, an attached tmux client) must not outlive the switch. Spared are
# only the container's own processes, recognised by structure and by having
# started with the container, so a later process can't pass for one of them:
# "sleep infinity" and the tmux server (children of tini), the autostart loop
# (child of the tmux server) and the backup loop (child of "sleep infinity",
# which start.sh exec'd into). Killed from the host by PID; nothing runs inside
# the sandbox.
restart_claude() {
  in_home 'touch ~/.switching'
  trap finish_switch EXIT
  local up pids sig=TERM
  up=$(( $(date +%s) - $(date -d "$(docker inspect -f '{{.State.StartedAt}}' "$NAME")" +%s) ))
  for _ in $(seq 15); do
    pids=$(docker top "$NAME" -eo pid,ppid,uid,etimes,args | awk -v up="$up" '
      NR > 1 {
        n++; pid[n] = $1; ppid[n] = $2; uid[n] = $3; boot[n] = ($4 >= up - 10)
        a = $0; sub(/^ *([^ ]+ +){4}/, "", a); args[n] = a
        if (uid[n] == 0 && a ~ /^\/usr\/bin\/tini /) tini = $1
      }
      END {
        for (i = 1; i <= n; i++)
          if (boot[i] && uid[i] && ppid[i] == tini && args[i] ~ /^tmux new-session /) tmux = pid[i]
        for (i = 1; i <= n; i++) {
          if (boot[i] && tmux && ppid[i] == tmux && args[i] ~ /^bash -c (keep|cont)=/) loop = pid[i]
          if (boot[i] && uid[i] && ppid[i] == tini && args[i] == "sleep infinity") sinf = pid[i]
        }
        for (i = 1; i <= n; i++)
          if (boot[i] && sinf && ppid[i] == sinf && args[i] == "/bin/bash /usr/local/bin/sandbox-backup") bak = pid[i]
        for (i = 1; i <= n; i++) {
          if (!uid[i]) continue
          if (boot[i] && ppid[i] == tini && (pid[i] == tmux || args[i] == "sleep infinity")) continue
          if (loop && pid[i] == loop) continue
          # the loop waiting for the switch: its own sleep and seq, nothing else
          if (loop && ppid[i] == loop && args[i] ~ /^(sleep [0-9]+|seq [0-9]+)$/) continue
          # the backup loop (start.sh) and its hourly sleep; a running tar is
          # killed and retried an hour later
          if (bak && (pid[i] == bak || (ppid[i] == bak && args[i] ~ /^sleep [0-9]+$/))) continue
          print pid[i]
        }
      }')
    [ -z "$pids" ] && return 0
    # shellcheck disable=SC2086
    kill -"$sig" $pids 2>/dev/null || true
    sig=KILL
    sleep 1
  done
  echo "processes of the sandbox user still running:" >&2
  # shellcheck disable=SC2086
  ps -o pid,stat,args -p "$(echo $pids | tr ' ' ,)" >&2 || true
  return 1
}
# Let the autostart loop bring Claude back (runs on exit, also after an error).
finish_switch() { in_home 'rm -f ~/.switching ~/.resume'; }
rule_on() { ipt -C OUTPUT "${RULE[@]}" 2>/dev/null; }
managed_has() { docker cp "$NAME:$MANAGED" - 2>/dev/null | tar -xO 2>/dev/null | grep -q "$1"; }
prompts_on() { managed_has disableBypassPermissionsMode; }

case $ACTION in
off)
  if ! rule_on && ! prompts_on; then echo "host access is already OFF"; exit 0; fi
  while rule_on; do ipt -D OUTPUT "${RULE[@]}"; done
  set_managed '{}'
  restart_claude || { echo "host access OFF, but Claude could not be restarted" >&2; exit 1; }
  echo "host access OFF. Claude continues in bypass mode in a few seconds."
  ;;
status)
  echo "host access: $(rule_on && echo ON || echo OFF)"
  echo "prompts:     $(prompts_on && echo enforced || echo not enforced)"
  ;;
*) usage ;;
esac
