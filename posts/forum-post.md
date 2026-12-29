## Unbox - A Sandboxed Claude Code for Unraid

Unbox runs Claude Code in containers on your Unraid server, where it works unattended and without permission prompts, while your LAN and your server stay out of its reach. You can have as many of these sandboxes as you like. When a task needs the server, Claude declares what it wants done there, and nothing runs until you approve it in Unbox Customs.

This thread covers the plugin and its container image, [unbox-sandbox](https://github.com/kaedinger/unbox-sandbox).

### Why

Claude Code is most useful when it can work for hours without asking before every command. On your server, that's exactly what you don't want: anything it can reach, it could change. Unbox draws the line at the container: inside, Claude may do anything; outside, only what you approve.

### How It Works

Each sandbox is a container from the unbox-sandbox image. On every start, it

- sets a firewall in its own network: the internet is open, private ranges (your LAN, this server) are blocked, except DNS and the exceptions you list (e.g. your Git server),
- drops the capability to change those rules, for good,
- starts Claude Code as an unprivileged user, in bypass mode, with Remote Control.

There's no root and no sudo inside. Claude installs its own tools into its home folder.

Unbox creates every sandbox from a Docker template, so it's a normal container on the Docker tab too. Each one gets a folder in a share of your choice: `home` (Claude Code, login, memory, conversations), `workspace` (projects) and `backup` (daily archives of memory, conversations and settings; optionally also secrets and the workspace).

#### Unbox Customs

Customs is the only way from a sandbox to the server. Claude *declares* what it wants done there: a command to run, a file to write, or a file or folder to fetch. Each declaration waits in the Customs window until you approve or refuse it. What you approve runs as root on the server, without a shell, and nothing else does. The firewall stays closed, the sandbox has no SSH key, and Claude stays in bypass mode while it waits.

- **Per sandbox, closed by default.** *Open* and *Close* in the sandbox's row; a reboot closes it too.
- **You see what runs.** Scripts in full, file changes as a diff, archive and package contents compared with the server, a `.plg`'s download URLs, paths that may hold secrets, characters outside plain ASCII.
- **Fewer clicks for what you trust.** Custom commands with checked parameters (e.g. *the last N lines of a log in /var/log*), written in an editor with help on every key; each asks every time or runs without asking. Single commands can be approved for good. Batches declare several things at once.
- **Notifications** while the Customs window is closed, and a log of every declaration and decision in `/var/log/unbox-customs.log`.

Customs shows you exactly what will run. What an approved program, script or package then does on the server is still yours to judge. Details are in [the README](https://github.com/kaedinger/unbox#unbox-customs).

**Coming from host access:** updating Unbox switches SSH host access off in every sandbox where it was on. A sandbox whose SSH key root still trusts says so and names the line to delete in *Users → root → SSH authorized keys*.

### Features

- **Several sandboxes** - each with its own name (also its Remote Control name), memory and CPU limits, LAN exceptions and folders
- **Image download** - in Unraid's Docker dialog, with progress, when adding a sandbox or from Settings
- **Install Claude** - a terminal window for the first start: install, log in, accept the bypass warning
- **Remote Control** - straight to the sandbox's current session
- **Terminal** - Claude's own terminal in a window, e.g. for `/resume`
- **Unbox Customs** - Claude declares commands and files for the server; you approve or refuse each one, and only approved ones run
- **Conversation switch** - a list per sandbox: choose a conversation and Claude restarts in it, so Remote Control follows
- **Update all** sandboxes to the newest image
- **Claude warnings** - when Claude waits for an answer in its terminal, Remote Control isn't connected (with **Restart RC**), or Claude is logged out or its login ends within 3 days (with **Log in** on the Unbox page)
- **Restart to apply update** - when Claude's rules changed or a Claude Code update is installed, it restarts in the same conversation
- **Edit** - memory and CPUs change live; name, LAN exceptions and the conversation setting recreate the container with the same folders. Renaming moves the folder too
- **Continues after restarts** - optional: after Start/Stop, an image update or a reboot, Claude picks up the last conversation
- **Backups per sandbox** - daily, optionally with secrets and the workspace, as many kept as you like
- **Share setup** - create a share on a pool or the array, or use one that is empty or already holds sandboxes
- **Safe removal** - data is only deleted on request, with a second confirmation
- **Uninstalling Unbox** leaves every sandbox and its data in place
- **Stable and beta channel** - switch between them on the page

### Screenshots

Sandboxes, adding a sandbox, settings:

![Unbox](https://raw.githubusercontent.com/kaedinger/unbox/main/images/scr_main.png)

The Customs window: declarations waiting for a decision, and the ones decided:

![The Customs window](https://raw.githubusercontent.com/kaedinger/unbox/main/images/scr_customs1.png)

A file Claude wants to write, as a diff against the file on the server:

![A file declaration with its diff](https://raw.githubusercontent.com/kaedinger/unbox/main/images/scr_customs2.png)

The custom command editor, with help on every key:

![The custom command editor](https://raw.githubusercontent.com/kaedinger/unbox/main/images/scr_customs_editor.png)

A sandbox's details: limits, LAN exceptions, autostart, backup:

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

Then, under *Utilities → Unbox*: set up a share, add a sandbox, click **Install Claude** in its row, log in and accept the warning in the terminal window, close it. Open the sandbox with **Remote Control**, or under its name at claude.ai/code.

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

<sub>Current stable version when this post was written: 2026.12.29.46613</sub>
