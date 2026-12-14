# Security

Thanks for taking the time to look! If you found a vulnerability, please report it privately: **Security → Report a vulnerability** on this repository. Please don't open a public issue for it.

It helps a lot if you include the version, the steps to reproduce and what an attacker could gain.

## What I'm especially glad to hear about

- Ways out of a sandbox: reaching the LAN, the server or other containers past the firewall, or changing the firewall from inside.
- Host access through Customs: Claude reaching the server other than by a declaration, getting something run that wasn't approved, or a declaration showing something different from what then runs or is written.
- Code that runs as root on the server (Unbox, Customs, `host-access.sh`) being made to do something else by files or settings from a sandbox.

## Not covered here

- What Claude does inside its sandbox or on the internet: the sandbox allows both by design.
- What runs on the server after the user approved it.
- Claude Code itself: please report that to Anthropic.

Fixes go into the latest stable release.

Thank you for helping keep Unbox and its sandboxes safe!
