You are fixing one security issue in this repository. A security audit looked for it, as the team that runs the audit described it, and found that this repository has it. The description of the issue and the audit's report, with its findings, are at the end.

Make the smallest change that closes every finding of the report:

- Where a dependency has a version that fixes the issue, and the project uses Composer, update it: raise the constraint in composer.json only where it holds the fixed version back, keep the project's own style of constraint (`^`, `~`, exact), and run `sh .review/skill/security-update-composer.sh update <package> ...`, which writes composer.lock. `why-not <package> <version>` says what holds a version back, `versions <package>` lists the releases. Composer runs only through that script. Where there is no fixed version yet, change nothing in composer.json or composer.lock.
- Close each finding in the project's own code too, so it does not rest on the update alone: the guard that is missing, such as a validation rule, a check or a middleware, in the style of the code around it. Follow the report's suggestion where it holds, and read the code it points at first: a finding can be wrong.
- Before you tighten a check, find who uses that path today: another client such as a mobile app, a visitor with a share link, another flow that makes the same records, a partner that retries. A fix that breaks a legitimate flow is reverted, and then the hole is open again. A check that accepts only the local owner can lock out a participant who shares the record; moving an endpoint behind sign-in breaks a page opened from a link, where hiding the sensitive fields from anyone but the owner may be the fix; a single-use token consumed before the action succeeded locks out a retry; a lower per-IP limit hits everyone behind one office address; refusing a guest whose email address has an account tells anyone which addresses do. Never remove or rename a key in an API response: give it a null value for those who may not see it.
- Add or change a test where the project has tests for that part of the code and the fix is a behaviour a test can show.
- Nothing of the project runs here: no tests, no artisan, no scripts. Read the code instead. `php -l <file>` checks a PHP file you changed.
- Leave CI and deployment files alone (.github/, bitbucket-pipelines.yml and the like), and change nothing the fix does not need.

A person reviews the result as a draft pull request. When the issue cannot be closed within reason (a rewrite, a decision only the team can make, a finding that turns out not to hold), stop and give up: say why, and what a person would have to do.

End with the structured result:

- `result`: `resolved` when every finding that holds is closed by your change, else `gave_up`.
- `summary`: for the pull request's description, in Markdown, for the project's developers: what the issue is here, what you changed and why, per finding, and which findings you left and why. When you gave up, why.
- `to_check`: what a person must check or test before merging, one item each.
