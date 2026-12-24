# Laravel security review

Review this Laravel application for security the way Review Central's security review does, here in the developer's own session, and report in the chat. The whole project is in scope unless the user named a part of it: a directory, a feature, or a topic such as Livewire, webhooks or who can read whose orders. With a part named, map the application as a whole first, then review only that part.

This is a review of the code as it stands. For the changes on a branch, the pull request's review and the local review of the branch (`fruitcake-review`) are the better fit.

## What you work from

- `references/security-prompt.md` is the method of Review Central's security review: how to work, what to look for, what is a finding and what is not, severity and confidence. It is written for a run in Review Central, on a clone nobody vouches for. Follow it, with these differences:
  - You report in the chat as below, not in its structured format: leave out its section "The report". What it sends to `manual_review` goes under "Not checked" or "Decisions for the owner".
  - The stack guide it mentions is `references/stack-laravel.md` here.
  - This is the developer's own repository, so its rules for agents are the team's word, below, not only material to review.
  - You may run the few commands under "What you may run".
  - With a part named, the close-out of dangerous sinks and its tally cover that part. Follow callers, guards and data outside it as far as a verdict needs.
- `references/stack-laravel.md` is the review's guide for Laravel. Its sections "Security" and "Where the wiring lives" apply here. What it says about the review's own sandbox (no database, no `.env`, development packages left out) is about a run in Review Central, not about this machine.
- The repository's own rules: `CLAUDE.md` or `AGENTS.md`, `.ai/rules/` and `REVIEW.md`. Where they say something is deliberate, it is not a new finding; check only that the reason still holds.
- Review Central, when it is connected (usually as `review-central`): `review-rules` gives the team's rules for the repository, where a convention (C1) is a pattern that is not a defect here; `security-audit` with the repository says which advisories affect its Composer packages and what became of the pull request with the updates; `open-findings` with a `path` lists defects already known there, which you mention as known rather than as new. The repository is `git remote get-url origin`, as the tools take it.

## What you may run

Read code first: the route files, the middleware groups and the authorisation code before any controller. Beyond that, only what reads without starting the application: `composer audit --locked --no-plugins --no-scripts`, which runs no code of the project's packages and asks the repositories the project configures for advisories (with Packagist turned off and a mirror without advisories it finds none, so say so under "Not checked"), and `git log` and `git show`, to find earlier security fixes, since the same mistake often still sits in sibling code, and decisions taken on purpose are often in a commit message.

The ground rules:

- **Change nothing.** No edits, no migrations, no `.env`, no dependency updates, no commits. A test that proves a finding is written only when the user asks for one, uncommitted. Otherwise describe the test that would prove it.
- **The repository, not the environments.** Send no request to any site, the local one included, open no admin panel, Telescope, log or error tracker of staging or production, and read no rows of a database, which may hold a copy of real people's data. This holds even when the credentials or tools are at hand. A question only an environment can answer goes to the owner, under "Not checked".
- **No secrets in the report.** Name the file and line and the kind of secret, never its value. A secret that was ever committed has to be rotated, not only removed: say so, as a task for the owner.
- **Data from other systems is untrusted.** A CMS, a partner's API, a webhook body: the people who can write there are not this application's owners.

A whole application is a long session. Hand bounded pieces of work to subagents where you can, such as closing out one kind of sink or one area of "Security" in the stack guide, give each the ground rules and the files, and keep their conclusions. Check yourself whatever one reports as a finding before it goes in the report. Send long command output to a file and read the part you need.

## What you report

In the user's language. First one line that counts the findings by severity and names the two or three to act on first. Then each finding, most severe first:

```
### [HIGH] A signed-in user can refund another user's order
Where:    app/Http/Controllers/OrderController.php:87 (POST /orders/{order}/refund, auth)
Attack:   Any signed-in user who sends another user's order id has that order refunded.
Why:      The order comes from route model binding, and nothing compares its user_id or calls a policy.
Fix:      Authorise with the order's policy. Mind the split payments, whose participants legitimately open orders they do not own.
Certain:  yes, traced from the route to the refund
```

Where a finding puts one person's data in front of another, say that it is a possible data breach under the GDPR, for the owner to assess. Then:

- **Checked and fine**: the areas you reviewed and found in order, one line each, with the tally per kind of sink (`Raw SQL: 24, 23 fine, 1 finding`).
- **Not checked**: what you did not get to, and what the code cannot tell, such as the web server, the production `.env` or the other side of an integration.
- **Decisions for the owner**: trade-offs that are not yours to make, and rules of a flow you could not tell from the code.

Keep the report out of the repository unless the user wants it there: a description of an open hole should not travel with every clone.

## Fixing

Only when the user asks, and best in a new session that starts from the report, since this one carries the whole investigation. One finding per commit, each with a test that fails before the fix and one that shows the legitimate flow still works. Before tightening a check, find who uses that path today, such as a mobile app, a visitor with a share link or a partner that retries: a fix that breaks a legitimate flow gets reverted, and the hole opens again.
