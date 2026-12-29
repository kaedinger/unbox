# Unbox - A sandboxed Claude Code for Unraid

Runs Claude Code in containers on the Unraid server, where it works unattended and without permission prompts, while the LAN and the server stay out of its reach. Unbox creates and manages any number of these sandboxes. When a task needs the server, Claude declares what it wants done there, and nothing runs until you approve it in Unbox Customs.

<p align="center">
  <img src="images/header.png" alt="Unbox banner" />
</p>

<p align="center">
  <a href="https://github.com/kaedinger/unbox/releases/latest"><img src="https://img.shields.io/github/v/release/kaedinger/unbox?style=flat-square" alt="Latest Release"></a>
  <a href="https://github.com/kaedinger/unbox/releases"><img src="https://img.shields.io/github/release-date/kaedinger/unbox?style=flat-square" alt="Release Date"></a>
  <a href="https://github.com/kaedinger/unbox/releases"><img src="https://img.shields.io/github/v/release/kaedinger/unbox?include_prereleases&sort=date&label=beta&color=orange&style=flat-square" alt="Latest Beta"></a>
  <a href="https://github.com/kaedinger/unbox/releases"><img src="https://img.shields.io/github/release-date-pre/kaedinger/unbox?label=beta%20release%20date&style=flat-square" alt="Beta Release Date"></a>
  <br>
  <a href="https://unraid.net/"><img src="https://img.shields.io/badge/Unraid-tested%20with%207.4.1-white?logo=unraid&logoColor=white&labelColor=orange" alt="Tested with Unraid 7.4.1"></a>
  <a href="https://github.com/kaedinger/unbox/issues"><img src="https://img.shields.io/github/issues/kaedinger/unbox?style=flat-square" alt="Open Issues"></a>
  <a href="https://forums.unraid.net/topic/201489-plugin-unbox-a-sandboxed-claude-code-for-unraid/"><img src="https://img.shields.io/badge/Support-Unraid%20Forum-F15A2C?style=flat-square&color=orange" alt="Support Thread"></a>
</p>

---

## How It Works

Each sandbox is a container from the [unbox-sandbox](https://github.com/kaedinger/unbox-sandbox) image. On every start, the container firewalls itself against the LAN (the internet stays open), drops the capability to change those rules, and only then starts Claude Code as an unprivileged user, in bypass mode, with Remote Control. There's no root and no sudo inside.

Unbox creates every sandbox from a Docker template, so it's a normal container on the Docker tab too: updates, logs and console work as usual, and changes made there are kept when Unbox edits the sandbox. Sandboxes are recognized by an image label, wherever and however they were created; their folders are read from the container, never assumed.

Each sandbox gets a folder in one share:

| Folder | In the sandbox | Content |
|---|---|---|
| `<share>/<name>/home` | `/home/claude` | Claude Code, its login, settings, memory and conversations |
| `<share>/<name>/workspace` | `/workspace` | Projects Claude works on |
| `<share>/<name>/backup` | `/backup` | Daily archives of memory, conversations and settings; optionally also secrets (logins, keys, tokens), and the workspace |

### Unbox Customs

Customs is the only way from a sandbox to the server. Claude *declares* what it wants done there: a command to run, a file to write, or a file or folder to fetch. You approve or refuse each declaration in the Customs window. What you approve runs as root on the server, and nothing else does. The firewall stays closed and the sandbox has no SSH key and no network path to the server. Claude stays in bypass mode and keeps working while it waits for your decision.

- **Per sandbox, closed by default.** *Open* opens Customs for one sandbox. *Close* closes it and refuses everything waiting. A reboot closes it too.
- **The Customs window** opens with *Customs* in the sandbox's row. With *Settings → Customs window auto-open*, *Terminal* and *Remote Control* open it too, while Customs is open.
- **You see what runs.** Commands run without a shell, with the server's own `PATH` and a fixed environment, so nothing in the sandbox can swap the program behind a name. Scripts are shown in full, whether given as code (`bash -c`, `php -r`) or as the program itself. Arguments that name a server file link to that file. Characters outside plain ASCII are marked.
- **Files.** `customs put` shows a diff against the file on the server, or the whole file if it's new. Archives and packages show their listing, each member compared with the same path on the server, and `install/doinst.sh`. A `.plg` lists its download URLs. Exactly what you reviewed is written; if the server file changed in the meantime, nothing is written. `customs get` copies a file or folder into the sandbox and flags paths that may hold secrets.
- **Fewer clicks for what you trust.** Custom commands are your own commands, with typed parameters that are checked before anything is shown, e.g. *the last N lines of a log in /var/log*. Each one either asks every time or runs without asking. You write custom commands in an extensive editor, with help on every key next to it. They're shared by all sandboxes, and a command can be limited to some of them. Claude sees them as soon as you save. A single command can also be approved for good: the same arguments, folder, program and file contents run without asking, and any difference asks again. Batches declare several things at once, but you still decide each one.
- **Notifications** when Claude declares something while the Customs window is closed, or when a declaration has waited half as long as Claude waits for an answer.
- **A log** of every declaration and decision in `/var/log/unbox-customs.log`.

Unbox puts the `customs` helper into every running sandbox and tells Claude how to use it in two places:
- a read-only managed `CLAUDE.md`, which the sandboxes mount from `<share>/.unbox/`;
- Claude's own `~/.claude/CLAUDE.md`, where the Customs bullets replace the old host access ones.

Claude reads these rules when it starts. If they change while it runs, **Restart to apply update** restarts Claude in the same conversation.

Customs shows you exactly what will run. What an approved program, script or package then does on the server is still yours to judge.

### Coming from host access

Customs replaces host access. When you update Unbox:

1. Host access is switched off in every sandbox where it was on. Claude restarts in bypass mode and continues its conversation.
2. Every sandbox whose SSH key root still trusts shows **Root still trusts this sandbox's SSH key**, with the end of the key's line. Delete that line in *Users → root → SSH authorized keys*. Unbox never edits `authorized_keys` itself, so the hint stays until you do.
3. Claude's own `CLAUDE.md` gets the Customs bullets in place of the host access ones. The old bullets are kept, and uninstalling Unbox puts them back.
4. Every sandbox's template gets the read-only mount for the Customs rules. A container gets the mount the next time it's recreated, e.g. by an image update or an edit. Until then, Unbox copies the rules in.

### Without Unbox

Customs is part of Unbox, not of the image, and the image is unchanged. A sandbox run from the image alone has no Customs: the server stays out of reach, and host access works by hand as before (see [unbox-sandbox](https://github.com/kaedinger/unbox-sandbox#host-access)).

Uninstalling Unbox closes Customs for every sandbox. The sandboxes and their data stay, and:
- each rules file says that Unbox was removed;
- the mount leaves the templates, but a container keeps it until it's recreated;
- Claude's own `CLAUDE.md` gets its old bullets back.

Host access isn't switched back on.

---

## Features

- **Several sandboxes** - each with its own name (also its Remote Control name), memory and CPU limits, LAN exceptions and folders
- **Firewalled against the LAN** - set before anything else runs, then locked; LAN exceptions as `IPv4:port` or `IPv4/prefix:port`
- **Image download** - in Unraid's Docker dialog, with progress, when adding a sandbox or from Settings
- **Install Claude** - a terminal window for the first start: install, log in, accept the bypass warning
- **Remote Control** - straight to the sandbox's current session
- **Terminal** - Claude's own terminal in a window, e.g. for `/resume`
- **Conversation switch** - a list per sandbox: choose a conversation and Claude restarts in it, so Remote Control follows
- **Update all** sandboxes to the newest image
- **Claude warnings** - when Claude waits for an answer in its terminal, or Remote Control isn't connected (with **Restart RC**), or Claude is logged out or its login ends within 3 days (with **Log in**: sign-in link and code on the Unbox page)
- **Unbox Customs** - Claude declares commands and files for the server; you approve or refuse each one, and only approved ones run. Custom commands, approval for good, batches, notifications. The Customs window opens from the sandbox's row, optionally along with Terminal and Remote Control
- **Restart to apply update** - when Claude's rules changed while it runs, or a Claude Code update is installed, it restarts in the same conversation
- **Edit** - memory and CPUs change live; name, LAN exceptions and the conversation setting recreate the container with the same folders. A sandbox is renamed with its folder
- **Continues after restarts** - optional: after Start/Stop, an image update or a reboot, Claude picks up the last conversation
- **Autostart** - the same switch as on the Docker tab
- **Share setup** - create a share on a pool or the array, or use an existing one that is empty or already holds sandboxes
- **Safe removal** - data is only deleted on request, with a second confirmation, and only in the standard layout; a reminder names the SSH key line to remove from root's keys
- **Backups per sandbox** - daily archives written by the sandbox itself, so they also hold files a backup of the share can't read; optionally with secrets (logins, keys, tokens), and with the workspace (without dependencies and caches); as many kept as you like; the last one shown
- **Renaming** a sandbox renames its archives too
- **Uninstalling Unbox** leaves every sandbox, its data and the settings in place
- **Stable and beta channel** - switch between them on the page
- **Custom Tabs** - a tab of the Custom Tabs plugin that shows the Unbox page gets Unbox's icon in the azure and gray themes, if its icon field is empty

---

## Installation

### Via Community Applications (recommended)

Search for **Unbox** and click Install.

### Manual

```bash
plugin install https://github.com/kaedinger/unbox/releases/latest/download/unbox.plg
```

Then, under *Utilities → Unbox*:

1. **Settings:** create a share for the sandboxes, or pick one
2. **Add a sandbox:** name, memory, CPUs, LAN exceptions
3. **Install Claude** in its row: a terminal opens; log in and accept the warning there, then close it
4. **Remote Control**, or find the sandbox under its name at claude.ai/code

---

## Configuration Reference

`/boot/config/plugins/unbox/unbox.cfg`, managed by the settings page:

| Key | Default | Description |
|---|---|---|
| `SHARE` | *(empty)* | Share for new sandboxes |
| `IMAGE` | `ghcr.io/kaedinger/unbox-sandbox:latest` | Image for new sandboxes. Not on the settings page |

Customs keeps its custom commands in `customs.json` and the commands approved for good in `customs-approved.json`, in the same folder. Both are managed in the Customs window.

Per sandbox, the container's variables (set by Unbox, also editable on the Docker tab): `SANDBOX_ALLOW`, `SANDBOX_CONTINUE`, `SANDBOX_BLOCK` - see [unbox-sandbox](https://github.com/kaedinger/unbox-sandbox#configuration-reference).

---

## Requirements

- Unraid 7.2.0 or newer (tested with 7.4.1), Docker enabled
- x86_64
- A Claude subscription: Remote Control needs a claude.ai login, an API key isn't enough

---

## Building

`make package` builds the `.txz` the `.plg` installs and updates its hash. Releases are built by CI from tags `YYYY.MM.DD.SECS` (stable, on `main`) and `YYYY.MM.DD.SECS-beta` (on `beta`). Installed betas look for updates on the `channel` branch; the switch at the bottom right of the page moves between the channels, sandboxes and settings stay.

### Checking a release

Every release's package carries a build provenance attestation, signed by GitHub: it says which workflow run built it, from which commit. To check a downloaded package (needs the GitHub CLI):

```bash
gh attestation verify unbox-VERSION-x86_64-1.txz --repo kaedinger/unbox
```

The commit it names is the source to read.

---

## License

GPLv2. Claude Code is Anthropic's and is installed from Anthropic, under Anthropic's terms. Contributions welcome - open an issue or PR on GitHub.

## History

Unbox was built so Claude Code could develop Unraid plugins - [Unspin](https://github.com/kaedinger/unspin) and [Unwake](https://github.com/kaedinger/unwake) among them - unattended, on the server they're for, without being able to touch anything else on it. It was designed and written with Claude Code, and tested on the author's own server.
