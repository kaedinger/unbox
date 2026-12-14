## Unbox - A Sandboxed Claude Code for Unraid

![Beta](https://raw.githubusercontent.com/kaedinger/unbox-sandbox/main/images/beta.svg) **New on the beta channel: Unbox Customs replaces host access.**
What changes, and how to try it: [the announcement](https://forums.unraid.net/topic/201489-plugin-unbox-a-sandboxed-claude-code-for-unraid/#findComment-1644131).

Unbox runs Claude Code in containers on your Unraid server, where it works unattended and without permission prompts, while your LAN and your server stay out of its reach. You can have as many of these sandboxes as you like, and when a task needs it, give a single one root access to the server - with every action approved by you (please read [the risks](https://github.com/kaedinger/unbox-sandbox#host-access) first).

This thread covers the plugin and its container image, [unbox-sandbox](https://github.com/kaedinger/unbox-sandbox).

### Why

Claude Code is most useful when it can work for hours without asking before every command. On your server, that's exactly what you don't want: anything it can reach, it could change. Unbox draws the line at the container: inside, Claude may do anything; outside, nothing - unless you switch it on.

### How It Works

Each sandbox is a container from the unbox-sandbox image. On every start, it

- sets a firewall in its own network: the internet is open, private ranges (your LAN, this server) are blocked, except DNS and the exceptions you list (e.g. your Git server),
- drops the capability to change those rules, for good,
- starts Claude Code as an unprivileged user, in bypass mode, with Remote Control.

There's no root and no sudo inside. Claude installs its own tools into its home folder.

Unbox creates every sandbox from a Docker template, so it's a normal container on the Docker tab too. Each one gets a folder in a share of your choice: `home` (Claude Code, login, memory, conversations), `workspace` (projects) and `backup` (daily archives of memory, conversations and settings, without login or keys).

#### Host access

Off by default. Switched on for one sandbox, its Claude may `ssh host` and is root on the server - in manual mode, so every action needs your approval in Remote Control. Switched off, the firewall blocks the server again and Claude is back in bypass mode. Switching restarts only Claude; the conversation continues.

**Please read [the risks](https://github.com/kaedinger/unbox-sandbox#host-access) in the README before you switch it on.**

Unraid has to trust the sandbox's SSH key once: Unbox creates it and shows the line for *Users → root → SSH authorized keys*. Unbox never edits `authorized_keys` itself. The switch runs a script as root on the host; it ships with Unbox and never runs anything the sandbox could have changed.

### Features

- **Several sandboxes** - each with its own name (also its Remote Control name), memory and CPU limits, LAN exceptions and folders
- **Image download** - in Unraid's Docker dialog, with progress, when adding a sandbox or from Settings
- **Install Claude** - a terminal window for the first start: install, log in, accept the bypass warning
- **Open Remote Control** - straight to the sandbox's current session
- **Open terminal** - Claude's own terminal in a window, e.g. for `/resume`
- **Conversation switch** - a list per sandbox: choose a conversation and Claude restarts in it, so Remote Control follows
- **Update all** sandboxes to the newest image
- **Claude warnings** - when Claude waits for an answer in its terminal, or Remote Control isn't connected (with **Restart RC**)
- **Host access per sandbox** - root SSH only while switched on, with prompts
- **Edit** - memory and CPUs change live; name, LAN exceptions and the conversation setting recreate the container with the same folders. Renaming moves the folder too
- **Continues after restarts** - optional: after Start/Stop, an image update or a reboot, Claude picks up the last conversation
- **Share setup** - create a share on a pool or the array, or use one that is empty or already holds sandboxes
- **Safe removal** - data is only deleted on request, with a second confirmation
- **Uninstalling Unbox** leaves every sandbox and its data in place
- **Stable and beta channel** - switch between them on the page

### Screenshots

Sandboxes, adding a sandbox, settings:

![Unbox](https://raw.githubusercontent.com/kaedinger/unbox/main/images/scr_main.png)

A sandbox's details: limits, LAN exceptions, autostart, last backup:

![A sandbox's details](https://raw.githubusercontent.com/kaedinger/unbox/main/images/scr_details.png)

The conversation switch: choose a conversation and Claude restarts in it, so Remote Control follows:

![The conversation switch](https://raw.githubusercontent.com/kaedinger/unbox/main/images/scr_conversations.png)

Inside a sandbox: the LAN is blocked, the internet is open, no root, no sudo:

![Inside a sandbox: LAN blocked, internet open, no root](https://raw.githubusercontent.com/kaedinger/unbox-sandbox/main/images/scr_terminal.png)

Claude Code in a sandbox, in bypass mode, explaining its own rules:

![Claude Code in a sandbox, in bypass mode](https://raw.githubusercontent.com/kaedinger/unbox-sandbox/main/images/scr_claude.png)

### Installation

**Via Community Applications (recommended):** search for **Unbox** and click Install.

**Manual:**

```
plugin install https://github.com/kaedinger/unbox/releases/latest/download/unbox.plg
```

Then, under *Utilities → Unbox*: set up a share, add a sandbox, click **Install Claude** in its row, log in and accept the warning in the terminal window, close it. Open the sandbox with **Open Remote Control**, or under its name at claude.ai/code.

### Requirements

- Unraid 7.2.0 or newer (tested with 7.4.1), Docker enabled
- A Claude subscription: Remote Control needs a claude.ai login, an API key isn't enough

### Links

- **GitHub (plugin):** https://github.com/kaedinger/unbox
- **GitHub (image):** https://github.com/kaedinger/unbox-sandbox
- **Issues / feature requests:** https://github.com/kaedinger/unbox/issues
- **License:** GPLv2. Claude Code itself is Anthropic's and is installed from Anthropic.

### AI disclaimer / History

Unbox was built so Claude Code could develop my other plugins - [Unspin](https://github.com/kaedinger/unspin) and [Unwake](https://github.com/kaedinger/unwake) among them - unattended, on the server they're for, without being able to touch anything else on it. Unbox itself was designed and written with Claude Code, and tested on my own server.

<sub>Current stable version when this post was written: 2026.12.08.38110</sub>
