#!/bin/bash
# customs - declare what you want done on the Unraid server. Unbox Customs shows each
# declaration to the user, who approves or refuses it; approved ones run as root on
# the server, outside the sandbox. Put here by Unbox (include/customs-helper.sh) when
# Customs opens. "customs help" explains it.
set -uo pipefail
D=$HOME/.customs
WAIT=${CUSTOMS_WAIT:-110}

die() { echo "customs: $*" >&2; exit 2; }
is_open() { [ "$(head -c 16 "$D/state" 2>/dev/null)" = open ]; }

# Prints an answer and exits with the command's code (3-6: see the README).
answer() {
  local f=$D/out/$1.json st rc got dst
  st=$(jq -r '.status // "error"' "$f")
  case $st in
    done)
      jq -j '.stdout // ""' "$f"
      jq -j '.stderr // ""' "$f" >&2
      [ "$(jq -r '.truncated // false' "$f")" = true ] && echo "customs: the output was cut at 1 MB" >&2
      [ "$(jq -r '.timed_out // false' "$f")" = true ] && echo "customs: stopped after the timeout" >&2
      rc=$(jq -r '.exit // 1' "$f")
      got=$(jq -r '.got // ""' "$f")
      if [ -n "$got" ]; then   # a get: Customs left it in ~/.customs/got/<id>/
        dst=$(jq -r '.dst' "$f")
        if [[ $got == .customs/got/"$1"/* ]] && mv -f -- "$HOME/$got" "$dst"; then
          rmdir -- "$D/got/$1" 2>/dev/null
          echo "customs: copied to $dst" >&2
        else
          echo "customs: it couldn't be moved to $dst; it's in $HOME/$got" >&2
          rc=6
        fi
      fi ;;
    refused)
      echo "customs: the user refused this.$(jq -r 'if (.note // "") != "" then " Note: " + .note else "" end' "$f")" >&2
      rc=5 ;;
    *)
      echo "customs: $(jq -r '.message // .status' "$f")" >&2
      rc=6 ;;
  esac
  rm -f "$f" "$D/in/$1.json" "$D/out/$1.ack"
  exit "$rc"
}

wait_for() {
  local id=$1 end=$((SECONDS + WAIT)) said=
  [[ $id =~ ^[0-9a-z][0-9a-z-]{0,47}$ ]] || die "no such declaration: $id"
  while [ "$SECONDS" -lt "$end" ]; do
    [ -f "$D/out/$id.json" ] && answer "$id"
    if [ -f "$D/out/$id.ack" ]; then
      rm -f "$D/in/$id.json" "$D/out/$id.ack"
      [ -n "$said" ] || { echo "customs: $id is waiting for the user's approval in Unbox Customs..." >&2; said=1; }
    fi
    sleep 1
  done
  echo "customs: still waiting. Keep waiting with: customs wait $id" >&2
  exit 4
}

declare_it() {   # $1: the declaration (JSON, without id)
  is_open || { echo "customs: Customs is closed. Ask the user to open it in Unbox (Utilities > Unbox)." >&2; exit 3; }
  mkdir -p "$D/in" "$D/out"
  local id
  id=$(date +%Y%m%d-%H%M%S)-$(od -An -N4 -tx4 /dev/urandom | tr -d ' \n')
  jq --arg id "$id" '. + {id: $id}' <<<"$1" > "$D/in/$id.json.tmp" && mv "$D/in/$id.json.tmp" "$D/in/$id.json" ||
    die "could not write the declaration"
  wait_for "$id"
}

run() {
  local why='' cwd=/root timeout=300 argv
  while [ $# -gt 0 ]; do
    case $1 in
      --why) why=${2-}; shift 2 ;;
      --cwd) cwd=${2-}; shift 2 ;;
      --timeout) timeout=${2-}; shift 2 ;;
      --) shift; break ;;
      -*) die "unknown option $1 (see: customs help)" ;;
      *) break ;;
    esac
  done
  [ $# -ge 1 ] || die "usage: customs run [--why TEXT] [--cwd DIR] [--timeout SECONDS] -- COMMAND [ARGS...]"
  [[ $timeout =~ ^[0-9]+$ ]] || die "--timeout takes seconds"
  # every argument stays one argument, whatever it contains
  argv=$(for a in "$@"; do printf '%s\0' "$a"; done | jq -Rs 'split("\u0000")[:-1]')
  declare_it "$(jq -n --argjson argv "$argv" --arg why "$why" --arg cwd "$cwd" --argjson t "$timeout" \
    '{v: 1, type: "run", argv: $argv, cwd: $cwd, why: $why, timeout: $t}')"
}

put() {
  local why='' mode='' owner='' src
  while [ $# -gt 0 ]; do
    case $1 in
      --why) why=${2-}; shift 2 ;;
      --mode) mode=${2-}; shift 2 ;;
      --owner) owner=${2-}; shift 2 ;;
      --) shift; break ;;
      -*) die "unknown option $1 (see: customs help)" ;;
      *) break ;;
    esac
  done
  [ $# -eq 2 ] || die "usage: customs put [--why TEXT] [--mode 644] [--owner USER:GROUP] SRC DST"
  [ -f "$1" ] && [ ! -L "$1" ] || die "$1 must be a regular file (not a link or a folder)"
  src=$(realpath -s -- "$1")
  declare_it "$(jq -n --arg src "$src" --arg dst "$2" --arg why "$why" --arg mode "$mode" --arg owner "$owner" \
    '{v: 1, type: "put", src: $src, dst: $dst, why: $why}
     + (if $mode != "" then {mode: $mode} else {} end) + (if $owner != "" then {owner: $owner} else {} end)')"
}

get() {
  local why=''
  while [ $# -gt 0 ]; do
    case $1 in
      --why) why=${2-}; shift 2 ;;
      --) shift; break ;;
      -*) die "unknown option $1 (see: customs help)" ;;
      *) break ;;
    esac
  done
  [ $# -eq 2 ] || die "usage: customs get [--why TEXT] SRC DST"
  declare_it "$(jq -n --arg src "$1" --arg dst "$(realpath -m -- "$2")" --arg why "$why" \
    '{v: 1, type: "get", src: $src, dst: $dst, why: $why}')"
}

case ${1:-help} in
  run) shift; run "$@" ;;
  put) shift; put "$@" ;;
  get) shift; get "$@" ;;
  wait) [ $# -eq 2 ] || die "usage: customs wait ID"; wait_for "$2" ;;
  status) if is_open; then echo "Customs is open."; else echo "Customs is closed."; exit 3; fi ;;
  help|-h|--help) cat "$D/README.md" 2>/dev/null || echo "customs: no README; is Customs set up?" ;;
  *) die "unknown command $1 (see: customs help)" ;;
esac
