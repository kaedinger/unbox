# Unbox Customs

The Unraid server this sandbox runs on is reachable only through Customs. You
*declare* what you want done on the server; the user sees each declaration in the
Customs window and approves or refuses it; Unbox runs what was approved, as root, on
the server. Nothing runs until the user approves it.

## Commands

    customs status
    customs run [--why TEXT] [--cwd DIR] [--timeout SECONDS] -- COMMAND [ARGS...]
    customs wait ID
    customs help

`customs run` declares one command and waits for the answer. It prints the command's
output and exits with its exit code.

- **No shell.** Every argument is passed as it is. For pipes, redirects or several
  commands, declare a shell script explicitly:
  `customs run --why "..." -- bash -c 'grep -c error /var/log/syslog | tail -1'`.
- **The command** is a name looked up in the server's standard PATH
  (`/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin`) or an absolute path.
- **The environment** is fixed (`HOME=/root`, `LANG=C.UTF-8`), stdin is empty, and
  `--cwd` defaults to `/root`.
- **The timeout** defaults to 300 seconds (at most 3600). After it, the command is
  stopped (exit code 124).
- **Output** is cut at 1 MB per stream.
- **--why** is shown to the user next to the command. Say what you want to find out or
  change, and why.

## Waiting

`customs run` waits up to 110 seconds (set `CUSTOMS_WAIT` for longer; your Bash tool
stops commands after 2 minutes unless you give it a longer timeout). If the user hasn't
decided by then, it prints the declaration's ID and exits with 4: run
`customs wait ID` to keep waiting. A declaration stays valid until the user decides.

## Exit codes

| code | meaning |
|---|---|
| the command's | it ran (124: stopped after the timeout) |
| 2 | wrong usage |
| 3 | Customs is closed: ask the user to open it in Unbox |
| 4 | still waiting: `customs wait ID` |
| 5 | the user refused it (their note, if any, is printed) |
| 6 | it couldn't run (the message says why) |

## Good practice

- Declare few, clear commands. Each one costs the user a decision.
- Read before you change. Say in `--why` what a change does.
- `put` and `get` (copying files) aren't available yet.
