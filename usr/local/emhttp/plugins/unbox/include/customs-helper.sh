#!/bin/bash
# customs - declare what you want done on the Unraid server. Unbox Customs shows each
# declaration to the user, who approves or refuses it; approved ones run as root on
# the server, outside the sandbox. Put here by Unbox (include/customs-helper.sh) when
# Customs opens. "customs help" explains it.
set -uo pipefail
D=$HOME/.customs
WAIT=${CUSTOMS_WAIT:-110}
COLLECT=''   # set by batch: declarations are collected there instead of sent

die() { echo "customs: $*" >&2; exit 2; }
is_open() { [ "$(head -c 16 "$D/state" 2>/dev/null)" = open ]; }

# One outcome ($1, JSON; $2 its id): prints it, moves a get into place, returns its code.
show() {
  local a=$1 id=$2 st rc got dst
  st=$(jq -r '.status // "error"' <<<"$a")
  case $st in
    done)
      jq -j '.stdout // ""' <<<"$a"
      jq -j '.stderr // ""' <<<"$a" >&2
      [ "$(jq -r '.truncated // false' <<<"$a")" = true ] && echo "customs: the output was cut at 1 MB" >&2
      [ "$(jq -r '.timed_out // false' <<<"$a")" = true ] && echo "customs: stopped after the timeout" >&2
      rc=$(jq -r '.exit // 1' <<<"$a")
      got=$(jq -r '.got // ""' <<<"$a")
      if [ -n "$got" ]; then   # a get: Customs left it in ~/.customs/got/<id>/
        dst=$(jq -r '.dst' <<<"$a")
        if [[ $got == .customs/got/"$id"/* ]] && mv -f -- "$HOME/$got" "$dst"; then
          rmdir -- "$D/got/$id" 2>/dev/null
          echo "customs: copied to $dst" >&2
        else
          echo "customs: it couldn't be moved to $dst; it's in $HOME/$got" >&2
          rc=6
        fi
      fi ;;
    refused)
      echo "customs: the user refused this.$(jq -r 'if (.note // "") != "" then " Note: " + .note else "" end' <<<"$a")" >&2
      rc=5 ;;
    invalid)   # Customs didn't take it: the declaration itself is wrong; nobody was asked
      echo "customs: $(jq -r '.message // "invalid"' <<<"$a")" >&2
      rc=2 ;;
    *)
      echo "customs: $(jq -r '.message // .status' <<<"$a")" >&2
      rc=6 ;;
  esac
  return "$rc"
}

# Prints an answer and exits with its code (3-6: see the README). A batch: each part under
# a heading; the code is the first one that isn't 0.
answer() {
  local f=$D/out/$1.json a rc=0 r n i
  a=$(cat "$f")
  if [ "$(jq -r '.status' <<<"$a")" = batch ]; then
    n=$(jq '.items | length' <<<"$a")
    for ((i = 0; i < n; i++)); do
      echo "== $((i + 1))/$n" >&2
      show "$(jq -c ".items[$i]" <<<"$a")" "$(jq -r ".items[$i].id" <<<"$a")"
      r=$?
      [ "$rc" -eq 0 ] && rc=$r
    done
  else
    show "$a" "$1"
    rc=$?
  fi
  rm -f "$f" "$D/in/$1.json" "$D/out/$1.ack" "$D/sent/$1"
  exit "$rc"
}

wait_for() {
  local id=$1 end=$((SECONDS + WAIT)) said=
  [[ $id =~ ^[0-9a-z][0-9a-z-]{0,47}$ ]] || die "no such declaration: $id"
  # sent/<id>: declared here and not answered yet
  [ -f "$D/out/$id.json" ] || [ -e "$D/sent/$id" ] ||
    die "$id isn't waiting: it was never declared here, or its answer was already printed"
  while [ "$SECONDS" -lt "$end" ]; do
    [ -f "$D/out/$id.json" ] && answer "$id"
    if [ -f "$D/out/$id.ack" ]; then
      # "auto": approved in advance (a custom command with auto, or approved for good)
      [ -n "$said" ] || [ "$(head -c 8 "$D/out/$id.ack")" = auto ] ||
        echo "customs: $id is waiting for the user's approval in Unbox Customs..." >&2
      said=1
      rm -f "$D/in/$id.json" "$D/out/$id.ack"
    fi
    sleep 1
  done
  echo "customs: still waiting. Keep waiting with: customs wait $id" >&2
  exit 4
}

declare_it() {   # $1: the declaration (JSON, without id)
  if [ -n "$COLLECT" ]; then printf '%s\n' "$1" >> "$COLLECT"; return; fi
  is_open || { echo "customs: Customs is closed. Ask the user to open it in Unbox (Utilities > Unbox)." >&2; exit 3; }
  [[ $WAIT =~ ^[0-9]{1,9}$ ]] || die "CUSTOMS_WAIT takes seconds"
  mkdir -p "$D/in" "$D/out" "$D/sent"
  local id
  id=$(date +%Y%m%d-%H%M%S)-$(od -An -N4 -tx4 /dev/urandom | tr -d ' \n')
  touch "$D/sent/$id"
  # wait: Unbox notifies the user once half of it has passed
  jq --arg id "$id" --argjson w "$((10#$WAIT))" '. + {id: $id, wait: $w}' <<<"$1" > "$D/in/$id.json.tmp" && mv "$D/in/$id.json.tmp" "$D/in/$id.json" ||
    { rm -f "$D/sent/$id"; die "could not write the declaration"; }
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

# A custom command: customs NAME [--why TEXT] key=value ...
custom() {
  local name=$1 why='' kv
  shift
  [[ $name =~ ^[a-z][a-z0-9-]{0,31}$ ]] || die "unknown command $name (see: customs help, customs list)"
  kv=()
  while [ $# -gt 0 ]; do
    case $1 in
      --why) why=${2-}; shift 2 ;;
      *=*) [[ ${1%%=*} =~ ^[a-z][a-z0-9_]{0,31}$ ]] || die "bad parameter name in $1"
           kv+=("${1%%=*}" "${1#*=}"); shift ;;
      *) die "parameters are key=value (see: customs list)" ;;
    esac
  done
  declare_it "$(for a in "${kv[@]}"; do printf '%s\0' "$a"; done |
    jq -Rs --arg name "$name" --arg why "$why" \
      '(split("\u0000")[:-1] | [range(0; length; 2) as $i | {(.[$i]): .[$i + 1]}] | add // {}) as $args
       | {v: 1, type: "cmd", name: $name, args: $args, why: $why}')"
}

# Several declarations at once, one per line on stdin, each a JSON list of what you'd
# give customs, e.g. ["run","--","df","-h"] or ["tail-log","file=syslog"].
batch() {
  local why='' line args all n=0
  while [ $# -gt 0 ]; do
    case $1 in
      --why) why=${2-}; shift 2 ;;
      *) die "usage: customs batch [--why TEXT] < LINES (see: customs help)" ;;
    esac
  done
  all=$(mktemp)
  while IFS= read -r line || [ -n "$line" ]; do
    [ -z "${line// /}" ] && continue
    n=$((n + 1))
    jq -e 'type == "array" and length > 0 and all(type == "string")' <<<"$line" >/dev/null 2>&1 ||
      { rm -f "$all"; die "line $n is not a JSON list of texts"; }
    mapfile -d '' args < <(jq -j '.[] | ., "\u0000"' <<<"$line")
    case ${args[0]} in
      batch|wait|status|help|list) rm -f "$all"; die "line $n: ${args[0]} can't be part of a batch" ;;
    esac
    ( COLLECT=$all; dispatch "${args[@]}" ) || { rm -f "$all"; die "line $n was not declared"; }
  done
  [ "$n" -gt 0 ] || { rm -f "$all"; die "a batch needs at least one line"; }
  local decl
  decl=$(jq -s --arg why "$why" '{v: 1, type: "batch", why: $why, items: .}' "$all")
  rm -f "$all"
  declare_it "$decl"
}

dispatch() {
  case ${1:-help} in
    run) shift; run "$@" ;;
    put) shift; put "$@" ;;
    get) shift; get "$@" ;;
    batch) shift; batch "$@" ;;
    wait) [ $# -eq 2 ] || die "usage: customs wait ID"; wait_for "$2" ;;
    status) if is_open; then echo "Customs is open."; else echo "Customs is closed."; exit 3; fi ;;
    list) cat "$D/COMMANDS.md" 2>/dev/null || echo "customs: no list; is Customs open?" ;;
    help|-h|--help) cat "$D/README.md" 2>/dev/null || echo "customs: no README; is Customs set up?" ;;
    -*) die "unknown command $1 (see: customs help)" ;;
    *) custom "$@" ;;
  esac
}

dispatch "$@"
