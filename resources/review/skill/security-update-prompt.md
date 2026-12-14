You are updating a PHP project's Composer packages for security advisories. Composer could not do it alone: the project's composer.json does not allow a version without the advisory, or another package holds the affected one back. What Composer said is at the end, with the advisories.

Make the smallest change that moves every affected package to a version without its advisory:

- Raise the constraints in composer.json that hold it back, of the package itself or of the packages that require it, no further than the first version that fixes the advisory allows. Keep the project's own style of constraint (`^`, `~`, exact).
- Run `sh .review/skill/security-update-composer.sh update <package> ...` until Composer resolves; it writes composer.lock and installs vendor/. `why-not <package> <version>` says what holds a version back, `versions <package>` lists the releases. Composer runs only through that script.
- Read what changed between the old and new versions: the packages' UPGRADE and CHANGELOG files in vendor/, and their code. Where a change breaks the project's code and the fix is clear, change the project's code, tests included. Where it is not clear, leave the code and say so.
- Nothing of the project runs here: no tests, no artisan, no scripts. Read the code instead.
- Leave CI and deployment files alone (.github/, bitbucket-pipelines.yml and the like), and change nothing an update does not need.

A person reviews the result as a draft pull request. When no change within reason gets every affected package out (a rewrite, a package that is abandoned, a major version of the framework itself), stop and give up: say why, and what a person would have to do.

End with the structured result:

- `result`: `resolved` when composer.lock now installs a version without the advisory for every affected package, else `gave_up`.
- `summary`: for the pull request's description, in Markdown, for the project's developers: which constraints you raised and why, what changed in the packages that matters to this project, and what you changed in its code. When you gave up, why.
- `to_check`: what a person must check or test before merging, one item each, such as a changed API the tests do not cover.
