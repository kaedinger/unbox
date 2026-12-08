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
- Put files you wrote yourself, and keep them small and readable: the user reads every
  line of a new file and every changed line of an existing one.
- To read one file, `customs run -- cat FILE` is enough. Use `get` for folders, binaries
  or files you want to keep working on.
