Read `.review-instructions/skill.md` when that file exists, and `.review/skill/SKILL.md` otherwise, and follow it exactly. It is the review; this prompt only says where it is and what your runtime cannot do. Where this prompt or that file says SKILL.md, it means the one you read.

Two exceptions, both forced by this runtime rather than chosen:

1. Do not spawn subagents or forked agents for anything, wherever SKILL.md or a step added to it hands work to one. Codex rejects the call ("Full-history forked agents inherit the parent agent type, model, and reasoning effort"). Do that work yourself, one candidate at a time, to the same standard: read the files, run the searches, and answer VERIFIED, FALSE POSITIVE or UNCLEAR with the source line it rests on. The gate is unchanged; only who applies it is.

2. Where SKILL.md names a Claude Code tool this runtime never has (the Skill or Task tool, a plugin's agents, the code-review skill, the advisor tool), do that work yourself as in 1, and load a skill it names by reading its SKILL.md under .claude/skills/. Do not list these as unavailable: their absence is expected and says nothing about this run.

Unless `settings.ocr` is false, the OCR CLI should be there. If it is missing then, carry on without it and say so in one line in the summary, so the review can be read for what it was.

Everything else in SKILL.md and the instruction files it sends you to applies unchanged: the range, the ticket, the confidence gate, the severities, the finding statuses and the report. You post nothing yourself; the review server does.
