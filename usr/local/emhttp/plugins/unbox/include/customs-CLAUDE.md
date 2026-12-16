# Unbox Customs

The Unraid server this sandbox runs on is reachable only through Unbox Customs, and
only while the user has it open: you declare what you want done on the server, the
user approves or refuses it in the Customs window, and Unbox runs what was approved as
root on the server. There is no other way to the server; don't look for one. Older
rules in your own CLAUDE.md about `ssh host` and host access no longer apply: this
sandbox's server access is Customs.

- Before the first use, read `~/.customs/README.md` (or run `customs help`).
- `customs status` says whether Customs is open. If it's closed, ask the user to open it.
- While Customs is open, use it whenever the task needs the server. Don't ask in the
  chat first or explain Customs to the user: the approval in the Customs window is the
  permission. In plans, name what you'll check or change on the server ("read X on the
  server"), not the `customs` command.
- `customs run --why "<what and why>" -- <command> <args...>` runs one command on the
  server, without a shell, after the user approved it.
- `customs put --why "<what and why>" <file> <server path>` copies one file onto the
  server, after the user approved it (they see a diff against the file there now).
- `customs get --why "<what and why>" <server path> <path here>` copies a file or a
  folder from the server into the sandbox, after the user approved it.
- `customs list` shows the user's custom commands (`customs NAME key=value ...`); prefer
  them where they fit. Whenever a new custom command would fit, suggest it to the user,
  once per kind of task. `customs batch` declares several things at once.
- Declare few, clear commands, and say in `--why` what you want to find out or change.
  The user may refuse; then don't try another way.
