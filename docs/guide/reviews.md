# Reviews, settings and cost

## Settings and instructions

- **Review defaults**, in the sidebar, choose the reviewers in their order with their share, and each reviewer's model and effort, for every repository of the tenant. At its top it says what runs as the form stands: the reviewer, or the reviewers by share, with the model and effort each runs at, and which have no key; a model or effort left empty is **Not set**: the reviewer picks its own, the same way for every pull request, known once a review ran, so it says what the last one used, except for an effort left empty everywhere, which is the platform's default (High for Claude Code, Medium for the others) and says so; *smartest*, *default* and *cheapest* are the Laravel AI SDK's tiers, picked by name (a model is picked from a list: Claude Code's aliases, the provider's *smartest*, *default* or *cheapest*, which follow what the Laravel AI SDK names when the review runs, the models the price list knows, or any name typed), and also the review's language, whether it grades the change against its ticket, Claude Code's extra passes and its advisor, a second check of each finding, and the most a review may cost (**Budget per review**, $10 unless changed). A reviewer can have a monthly budget, in the tenant's currency: once its reviews have cost that much across the tenant it is passed over for the rest of the month. A reviewer with a share of 0 is a fallback: it runs only when none with a share can, the first of the fallbacks in list order. Give the first reviewer a share and a budget and the second a share of 0 to use one until its budget is spent and the other after. A repository can set its own under **Review settings**.
- **Trusted accounts**, on the same page, are the tenant's own people on its hosts: listed by GitHub user name or Bitbucket nickname, or account ID, never by display name, which anyone can copy. A repository can review only their pull requests by itself (see [Pull requests](#pull-requests)), and the `/review` command can be limited to them.
- **Reviews on a push**, under Review defaults, turns off for every repository of the tenant that a push starts a review by itself. A review is then started by a person: from Pull requests, or by commenting `/review` where that is allowed, and questions to the reviewer are still answered. Each repository's own **Reviewed** switch is kept, and counts again once this is on.
- **Starting a review by comment**, on the same page, says who may start one by commenting `/review` on a pull request: anyone who can comment (the default), only the trusted accounts, or nobody. Anyone else gets a reply saying so, and nothing starts. It holds for every repository of the tenant; on one that reviews only the trusted accounts' pull requests, only they can, whatever this says. A review still starts on every push where reviews start by themselves, from **Review a pull request** under Reviews, which posts on the pull request as a push would, and with `php artisan review:start <repository> <branch>`.
- **Pull requests from forks**, on the same page, are not reviewed by themselves unless that is turned on: a fork's code is anyone's, and a review runs it in the sandbox with the tenant's AI key and on its budget. Turned on, a pull request from a fork on GitHub is reviewed on every push and on a comment, as any other; off, it waits under **Pull requests**, and a `/review` comment or a question on one gets a reply saying so. On Bitbucket, which keeps no copy of a fork's branch in the repository, a pull request from a fork is never reviewed by itself; it can be [tried](#trying-a-pull-request) from the diff alone.
- **Instructions** are what the review is told to look for: a method, the defect lenses and a guide per stack. The administrator keeps the defaults; a tenant can copy one and change it for its own repositories. What is saved is what the next review reads.

### Parts of the review

Claude Code, Codex and Pi follow the same instructions, and a review is built from parts besides the reviewer itself. Each is a setting under **Review defaults**, and a repository can set its own under **Review settings**:

| Setting | What it does | When nothing sets it |
|---|---|---|
| OpenCodeReview picks the files | `ocr delegate` says which changed files to review and gives a checklist per file. Off, the reviewer reviews every changed file against the repository's own rules and the stack guide. | On |
| Scan before the review | Added lines are checked for secrets and `composer.lock` against Packagist's advisories, before the reviewer starts. | On |
| Floor guard | Lists every place the change made a check easier to pass, for the reviewer to weigh. | On |
| Extra passes | The reviewer's own review first, for candidates: for Claude Code a session of its own that runs `/code-review` and the review-toolkit agents where the image has them, on a model and budget of its own (`CLAUDE_REVIEW_CANDIDATES_MODEL`, Sonnet, where an agent that names its model keeps it; `CLAUDE_REVIEW_CANDIDATES_BUDGET`, $8; one that runs out still hands over what it found). Every candidate on behaviour, data, money, access or security is checked one by one, and one the review cannot disprove becomes an open question rather than being dropped; the log lists what it set aside, with why; `codex exec review` for Codex. The review then checks what they found like any candidate. Pi has none. | Off for Claude Code, on for Codex |
| Second check | Each new finding that would block is checked once more in a fresh session. Not for Pi. | Off |

OpenCodeReview as the reviewer, and a review from the diff alone, have none of these. Each run records which parts it ran with, under **Run details** and in a comparison, so two setups can be told apart.

### Rules

**Rules** in the sidebar are the team's own rules for its reviews, in plain language. A rule is for every repository, or for one, and can be limited to paths (`app/Http/**`). It is one of two kinds:

- **Check**: the reviewer reports a change that breaks it, citing the rule (R1, R2 and on), at the severity the rule sets or at its own judgement.
- **Not a defect here**: a pattern the reviewer does not report, because the team judged it a false positive or it is how the team works.

The reviewer reads them as `review-rules.md`, after the instructions, with the standing of `REVIEW.md`: they cannot lower the evidence a finding needs. A rule is part of the instructions' version, so changing one has the next push reviewed against it. A rule that is off stays on the list and is not read. A rule limited to paths is read only on a pull request that changes a file it matches, as the repository's own rule files are; it keeps its label (R3 stays R3) when others are left out.

A finding someone in the team marks *Not a problem* or *Factually wrong*, on the review's page or through `settle-findings`, can stop holding the merge without a new review, on the pull request's newest review and as long as nobody marked it *Valid, will fix*. The reviewer first checks it against the code, in a short run in the session of its review, capped as a question is. A finding it agrees to leave becomes *Acknowledged* or *False positive*, as the next review would make it: its thread is resolved, and the review is published again with its tasks and approval; once nothing holds the merge any more, its *AI Review* build status turns green as well, unless another open pull request's review of the same commit failed. Where it does not agree, it says why in the finding's thread, and the finding stays open until the next review. Verdicts given in a row on the page come to one check a minute later; a finding is checked again only after its verdicts change. Nothing is checked or settled once the pull request is closed or pushed to: the next review checks the code as it is. A finding settled this way stays settled when a verdict is taken back afterwards, as one the next review settled: that review reads the thread.

On a review, a finding marked *Not a problem* or *Factually wrong* offers **Make it a rule** (for the tenant's admins): a *Not a defect here* rule for that repository and file, to widen before saving. Everyone in the team reads the rules; its admins write them. **Import CSV** adds many at once: a header row, then a row per rule with `kind` (`check` or `convention`) and `title`, and optionally `body`, `paths` (globs separated by `;`), `severity` and `repository` (`workspace/name`, or empty for every repository). A rule already there with the same kind, title and repository is skipped, as is a row that names an unknown repository or kind, each with its row number.

### By pull request

Under **Review defaults → By pull request** a team can have each pull request classified before its review. A small model, with the AI provider that writes the notes on whose turn, reads the title, the description, the changed files with their size and the diff of the migrations, and calls the pull request **simple**, **normal** or **complex**. It also notes the kind of change and whether it touches the database, breaks what others rely on, matters for security, or has a migration that cannot be undone. Each commit is classified once, so every build of it runs the same.

| Classify each pull request | What happens |
|---|---|
| Off (default) | Nothing is classified. |
| Classify only | The classification and what it would pick show in the run's log and under Run details; the review runs at what is set. |
| Classify, and run at what it picks | The review runs at the effort and model the classification picks. |

A simple or normal pull request runs at **Effort for a pull request** and **Model for a pull request**, High and *smartest* by default; a complex one at **Effort for a complex one** and **Model for a complex one**, Extra high and *smartest* by default. Set a complex one to the same as the others to never run higher. The models are the Laravel AI SDK's tiers *cheapest*, *default* and *smartest*, or each reviewer's own. What it picks replaces every reviewer's effort (Pi's in a trial too), and Claude Code's and Codex's model; OpenCodeReview keeps its model. A review from the diff alone runs at it the same way. A trial that names its own model or effort runs at those. When the classification fails, the review runs at what is set and the log says why. A repository can set each of them for itself under **Review settings**. The summary at the top of Review defaults says what each complexity runs at.

### What holds the merge

A finding holds the merge from a severity on, per category: on Bitbucket it gets a task, on GitHub the review requests changes, and the commit's status is red. **What holds the merge** under Review defaults sets it for the team, and a repository's own Review settings over that, one category at a time. Left empty, a category is the team's, else the platform's:

| Category | The platform's |
|---|---|
| Every category | MEDIUM and HIGH |
| Security | Any severity |
| Tests | HIGH only |
| Maintainability | Never |

A category the platform does not set apart, such as correctness or performance, follows **Every category**. So *HIGH only* there still holds the merge on a security finding of any severity, unless Security is set too. Whatever is set, a finding below confidence 8, one that was there before the change, and, from the third follow-up on, a new one below HIGH never hold the merge. The run's log and its Code Insights report say which threshold it used.

### Follow-up rounds

A review of a pull request after its first is a follow-up: it re-checks the open findings and looks for new ones only in what changed since. So a review, a fix and another review do not go on for ever, the review server holds every follow-up to three rules, whatever the reviewer itself does:

- Once the review says it is **not converging** (the new findings sit in the fixes for the previous ones), only new HIGH and CRITICAL findings are kept. The rest are listed under *Open questions* in the summary, for a person.
- From the **third follow-up** on, a new finding below HIGH is still reported but no longer holds the merge, in later rounds neither.
- After **Follow-up rounds with new findings** (Review defaults, or a repository's own Review settings; five unless set), nothing new is recorded at all. The open findings are still checked, and what the review would add goes under *Open questions*.

Trials are not rounds of a pull request's review and are left alone.

### Budget per pull request

Follow-up rounds limit what a review may add; **Budget per pull request** limits what the reviews of one pull request may cost, in the team's currency. Set it under Review defaults, and a repository can set its own under Review settings. Once the reviews of a pull request have cost it, a push no longer starts one, and the pull request gets one comment saying so. A `/review` comment still starts a review each time. Trials do not count towards it. Empty is no limit.

## What the reviewer reads in the repository

A team writes down how its code works, and what counts as a defect there, in the repository itself. The reviewer reads these files where they exist, and they win over its general rules:

| File | What it is for |
|---|---|
| `CLAUDE.md` or `AGENTS.md` at the root | The codebase's conventions, for any coding agent. One in a subdirectory holds the rules for the files under it, and the nearer one wins. |
| Rule files with globs | One topic per file, with the files it is for in its front matter, in the formats coding agents share: Laravel Boost's `.ai/rules/*.md` and Claude Code's `.claude/rules/**/*.md` (`paths:`), GitHub Copilot's `.github/instructions/*.instructions.md` (`applyTo:`) and Cursor's `.cursor/rules/*.mdc` (`globs:`, or `alwaysApply: true`). The review gives the reviewer every one whose globs match a file the pull request changes, read from the destination branch so a pull request cannot loosen them; one without globs applies to every file. A rule file the pull request itself adds or changes is reviewed as part of it. |
| `REVIEW.md` at the root | Instructions for review only: what to report, at what severity, which paths to leave alone, checks to make on every pull request. Read from the destination branch, so a pull request cannot change the rules it is reviewed against. |
| `.ai/review-conventions.md` | Patterns judged false positives before, one per line, which the reviewer does not report again. A review lists candidates for it under **Suggested convention entries** at the end of its summary, to paste in when a person agrees. |
| `.opencodereview/rule.json` | OpenCodeReview's own rules, read from the destination branch. |

A rule kept in Review Central can be moved into the repository, where every agent tool reads it and it changes without a merge conflict. Ask an assistant with the agent server connected: `review-rules` gives the rules, says how to write each as a Boost rule file (`.ai/rules/<slug>.md` with `paths:`), and with `proposals` also gives rules the team's verdicts on dismissed findings suggest. The assistant writes the files, indexes them (`php artisan boost:index-rules`) and opens a pull request once you agreed.

After each merge, Review Central reads the rule files on the main branch and turns off each of the repository's own rules it finds there, so the review does not read a rule twice. A small model matches them by what they say, so a file needs no reference to the rule. The rule stays listed, turned off, under **In the repository** with the file it was found in; turn it on again to keep it, and later checks leave it on. **Check the repository** on the rules page, or `check-review-rules` from an assistant, runs the check at once. A rule for every repository stays on.

On a Laravel repository the reviewer also gets **REACH**: for each check the change adds or changes (a method named as one, such as `canBook`, `allows` or `moduleAccessError`), the entry points that reach it, and the entry points (controllers, Livewire components, jobs, commands, routes, views) that reach a method of the same class that writes without passing the check. A rule about who may do something has to hold on every path to what it guards, and the path the change never touches is the one a review misses. It is worked out with `git grep` by method name before the review starts, in a few seconds, so it names paths to look at and is never proof by itself. It is on by default; **Reach of a changed check** in the review settings turns it off, and a trial can run with and without it to compare.

With **Code index** on in the review settings (off by default, and one of the parts a trial can turn on), REACH follows the calls instead of the names. Before the review, [Mago](https://mago.carthage.software) analyses the checkout and resolves each call by the type of what it is called on, the way Larastan reads Eloquent: `Lesson::findOrFail()`, a local scope such as `Lesson::active()`, and a relation such as `$group->lessons()` or `$group->lessons` give the model, so `$lesson->pay()` reaches `Lesson::pay` and not every `pay()` there is. A call through a parent class or an interface counts where it can land on the class, and a parent's method that calls a subclass's counts as the subclass's. With the index REACH also lists the models a changed check reads by name (`Group::query()`), and the entry points that add to them without passing the check: through one of their relations (`$group->participants()->attach()`) or with `Group::create()`. That is a way into what the check guards that never calls the class the check is in. A model that more than ten methods add to is named with a count only, as is a check with more than fifteen such entry points. An entry point that a route reaches says that route and whether any of its middleware signs anyone in (`POST /signup/{club}; no middleware that signs anyone in`). The routes are read from the route files, `bootstrap/app.php` and a RouteServiceProvider, and the middleware a controller sets itself, without booting the application: booting it would run the pull request's code beside the AI provider's key. A route the files declare in an unusual way, such as in a loop, is left out. The index also names the calls of a changed method, and of the methods it calls, that can land on more than one implementation of the application's own: a factory that returns one of two classes (`Terminal::for()` giving `CardTerminal` or `CashTerminal`), or an interface or parent class whose method a subclass overrides. A body a class inherits from a parent or a trait counts, the bodies of an interface's implementations are followed on, a call on `$this` counts only the class's own subclasses and never a sibling's, and `parent::` is not counted. The index says which methods are called, not where, so only a method the code calls once is listed: two separate calls of one name on two classes are not one call that runs either. Each is listed with where every implementation is written, at most ten calls, and none with more than six implementations. A reviewer that reads only the first implementation it finds misses the one that behaves differently. The index also names what the change's own guards rely on outside them: for a check that reads rows by a column (`Payment::where('reference', $id)->exists()`), the methods that write that column on that model, with their callers, and the values the check narrows to ("counting only those with `type` = `Payment::ONLINE`"); for a lock with a lifetime (`Cache::lock('pay:'.$id, 30)`), the calls under it that leave the application, such as a payment provider's SDK; and for a counter a success clears (`RateLimiter::clear`), the keys failures are counted in beside it. It is built only when the change touches PHP in `app/`, takes about 20 seconds and 3 GB of memory, and runs `composer install` when the checkout has no `vendor/`. A call on a value whose type is not known is not in the index, so a path can be missing; where the index cannot be built, REACH goes by name as without it.

None of them is needed: without them the reviewer goes by the review instructions and the stack guides alone. They can raise what the reviewer reports, never lower what it needs as evidence or change what it may run.

## A repository's page

Clicking a repository, under **Repositories** or on the overview, opens its page: the figures and charts of the overview for that repository alone over 7, 30 or 90 days, with what it cost and how many findings are left open, its open pull requests with how their last review ended, its latest reviews, the open findings of its merged pull requests, the rules its review reads, and each reviewer that ran there with how often the team accepted what it found. An admin adds a rule for it, and changes its review settings, from the page.

## Pull requests

**Pull requests** lists the open pull requests of the tenant's repositories, as their webhooks told of them: its title, its author, and where its review stands. It fills as webhooks arrive, so a pull request opened before this shows once it changes.

A repository reviews every pull request by itself on a push, unless its settings say otherwise:

- **Review its pull requests** off: nothing starts by itself. Its pull requests are listed, and a tenant member starts a review with **Review**.
- **Whose pull requests are reviewed by themselves** set to the trusted accounts: theirs are reviewed on every push, as before. Anyone else's waits, and so does a pull request from a fork while those are not reviewed by themselves. A waiting pull request shows on its host as an *AI Review* build status in progress, *Waiting for someone in the team to start the review*, which leads here, under the *Waiting for approval* tab. **Approve and review** starts it; the review's own status then replaces the waiting one. A new push waits again.

For a public repository this keeps outside contributors from spending the tenant's AI budget, while the team's own pull requests are reviewed as they are pushed.

### Whose turn

Each pull request says whose turn it is, and what they have to do, read from its reviewers, its newest commits and its AI review:

| The pull request | Whose turn |
| --- | --- |
| is a draft | the author, to mark it ready |
| waits for approval | someone in the team, to start the review |
| is being reviewed by the AI | the AI review |
| has a reviewer's request for changes, with new commits since | that reviewer, to review again |
| has a reviewer's request for changes | the author |
| failed its AI review on its newest commit | the author |
| has no reviewer | nobody yet: assign one |
| has an approval from before its newest commits | that reviewer, to review again |
| has reviewers who have not reviewed | them |
| is approved by every reviewer | the author, to merge |

Where the tenant has an AI provider, a small model also writes it in a sentence or two from the description, the comments, the history and the AI review, and sums up what the pull request changes. Under **Review defaults**, **Notes on whose turn** turns this off for the team, or picks the model: by default the provider's cheapest as the Laravel AI SDK names it, or its default or smartest, or a model by name. It is written once each time the state changes; until then, and when it is off, the rules' own words show. `REVIEW_TURN_NOTES=false` turns it off for the whole installation. The account the review acts as is not counted as a reviewer.

The description always says where the whole pull request stands, and is rewritten by every review. Each review also leaves a comment of its own: the commit it reviewed and the one before, its result and whether that changed, its summary, and which findings it raised, saw resolved and saw come back. Under **Review defaults**, **A comment per review** turns that off for the team; each comment notifies whoever follows the pull request. A review published again, after its findings are settled, does not comment twice.

**With me** lists the pull requests whose turn is yours. It goes by the accounts you connected on your profile (the menu at the top right), and the ones you list there for hosts you did not connect: your Bitbucket nickname or account ID, your GitHub login. They only tell which pull requests are yours and give no access. With none, your name is matched to the name the host shows. A row's details show the reviewers, the summary and the history: opened, pushed, asked to review, approved, changes requested, and each AI review.

The list opens on **Active**: the open pull requests that are not drafts. **Draft** lists the open drafts, and **All open** both. **Merged** and **Declined** list the pull requests closed that way in the last 90 days, with their history; after that they are removed. A declined pull request that is opened again, as GitHub allows, is back among the open ones; a merged one stays merged, also when a delivery from before arrives late.

Approvals and requests for changes reach Review Central through the webhook events listed under [Setting up a tenant](./tenants). `php artisan review:sync-pull-requests` reads every listed pull request from its host again, for those from before and for a delivery that was missed; it runs every night by itself.

### Open findings

When a pull request is merged into the main branch while its last review still had findings open (new or open, and not called *Not a problem* or *Wrong* by anyone in the team), they stay under **Open findings** in the sidebar, per repository. Trials do not count. The list shows each finding with its pull request, file and line, and where it stands:

- **Not checked yet**: kept at the merge.
- **Still there**, **Resolved** or **Unclear**: what the last check said, with its one-sentence reason.
- **Closed**: closed by someone, with why.

Under **Review defaults → Open findings after a merge** a team can have them checked **weekly** or **monthly** (off by default: kept, not checked). A small model, with the AI provider that writes the notes on whose turn, reads each finding's file as it is on the main branch, one request per file, and says whether the problem is still there. A finding whose file is gone is resolved; one without a file is not checked. An admin can also check findings now, all or a selection, and close or reopen them.

## In Claude and other AI assistants

Review Central is also an MCP server, so an AI assistant can read and act on the reviews as you. It has two addresses:

- **`/mcp/agent`**, for a coding agent in a checkout, such as Claude Code: the open pull requests and whose turn each is; the ticket the change is for, read from the tenant's ticket sources as the review reads it, with the screenshots and files on it (Asana, Jira, and the images in a GitHub issue), which the agent can look at; the review's instructions with the team's rules, to review a change the way the pull request's review will before it is pushed; a pull request's newest review with its findings and whether it merges into its destination (with the conflicting files on Bitbucket), the team's verdicts and the replies in each finding's thread; the open findings of the files it touches. It can ask the reviewer about a finding, settle a review's findings in one go (your verdict on each with why, and a reply in the finding's thread where the review should hear it, as you once you connected your [Bitbucket](./tenants#replying-on-bitbucket-as-yourself) or [GitHub](./tenants#replying-and-signing-in-with-github) account, else signed with your name), open the pull request under your name and rewrite the description of one of yours ([Opening pull requests as yourself](./tenants#opening-pull-requests-as-yourself)), start the review again without a push, and, for an admin, add a rule and settle the open findings backlog: have findings checked against the main branch once their fix is there, or close them with a reason.
- **`/mcp/user`**, for a chat, such as Claude: your tenants and repositories, the open pull requests and whose turn each is, and the same tickets, reviews, findings and rules. The list of open pull requests, which `/mcp/agent` has too, narrows to those waiting for you or opened by you, to repositories by part of their name, to those never reviewed or without a review of their newest commit, and by when they last changed or were opened (a date, or something like `7 days ago`).
- **`/mcp/admin`**, for a platform admin only, in a chat: how the reviews of every tenant did, to make them better. `review-stats` sums up a period by reviewer, model and effort, tenant, repository, version of the instructions, complexity, week, or the findings' category, severity or confidence: what the reviews cost (failed attempts apart), what they found, how those findings ended (fixed, acknowledged, false positive, still open) and what people said of them, with the reasons, and from those the precision, fix rate, dismissal rate and cost per fixed finding. `judged-findings` lists the findings themselves, such as those dismissed as a nitpick; `review-rounds` the pull requests that took the most reviews, with the chains of findings that follow up on each other; `review-ratings` the ratings, lowest first. It only reads what Review Central stored, and calls no Git host.

Add it with its address, and the assistant signs you in on Review Central's own page. Both addresses are also under **In Claude and other AI assistants** on your profile, ready to copy:

```sh
claude mcp add --transport http review-central https://review.example.com/mcp/agent
```

The name, `review-central` here, is what the profile tells people to give the server, and an agent's tools are called by it (`mcp__review-central__…`). An administrator sets it under **MCP server name** in Admin → Settings, so someone connected to two installations can tell them apart; without one it is the app's name as a slug.

It does no more than your account may: only your tenants' repositories, and rules and the open findings backlog only where you are an admin. Starting a review costs what a review costs, and the assistant is told to ask you first.

An assistant registers itself under a name of its own choosing, so the consent screen also shows where access goes: a web address such as `claude.ai`, or an app on your own computer. Only these may be signed in to: Claude (`claude.ai`, `claude.com`, the `claude://` scheme), ChatGPT (`chatgpt.com`), VS Code (`vscode.dev`, `insiders.vscode.dev`, `vscode://`, `vscode-insiders://`), Cursor (`cursor://`), and any client on the same computer through `http://localhost` or `http://127.0.0.1`, such as Claude Code. An administrator adds others under **Extra MCP redirect domains** in Admin → Settings, or with `MCP_REDIRECT_DOMAINS` in the [configuration](./configuration).

## A security review of a branch

**Security review**, under Reviews, has the reviewer read a whole branch for security problems as it stands, rather than one pull request's change: pick the repository and the branch, such as the default one. Nothing is posted; the report shows under the *Security* view. It reads far more than a pull request's review, so it takes longer and costs more. It needs a runner that reads the code, a Cloudflare sandbox or Docker, and an Anthropic connection, since Claude Code is its reviewer. Its model and effort are set with `SECURITY_REVIEW_MODEL` and the variables beside it in the [configuration](./configuration).

The same review of a Laravel application can be run in a developer's own session as the agent skill `laravel-security-review`, which `/mcp/agent` serves by the MCP skills extension: Claude Code loads it from the server, as `/review-central:laravel-security-review` or when asked for a security review, with the same method and Laravel guide as a security review of a branch, so an edit of the security review's prompt reaches it within minutes. It reads the code, the routes and `composer audit`, touches no environment and changes nothing, and reports in the chat. It needs a Claude Code that loads skills from MCP servers (2.1.331 or later).

## Custom security audits

**Security audits**, in the sidebar, are for one issue at a time, such as a CVE in a package your projects use, and only the tenant's admins see them. Write one with a title and, under **What to look for**, the issue in your own words: the CVE, the package and the versions with a fix (or that there is none yet), how it works, which code makes it exploitable and what protects against it, and a link to the advisory.

**Run the audit** on the audit's page runs it on the repositories you pick, or on every repository of the tenant at once. Each repository gets a security review of its own that looks for this issue alone, on its main branch as its host names it (or as git reads the remote's default, for a plain git connection) unless you name another branch. A run keeps the audit's title and text as they were when it was started: an edit counts for later runs. It checks whether the installed version is affected, reads the guards in the framework's own code rather than from memory, follows each unguarded path to whether it is reachable in production and whether the result comes back to the attacker, and ends its summary with whether a hotfix is needed now. The runs show on the audit's page, one row per repository (**Fix needed**, **No fix needed now**, **To check by hand** where it found nothing but left something it could not settle from the code, such as a setting in production, or **Nothing found**; whether the repository is affected at all is the first line of the run's summary), and under the *Security* view with the other security reviews. A run costs about what a security review does, with the same budget and model.

**Make a fix**, on a run with findings, has Claude fix what it found, within a budget: it adds the guards that are missing and updates the dependency where a fixed version fits `composer.json`. It works on a copy of the branch without its git directory, and its change comes back as a patch that is checked as Claude's security updates are (nothing the host runs with the repository's secrets, no links or submodules, none of its own credentials), applied to a clone no sandbox touched, and opened as a **draft** pull request on `review-central/security-audit-<audit>-<run>`, a branch of Review Central's own per run, so a fix for another branch of the same repository is a pull request of its own. A binary file is refused too, since its contents cannot be checked. Asked again, the fix replaces what is on that branch, in the same pull request, while it is a draft; once someone marks it ready for review it is left as it is. Where Claude finds no fix within reason, such as a finding that does not hold, the row says why. The connection's token needs write access to the repository's contents, and the tenant needs an Anthropic connection.

## Security advisories on Composer packages

A source control connection can have the `composer.lock` on the main branch of each of its repositories checked against Packagist's advisories every night, as `composer audit --locked` would: **Security advisories on Composer packages**, in the connection's settings under **Source control**. It is the connection's, since its token reads the lock files and pushes the updates. An advisory published today then shows up for a repository nobody pushed to. It is off until set, and has two levels:

- **Check, and list what is affected.** The repository's page lists each advisory with its package, version and severity, and the list of repositories counts them. Nothing is written to the host by itself.
- **Check, and open a pull request with the updates.** As above, and one pull request per repository holds the fix.

The connection's level is the default for each of its repositories. A repository can say otherwise for itself, under its **Edit → Security advisories on Composer packages**: **Off**, which audits it no longer and leaves it out of the counts, or either of the two levels, so one repository of a connection that only checks can have its pull requests opened, and one of a connection that opens them can be checked only. Left empty it follows its connection, also when that changes. A connection that has the audit off decides for all of its repositories: none of them is audited, whatever it says for itself.

Where a repository is only checked, an admin can still ask for the pull request once: **Create pull request**, on the repository's page, when the main branch is affected and the connection may write to the host. The lock file is audited again first, and the pull request is kept up like any other while it is open. Once it is merged or closed that request is over: a later advisory is listed, and opens no pull request until someone asks again.

**Check for advisories now**, in a repository's menu in the list and on its page, does the same at once, reading what the followed repositories published again rather than what was kept,, and tries again what came to nothing before. `php artisan review:audit-dependencies` queues the check for every repository of the connections that have it on; the scheduler runs it every night.

The card on the repository's page has a **Log** of the last update: the PHP and Composer it ran with, what Composer said on each try and, where Claude was asked, what it did and cost. It is open and followed while the update runs, and kept as long as reviews' logs are.

The audits and the updates wait on a queue of their own, `security`, which one process works: they go one after another, and no review waits behind them. Horizon runs that process by itself. Without Horizon, add the queue to the worker that runs the reviews: `php artisan queue:work --queue=reviews,security,default`.

### What production runs

A fix on the main branch helps nobody until it is deployed. Where the host says which commit production runs, and that commit has another `composer.lock` than the main branch, the audit checks that lock file too. The repository's page then lists both: what affects the main branch, and what affects production, with the commit that is live and when it was deployed. An advisory that only production still has reads *resolved on the main branch, not deployed yet*. When both have the same lock file the page says so in a line, and lists it once. When the host will not show the lock file of the commit that is live, the page says that too: it keeps what was last found for that commit, and claims neither that it matches the main branch nor that it differs.

This reads Bitbucket's deployments, which Bitbucket Pipelines records for a step with a `deployment`. The live environment is the first one of the type Production that the repository uses. When another one is live, such as the second of two production environments or one of another type, choose it under the repository's **Edit → Production environment**. The commit that counts is the last deployment there that finished successfully. The token needs the `pipeline` scope to read this; without it, and for a repository that deploys another way or on another host, the main branch alone is audited.

The pull request with the updates is always made from the main branch, whatever production runs.

The pull requests with the updates and with the [security rules](#security-rules) are not reviewed by themselves while they change nothing but `composer.json` and `composer.lock`: they are listed under **Pull requests**, where **Review** reviews one, as a `/review` comment does. Once someone pushes another file to the branch, every push is reviewed as on any pull request.

### Advisories Packagist does not have yet

Packagist learns of an advisory once GitHub has reviewed it into its advisory database. That can take days after a package's maintainers published it on their own repository, with the release that fixes it. An administrator can have the audit read those too: **Admin → Settings → Security advisories**, with the GitHub repositories to follow, one per line, such as `filamentphp/filament`. One repository covers every package it holds. It holds for every tenant, since the advisories are public.

What a followed repository published counts beside Packagist's, for the versions it names. Once Packagist has the same advisory, by its GHSA number or its CVE, it counts once. The pull request with the updates takes these in as well: Composer is told the versions they name, as it is for Packagist's.

GitHub answers sixty requests an hour without a token, and an answer is kept for six hours (`REVIEW_ADVISORIES_CACHE_MINUTES`), so a night's audits ask each repository once. With many repositories, set `REVIEW_ADVISORIES_GITHUB_TOKEN`: a token without any scope is enough for public repositories. When GitHub does not answer, the audit stops and is tried again, and what was found before stays: an advisory that dropped out for a night would read as resolved.

### The pull request with the updates

Composer makes it, in the sandbox a review runs in: `composer update --minimal-changes` for the affected packages by name, direct or not. For the time of the update the versions each advisory names are added to `composer.json` as conflicts, so Composer keeps and picks none of them, whether it knows the advisory itself or not. Each package moves to the newest version `composer.json` allows, and what it needs moves only as far as it has to. Afterwards `composer.json` is the project's own again, and the lock file gets that file's hash, worked out by Composer's own code without solving anything again. Every other package stays exactly as it was locked, also one that follows a branch such as `dev-main`: a full update would move that to the branch's newest commit. Where naming them leaves no way out, because another locked package holds one at the affected version and has a release of its own that allows the fix, Composer tries once more with every package free to move as far as it must. A package that follows a branch may then move to another commit, and the pull request says so. Nothing is installed and no script or plugin of the project runs. Only `composer.lock` changes, except where Claude made the update, below.

There is one pull request at a time, on the branch `review-central/security-updates`, which is Review Central's own and overwritten each time:

| What happens | What becomes of the pull request |
|---|---|
| An advisory affects the main branch | Opened, with the packages that move and the advisories that resolves. |
| A new advisory comes in, or the lock file on the main branch changes | Built again from the main branch and pushed over the branch, so the same pull request has the new updates and no conflict. |
| It is merged, or the main branch gets the fix another way | Nothing is affected any more. Still open, it is closed with a comment. |
| Someone closes it without a merge | Left closed, until the lock file or the advisories change. |
| The connection or the repository turns the pull requests off, or down to checking only | Still open, it is closed at the next audit, unless an admin asked for this one. |
| An admin asked for it on a repository that is only checked, and it is merged or closed | Nothing more: no other is opened until someone asks again. |
| No version without the advisory fits `composer.json` | None is opened, and one that is open is closed. The repository's page says so, with Composer's own explanation of what holds it back. Where the repository asks Claude, Claude makes the update instead, as a draft. |

The repository's page always says which of these it is: a pull request that is open, with its link, that no update is possible and why, or that it could not be made, such as with a token that may not push. What could not be made for a reason that is not the project's, such as a registry that did not answer, closes nothing and is tried again by the next audit. The pull request is reviewed like any other.

### When Composer finds no update: asking Claude

A repository can have Claude make the update Composer could not: **When Composer finds no update, ask Claude**, for every repository of the team under **Review defaults → Security updates**, off by default, and per repository under its **Edit**, where *As the team* follows that default and *Yes* or *No* overrides it. Where no version without the advisory fits `composer.json`, Claude raises the constraints that hold the package back, no further than the fix needs, has Composer write the lock file, and reads what changed in the packages' own code and upgrade notes to change the project's code where the new versions need it.

- It runs in the same sandbox, with the team's own Anthropic connection and nothing else of the team's, within a budget (`REVIEW_SECURITY_UPDATES_AGENT_BUDGET`, five dollars by default). Nothing of the project runs: Composer only through a script that adds `--no-scripts --no-plugins`, no tests, no web.
- Its change comes back as a patch. The worker refuses one that touches what the host runs with the repository's secrets (`.github/`, `bitbucket-pipelines.yml`, `.gitlab-ci.yml` and the like), a symbolic link, or that leaves no lock file. It applies the rest in its own clone, checks the advisories on the lock file again, and pushes from there.
- The result is a **draft** pull request, with what Claude did, what to check before merging, and what it cost. An open pull request of Composer's on the branch is closed first. It is reviewed like any other, and the project's CI runs on it as on any branch.
- Claude is asked once for the same advisories, also where it gave up: the repository's page says why. A draft of its that is open stays as it is. Trying again on the repository's page asks it again.

It needs:

- **A runner that reads the code**, a Cloudflare sandbox or Docker, with Composer 2.9 or later in it. An image or a sandbox snapshot from before that says so on the repository's page: build the image again, or prepare the sandbox again.
- **A token that may write the repository's contents.** On GitHub that is read and write access to **Contents**, for a token and for the GitHub App alike. A Bitbucket access token that may write pull requests may push already. A connection set to keep its reviews in Review Central opens no pull request.
- **An address for the commit**, to have the host show it under the token's own account: **Commit email** on the source control connection. For a Bitbucket access token that is the address ending in `@bots.bitbucket.org` on the token's page. Without it the installation's address is used (`REVIEW_SECURITY_UPDATES_EMAIL`), and the push works all the same.
- **A branch nobody else pushes to.** A rule on the host that forbids a force push to `review-central/*` stops the second build.

The token pushes from the worker, never from the sandbox: Composer runs on a copy of the checkout without its git directory, and the worker takes the lock file it wrote and commits that in a clone no sandbox touched. A project with packages from a private repository cannot be updated this way yet, as the sandbox has no credentials for it, and its page says that no update is possible.

On GitHub the review cannot approve this pull request, since the token's own account opened it; its comments are posted as usual.

## Security rules

A team can ask every one of its repositories to set some of Composer's own safeguards in its `composer.json` (`config.policy`, Composer 2.10 and later), and the PHP version Composer resolves for: **Review defaults → Security rules**, for an admin. Each is off until set:

| Rule | What composer.json has to do |
| --- | --- |
| **Cooldown in days** | Set `policy.cooldown.period` to at least that many days, and not turn its blocking off. Composer then takes a new version only once it is out that long, so a hijacked release that is pulled again within that time never gets in. The cooldown needs Composer 2.11; an older Composer leaves it unread. |
| **Malware blocking stays on** | Not turn `policy.malware` off. Composer blocks versions flagged as malware unless told otherwise. |
| **Advisory blocking stays on** | Not turn `policy.advisories` off, nor the older `audit.block-insecure` where the policy says nothing. |
| **The PHP version is set** | Set `platform.php`. Composer then resolves for that version, not for whichever PHP runs it, so an update picks the same packages on every machine. The [security updates](#security-advisories-on-composer-packages) and the review run on that version too; without it they take the lowest version `require.php` allows, which can be older than the locked packages need. |

`"policy": false` turns every policy off, and so breaks each rule. Every night, with the audit of the lock files, `composer.json` on each main branch of the team is read from the host, nothing run, and what it does not set is kept. That happens whether the connection audits advisories or not. When the rules change, every repository of the team is checked again at once. A repository without `composer.json` has nothing to set.

A repository's page then has a **Security rules** card that lists what is not met, with **Check now** and, for an admin, **Create pull request**. Once the rules change, the card says the repository is being checked again instead of showing what was found for the old rules.

**Create pull request** clones the main branch and sets what the rules ask for under `config` in `composer.json`. It keeps the rest of the file and its indentation, and pushes `review-central/security-rules`, then opens a pull request or updates the open one:

- A policy the team does not ask for stays as it was. Where `"policy": false` turned everything off, the policies the team does not ask for are turned off by name.
- A cooldown that is already long enough keeps its period.
- Advisory blocking that the older `audit.block-insecure` turned off is turned on there, so the exceptions listed under `audit` still count.
- The PHP version it sets is the lowest that `require.php` and every package in `composer.lock` accept, such as `8.4.1` where a locked package needs `>=8.4.1`: no package changes. Raise it to what production runs. Where no version fits them all, no pull request is opened.
- Composer counts the platform, and 2.11 the policies, in the content-hash of `composer.lock`, so a lock file that git tracks and that was up to date gets the new hash in the same commit. A new PHP version also goes under `platform-overrides` in the lock file, which `composer install` reads, as `composer update --lock` writes it. No package changes. A lock file that was out of date already, or that Composer would write differently, is left as it is, and the pull request says to run `composer update --lock` on its branch.
- Where writing `composer.json` again would change anything else, such as a number too large for PHP to keep exactly, no pull request is opened.

Nothing is opened by itself. Pushing needs the same token rights as the pull request with the updates. The `security-audit` tool lists what a repository does not set under `security_rules`.

## Reviews and cost

![The overview of a tenant](/screenshots/overview.png)

![The list of reviews](/screenshots/reviews.png)

A tenant's panel opens on **Overview**: what needs attention (a repository that cannot start, high findings left open, runs that failed), the period's figures, reviews per day, findings by category, how findings ended and the repositories. **Reviews** lists the runs under the views *Needs action*, *Queued or running*, *Did not finish*, *Skipped or waiting*, *Trials* and *Security*, **Questions** lists what was asked with `@review` and what each answer cost, and a review's own page shows every run on its pull request, the findings and what the run cost. Cost is what the reviewer reported, or an estimate from its tokens and the price list when it reported none.

*Findings accepted* counts what people said of the findings: on a review's own page, where each finding takes *Valid, will fix*, *Not a problem* or *Factually wrong*, and on the rating page. Only a valid finding counts as accepted. It says nothing until findings are answered. A finding called *Not a problem* or *Factually wrong* takes a reason as well: *Nitpick*, *Out of scope*, *Intended*, *Handled elsewhere*, *Misread the code*, *Duplicate* or *Other*.

*How findings ended*, under the categories, counts each finding of the period by the last status a review of its pull request reported for it: *Fixed*, *Acknowledged*, *False positive*, *Still open*, *Code changed* when the code it was about is gone, or *Not reported again* when the reviewer could no longer establish it on unchanged code. Trials and reviews that failed to publish do not count. The review sets these from what it sees, whatever way people answered: a reply on the pull request, a resolved thread, a fix. Below it, the reasons people gave for the findings they dismissed. On a review's page, each finding shows who dismissed it, why, and their note.

On a repository, **Readiness** checks now whether it can be reviewed: that the connection can read it, that an AI provider is connected, that its runner is turned on, and whether the webhook ever delivered.

The admin panel opens on **Platform**: every tenant with its connections, repositories, reviews and the month's cost against its **monthly budget**, which is set on the tenant and stops nothing. A tenant reads its costs in US dollars or in euros, also set on the tenant, and its budget is in that currency. Its **time zone**, set there too and taken from the platform's settings (`UTC` unless changed), is the one its times are shown in and its days are counted in. A review is costed in dollars; euros are converted on the page at the latest reference rate of the European Central Bank (`review:sync-exchange-rates`), so a past month reads at today's rate. Below it, **Capacity** says whether the installation has room: how long container reviews wait for a worker and how long they take, how often every worker is busy, and the server's processor, memory and disk. Its advice names what to raise: `REVIEW_CONTAINER_PROCESSES` when reviews wait and the server has room, the server itself when it has not. Processor and memory advice for Docker counts only while a repository still reviews on Docker, and only the load while reviews ran there. For Cloudflare sandboxes it advises a size, with a button that switches to it: memory from every review, processor per size from the reviews on that size, never a size that was short of processor before, and after a change it waits for five reviews on the new size. A table per sandbox size shows what each step of the review took on average and for nine in ten, its most memory and how long it waited for a processor, with what a review took and cost in the sandbox. The figures come from a sample the scheduler takes each minute (`review:sample-capacity`), kept for 30 days, so they are empty until the scheduler runs.

## Trying a pull request

**Try without posting** on the list of reviews takes the address of a Bitbucket or GitHub pull request and reviews it without posting anything: no comment, no build status, no task. It is for comparing reviewers, models, efforts and instruction drafts on the same work, and the runs appear under the view *Trials*.

- The pull request may be merged already. It is then reviewed as it went in, against the destination branch as it was before the merge. One that was merged by fast-forward is refused, and one merged by rebase is reviewed on its last commit only: neither leaves a commit that says where the pull request began. A declined one is refused.
- Its repository need not be set up. It is added with *Review its pull requests* turned off, so nothing but a trial, or a review someone asks for with a `/review` comment, runs on it until someone turns that on. The workspace does need a source control connection, except a public GitHub repository.
- *Review as though nobody had* leaves out the comments and earlier findings on the pull request, and the summary an earlier review wrote into its description, so two runs start from the same place. Off, the run follows up on what is there.
- It runs on the runner picked in its form, whatever the repository itself uses.

### Comparing setups

On a review of a pull request, **Compare with** (for the tenant's admins) adds a row for each setup to try: runner, reviewer, model (picked from the same list as under Review defaults, or typed), effort and the [parts of the review](#parts-of-the-review), each on, off or as the repository has it, up to ten. *Plain review* turns every part off: the reviewer with the review's instructions and nothing else, to see what the parts add. Each row starts a trial at the commit the review read, even when the pull request has moved on since, so every setup reads the same code; with *At this review's commit* off, it reviews the pull request as it is now. An earlier commit is always reviewed as though nobody had, on Docker or a Cloudflare sandbox, and only while the pull request is open. **Comparisons** in the sidebar shows them side by side with the review it started from, labelled A, B, C and on: each one's outcome, cost, time and findings. A setup that cannot be tried says why, and the others still run. **Add setups** on the comparison adds more later; an analysis made before keeps to the reviews it read until it is run again. **Leave out** on a column moves it to the end, faded: it is not waited for, analysed or scored until **Bring back**.

Once every review has ended, **Analyse** has one model, picked with its AI provider (a Laravel AI tier or a model by name; the provider's smartest when none), read the pull request's diff, at the comparison's commit when it has one, and every review's findings. It groups the findings that are about the same issue, says of each whether it holds, is a false positive or cannot be settled from the diff, and which reviews raised it. Each column then shows how many of its findings hold, how many are false positives or unclear, and how many issues that hold it missed. The analysis is one request with the whole diff, and its cost shows with it.

Each published review links to a page where anyone who can read the pull request can rate it.
