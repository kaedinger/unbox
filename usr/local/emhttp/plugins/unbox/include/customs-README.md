# Unbox Customs

The Unraid server this sandbox runs on is reachable only through Customs. You
*declare* what you want done on the server; the user sees each declaration in the
Customs window and approves or refuses it; Unbox runs what was approved, as root, on
the server. Nothing runs until the user approves it.

## Commands

    customs status
    customs run [--why TEXT] [--cwd DIR] [--timeout SECONDS] -- COMMAND [ARGS...]
    customs put [--why TEXT] [--mode 644] [--owner USER:GROUP] SRC DST
    customs get [--why TEXT] SRC DST
    customs NAME [--why TEXT] key=value ...      (a custom command, see customs list)
    customs batch [--why TEXT] < LINES
    customs list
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

`customs put` copies one file from the sandbox onto the server.

- **SRC** is a regular file in the sandbox (not a link, not a folder), at most 64 MB.
  It's copied the moment Customs receives the declaration: the user sees that copy,
  and exactly that copy is written. Changing SRC afterwards changes nothing.
- **DST** is the full path of the file on the server (not its folder), without `.`, `..`
  or a trailing `/`. Missing folders are created (the user sees which). A DST that is a
  folder or a symlink is answered right away with exit code 6, without asking the user:
  declare the full, real path.
- **What the user sees:** a diff against the file that's there now, or the whole file if
  it's new, with every character outside plain ASCII marked. Binaries show their kind,
  size and hash.
- **--mode / --owner:** by default an existing file keeps its mode and owner, and a new
  one gets `644` and `root:root`. On the flash drive (`/boot`) neither applies.
- **If DST changed** between the user's review and the approval, nothing is written
  (exit code 6). Declare it again.
- There's no backup of the file it replaces. If you need one, declare it first (for
  example `customs run -- cp -a FILE FILE.bak`).
- **Archives** (`.txz`, `.tgz`, `.tar.*`, `.zip`) are written as they are, not unpacked.
  The user sees their listing and every file in them, compared with the same path on
  the server (packages install relative to `/`), and a package's `install/doinst.sh`
  in full. A `.plg`'s download URLs are listed for the user.

`customs get` copies a file or a folder from the server into the sandbox.

- **SRC** is the full path on the server, at most 64 MB, without device or other
  special files. If SRC itself is a link, it's followed: you get what it points to.
- **Links inside a folder** stay links, pointing where they pointed on the server (like
  `cp -a`). An absolute one usually points nowhere here, or at a different file in the
  sandbox. To get what a link points to, get that path.
- It's read the moment Customs receives the declaration: the user sees that copy, and
  exactly that copy reaches you. Paths that may hold secrets (`/boot/config`, `/root`,
  keys, `.ssh`, ...) are flagged to the user.
- **DST** is where it goes in the sandbox, like `mv`: into DST if that's a folder,
  otherwise as DST. Files arrive as your own user, without setuid bits.

## Custom commands

The user's own commands for this server: `customs list` shows them (from
`~/.customs/COMMANDS.md`), with their parameters and the steps they run. Call one by
name with `key=value` parameters. Each value is checked against its type (a number in a
range, one of a list, a text, a file in a folder, a path under a prefix) and fills only
its place in the steps. Some run without asking; the list says which. The output comes
per step. Whenever a new custom command would fit, suggest it to the user, once per
kind of task, not only when you keep declaring the same thing.

## Batches

`customs batch` declares several things at once, one per line on stdin, each a JSON
list of what you'd give `customs`:

    customs batch --why "Check both disks" <<'EOF'
    ["run", "--", "smartctl", "-H", "/dev/sda"]
    ["run", "--", "smartctl", "-H", "/dev/sdb"]
    ["tail-log", "file=syslog", "lines=50"]
    EOF

The user still decides each one on its own. The answer comes once all are decided: each
part under a heading `== N/M`, in order. The exit code is the first one that isn't 0.
After a batch the user may turn it into a custom command; `customs list` then shows it.

## Approved for good

The user can approve a `run` for good. From then on exactly that command (same
arguments, folder, program, and the same content of every file it names) runs without
waiting. Any difference and the user is asked again.

## Waiting

`customs run` waits up to 110 seconds (set `CUSTOMS_WAIT` for longer; your Bash tool
stops commands after 2 minutes unless you give it a longer timeout). If the user hasn't
decided by then, it prints the declaration's ID and exits with 4: run
`customs wait ID` to keep waiting. A declaration stays valid until the user decides.
`customs wait` on a declaration whose answer was already printed (or that was never
declared here) exits with 2 at once.

Customs checks a declaration (values, paths, custom command names) when it receives it,
so only while it's open. While it's closed, everything gets exit code 3, also mistakes.

## Exit codes

| code | meaning |
|---|---|
| the command's | it ran (124: stopped after the timeout) |
| 2 | wrong usage, or Customs didn't take the declaration (a value, a path, a name; the message says why) |
| 3 | Customs is closed: ask the user to open it in Unbox |
| 4 | still waiting: `customs wait ID` |
| 5 | the user refused it (their note, if any, is printed) |
| 6 | it couldn't run (the message says why) |

## Good practice

- Declare few, clear commands. Each one costs the user a decision.
- Read before you change. Say in `--why` what a change does.
- Put files you wrote yourself, and keep them small and readable: the user reads every
  line of a new file and every changed line of an existing one.
- To read one file, `customs run -- cat FILE` is enough. Use `get` for folders, binaries
  or files you want to keep working on.
