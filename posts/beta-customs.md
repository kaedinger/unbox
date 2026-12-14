## ![Beta](https://raw.githubusercontent.com/kaedinger/unbox-sandbox/main/images/beta.svg) New on the beta channel: Unbox Customs replaces host access

This is the biggest change to Unbox so far, and it changes how Claude works with your server. Host access is gone. Its replacement is **Unbox Customs**, and it's now on the beta channel.

### What changes

Until now, a sandbox that needed the server got **host access**: its Claude could `ssh host` as root, the firewall let it through, and Claude switched to manual mode so you approved each action in Remote Control. That worked, but it had two weak spots (see [the risks](https://github.com/kaedinger/unbox-sandbox#host-access)):

- What the prompt showed wasn't necessarily what ran. Claude could replace the programs and scripts a command used inside its own sandbox.
- Files that reached the server could carry code you didn't see.

**With Customs, the sandbox never reaches the server.** Instead, Claude *declares* what it wants done there: a command to run, a file to write, or a file or folder to fetch. Each declaration waits in the Customs window on your Unraid page until you approve or refuse it. Only what you approve runs, as root, on the server. The firewall stays closed, there's no SSH key, and Claude stays in bypass mode and keeps working while it waits for your decision.

### Why it's better

- **You see what actually runs.** Commands run on the server without a shell, with the server's own `PATH` and a fixed environment, so nothing in the sandbox can swap the program behind a name. Scripts are shown in full, whether given as code (`bash -c`, `php -r`) or as the program itself. Characters outside plain ASCII are marked.
- **You see what files do.** Writing a file shows you a diff against the file on the server, or the whole file if it's new. For an archive or package, you see its listing, every file in it compared with the server, and its `doinst.sh`. A `.plg` lists its download URLs. Exactly what you reviewed is written.
- **One place for every decision.** Declarations appear in the Customs window, not as prompts in Remote Control, so they work the same whether you use Remote Control or the terminal. Unraid notifies you when Claude declares something while the window is closed, or when a declaration has waited a while.
- **Fewer clicks for what you trust.** Write your own *custom commands* with checked parameters, e.g. "the last N lines of a log in /var/log", and let them run without asking. You write custom commands in an extensive editor, with help on every key next to it. They're shared by all sandboxes, and a command can be limited to some of them. Claude sees them as soon as you save. Or approve one exact command *for good*: it runs again without asking for as long as nothing about it changes. Claude can also declare several things at once as a batch, and you still decide each one.
- **Per sandbox, closed by default.** *Allow* and *Deny* on each sandbox's row open and close Customs. A reboot closes it too.
- **Everything is logged** in `/var/log/unbox-customs.log`.

Customs can't judge for you what an approved program or package does once it runs. That's still your call, but now you make it based on what really runs.

### Screenshots

The Customs window with a command, a file change and a batch waiting for a decision:

![Declarations waiting in the Customs window](https://raw.githubusercontent.com/kaedinger/unbox/beta/images/scr_customs1.png)

A file change: Claude's version of a user script, as a diff against the file on the server:

![A file change as a diff](https://raw.githubusercontent.com/kaedinger/unbox/beta/images/scr_customs2.png)

The custom commands, with help on every key:

![The custom commands editor](https://raw.githubusercontent.com/kaedinger/unbox/beta/images/scr_customs_editor.png)

### What happens when you update

1. Host access is switched off in every sandbox where it was on. Claude restarts in bypass mode and continues its conversation.
2. If root still trusts a sandbox's SSH key, its row says **Root still trusts this sandbox's SSH key** and shows the end of the key's line. Delete that line in *Users → root → SSH authorized keys*. Unbox never edits that file itself, so the hint stays until you do.
3. Unbox puts the `customs` helper into every running sandbox. It also puts the Customs rules into Claude's own `CLAUDE.md`, in place of the host access bullets.
4. If Claude is running when its rules change, a **Restart to apply update** button appears. It restarts Claude in the same conversation.

No sandbox has to be recreated, and your data and conversations stay as they are.

### Without the plugin

Customs is part of Unbox, not of the image, and the unbox-sandbox image is unchanged. If you run the image on its own from the Docker tab, there's no Customs: the server stays out of reach, and host access still works by hand as described in the image's README.

If you uninstall Unbox, Customs closes for every sandbox. The sandboxes keep running with their data, Claude's `CLAUDE.md` gets its old bullets back, and host access stays off.

### Trying it

To try it, use the channel switch at the bottom right of the Unbox page to move to the beta channel.

Customs is new code that runs as root, so please try it carefully and tell me what you find: here in the thread, or as an [issue](https://github.com/kaedinger/unbox/issues). Security issues go to **Security → Report a vulnerability** on GitHub, please.
