# Unbox - A sandboxed Claude Code for Unraid

Runs Claude Code in containers on the Unraid server, where it works unattended and without permission prompts, while the LAN and the server stay out of its reach. Unbox creates and manages any number of these sandboxes and, when a task needs it, gives a single sandbox root access to the server - with every action approved in Remote Control.

<table><tr>
<td width="52"><img src="https://raw.githubusercontent.com/kaedinger/unbox-sandbox/main/images/beta.svg" width="48" alt="Beta"></td>
<td><b>New in the beta: <a href="https://github.com/kaedinger/unbox/tree/beta#unbox-customs">Unbox Customs</a> replaces host access.</b> The sandbox never reaches the server. Claude declares commands and files for it, and only what you approve runs.</td>
</tr></table>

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
| `<share>/<name>/backup` | `/backup` | Daily archives of memory, conversations and settings (no login, no keys) |

### Host access

<table><tr>
<td width="52"><img src="https://raw.githubusercontent.com/kaedinger/unbox-sandbox/main/images/beta.svg" width="48" alt="Beta"></td>
<td>In the beta, host access goes through <a href="https://github.com/kaedinger/unbox/tree/beta#unbox-customs">Unbox Customs</a> instead: the firewall stays closed and only what you approve runs. What follows is host access in the stable release.</td>
</tr></table>

Off by default. Switched on for one sandbox, its Claude may `ssh host` and is root on the server, in manual mode: every action needs approval in Remote Control. Switched off, the firewall blocks the server again and Claude is back in bypass mode. Switching restarts only Claude; the conversation continues. Permission rules, hooks and MCP servers then come only from the managed settings (the sandbox's `SANDBOX_HOST_ACCESS_SETTINGS=all` keeps Claude's own). We recommend not turning host access on unless you need it; see [the risks](https://github.com/kaedinger/unbox-sandbox#host-access).

For this, Unraid has to trust the sandbox's own SSH key once: Unbox creates it and shows the line for *Users → root → SSH authorized keys*. Unbox never edits `authorized_keys` itself. The switch runs `host-access.sh` as root on the host. The script ships with Unbox, never comes from an image or the running sandbox, and executes nothing the sandbox could have changed.

---

## Features

- **Several sandboxes** - each with its own name (also its Remote Control name), memory and CPU limits, LAN exceptions and folders
- **Firewalled against the LAN** - set before anything else runs, then locked; LAN exceptions as `IPv4:port` or `IPv4/prefix:port`
- **Image download** - in Unraid's Docker dialog, with progress, when adding a sandbox or from Settings
- **Install Claude** - a terminal window for the first start: install, log in, accept the bypass warning
- **Open Remote Control** - straight to the sandbox's current session
- **Open terminal** - Claude's own terminal in a window, e.g. for `/resume`
- **Conversation switch** - a list per sandbox: choose a conversation and Claude restarts in it, so Remote Control follows
- **Update all** sandboxes to the newest image
- **Claude warnings** - when Claude waits for an answer in its terminal, or Remote Control isn't connected (with **Restart RC**)
- **Host access per sandbox** - root SSH to the server only while switched on, with prompts
- **Edit** - memory and CPUs change live; name, LAN exceptions and the conversation setting recreate the container with the same folders. A sandbox is renamed with its folder
- **Continues after restarts** - optional: after Start/Stop, an image update or a reboot, Claude picks up the last conversation
- **Autostart** - the same switch as on the Docker tab
- **Share setup** - create a share on a pool or the array, or use an existing one that is empty or already holds sandboxes
- **Safe removal** - data is only deleted on request, with a second confirmation, and only in the standard layout; a reminder names the SSH key line to remove from root's keys
- **Last backup** shown per sandbox
- **Uninstalling Unbox** leaves every sandbox, its data and the settings in place
- **Stable and beta channel** - switch between them on the page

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
4. **Open Remote Control**, or find the sandbox under its name at claude.ai/code

---

## Configuration Reference

`/boot/config/plugins/unbox/unbox.cfg`, managed by the settings page:

| Key | Default | Description |
|---|---|---|
| `SHARE` | *(empty)* | Share for new sandboxes |
| `IMAGE` | `ghcr.io/kaedinger/unbox-sandbox:latest` | Image for new sandboxes. Not on the settings page |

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
