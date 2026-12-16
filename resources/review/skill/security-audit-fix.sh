#!/bin/sh
# The fix of a custom security audit's findings, made by Claude: the project's
# code where a guard is missing, and the dependency where a fixed version fits.
# Claude Code, headless, within a budget.
#
#   SECURITY_AUDIT_FIX_BUDGET=5 sh .review/skill/security-audit-fix.sh
#
# The worker hands it three files: security-audit.issue.md, the issue as the team
# described it, security-audit.report.json, what the audit found, and
# security-audit.tracked, the paths git tracks in the clone, NUL-separated, also
# those an ignore rule names now. Composer
# runs only through security-update-composer.sh, without the project's scripts or
# plugins, and nothing of the project runs.
#
# The worker reads three files afterwards and nothing else:
#
#   security-audit.result      resolved, gave_up or failed
#   security-audit.patch       what changed, as a git diff, when resolved
#   security-audit.agent.json  Claude's result, summary and what to check, with its cost
#
# The patch is checked and applied by the worker, in a clone no sandbox touched.
set -u

HERE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
PATCH=security-audit.patch
RESULT=security-audit.result
OUT=security-audit.agent.json
LOG=security-audit.log
TRANSCRIPT=security-audit.transcript.jsonl
# Whatever the project has under these names goes first: a link would be written through.
rm -f "$PATCH" "$RESULT" "$OUT" "$LOG" "$TRANSCRIPT"

finish() {
  echo "$2" > "$RESULT"
  cat "$LOG"
  exit "$1"
}

if [ ! -s security-audit.issue.md ] || [ ! -s security-audit.report.json ]; then
  echo "The worker handed over no issue or report; there is nothing to fix." > "$LOG"
  finish 4 failed
fi

# The PHP this project runs on, as security-update.sh picks it.
if [ -f composer.json ]; then
  PROJECT_PHP=$(jq -r '.config.platform.php // .require.php // ""' composer.json 2> /dev/null | grep -oE '[0-9]+\.[0-9]+' | head -1)
  if [ -n "$PROJECT_PHP" ] && [ -x "/usr/bin/php${PROJECT_PHP}" ]; then
    if [ "$(id -u)" = "0" ] && update-alternatives --set php "/usr/bin/php${PROJECT_PHP}" > /dev/null 2>&1; then
      :
    elif mkdir -p "$HOME/.tools/bin" && ln -sf "/usr/bin/php${PROJECT_PHP}" "$HOME/.tools/bin/php"; then
      export PATH="$HOME/.tools/bin:$PATH"
    fi
  fi
fi
export COMPOSER_HOME="$HOME/.composer"

# The project as it came, to diff against at the end: what git tracks in the
# clone also where an ignore rule names it, so a change to it is in the patch,
# and composer.json and its lock file. The worker's files are no part of it, nor
# what the reviewer's environment moves out of the way below.
track() {
  if [ -s security-audit.tracked ] && [ ! -L security-audit.tracked ]; then
    xargs -0 git add -f -- < security-audit.tracked || return 1
  fi
  { [ ! -f composer.json ] || git add -f -- composer.json; } && { [ ! -f composer.lock ] || git add -f -- composer.lock; }
}
if ! { git init -q . && mkdir -p .git/info && printf '%s\n' '/.review/' '/security-audit.*' >> .git/info/exclude \
  && git add -A && track \
  && git -c user.name=base -c user.email=base@localhost -c commit.gpgsign=false commit -qm base; } >> "$LOG" 2>&1; then
  echo "The checkout could not be recorded to compare with afterwards." >> "$LOG"
  finish 3 failed
fi

. "$HERE/reviewer-env.sh"
# The project's own settings for the CLI are not Claude's here: see reviewer-env.sh.
{ reviewer_drop_project_settings && reviewer_hide_claude_skills; } >> "$LOG" 2>&1 || finish 3 failed

VALID_BEFORE=1
if [ -f composer.json ] && [ -f composer.lock ]; then
  sh "$HERE/security-update-composer.sh" validate > /dev/null 2>&1
  VALID_BEFORE=$?
fi

CLAUDE="$HOME/.local/bin/claude"
[ -x "$CLAUDE" ] || CLAUDE=$(command -v claude 2> /dev/null) || CLAUDE=""
if [ -z "$CLAUDE" ]; then
  curl -fsSL https://claude.ai/install.sh | bash >> "$LOG" 2>&1
  CLAUDE="$HOME/.local/bin/claude"
fi
if [ ! -x "$CLAUDE" ]; then
  echo "Claude Code is not installed." >> "$LOG"
  finish 3 failed
fi

PROMPT=$(mktemp)
{
  cat "$HERE/security-audit-fix-prompt.md"
  printf '\n## The issue\n\n'
  cat security-audit.issue.md
  printf '\n\n## The audit'"'"'s report\n\n```json\n'
  cat security-audit.report.json
  printf '\n```\n'
} > "$PROMPT"

BUDGET=${SECURITY_AUDIT_FIX_BUDGET:-5}
MODEL=${SECURITY_AUDIT_FIX_MODEL:-}
echo "Claude Code $("$CLAUDE" --version 2> /dev/null), at most \$$BUDGET." >> "$LOG"

# Only what the settings allow, and nothing is asked: a tool they do not name is refused.
# shellcheck disable=SC2046
env $(reviewer_env 'ANTHROPIC_API_KEY|ANTHROPIC_BASE_URL|CLAUDE_CODE_[A-Z0-9_]+|CLAUDE_CONFIG_DIR') \
  CLAUDE_CODE_DISABLE_BACKGROUND_TASKS=1 CLAUDE_CODE_DISABLE_ADVISOR_TOOL=1 "$CLAUDE" -p \
  --settings "$HERE/security-update-claude.json" \
  ${MODEL:+--model "$MODEL"} \
  --permission-mode dontAsk \
  --mcp-config '{"mcpServers":{}}' \
  --strict-mcp-config \
  --output-format stream-json \
  --verbose \
  --max-budget-usd "$BUDGET" \
  --json-schema "$(cat "$HERE/security-update-agent.schema.json")" \
  < "$PROMPT" > "$TRANSCRIPT" 2>> "$LOG"
CLAUDE_EXIT=$?
rm -f "$PROMPT"

# Claude's result with what it cost; an empty result where it ended without one.
jq -cs '[.[] | select(.type == "result")] | last // {} | {output: (.structured_output // null), cost: (.total_cost_usd // null), ended: (.subtype // null)}' \
  "$TRANSCRIPT" > "$OUT" 2>> "$LOG" || echo '{}' > "$OUT"
jq -r '"Claude ended: \(.ended // "without a result"), $\(.cost // "?")."' "$OUT" >> "$LOG" 2> /dev/null

# Gave up only where Claude said so in its result; ended any other way, the log says why.
ANSWER=$(jq -r '.output.result // ""' "$OUT" 2> /dev/null)
if [ "$ANSWER" = "gave_up" ]; then
  finish 0 gave_up
fi
if [ "$ANSWER" != "resolved" ]; then
  echo "Claude Code ended without a result (exit $CLAUDE_EXIT)." >> "$LOG"
  tail -c 4000 "$TRANSCRIPT" >> "$LOG" 2> /dev/null
  finish 1 failed
fi

# Composer's word on the lock file, where it had one it found valid before.
if [ "$VALID_BEFORE" -eq 0 ] && ! sh "$HERE/security-update-composer.sh" validate >> "$LOG" 2>&1; then
  echo "Composer does not find the lock file valid for composer.json, which it did before." >> "$LOG"
  finish 1 failed
fi

# What changed, vendor/ and node_modules/ aside where the project tracks them:
# the worker applies this. composer.json and composer.lock also where an ignore
# rule names them.
if ! { git add -A && { [ ! -f composer.json ] || git add -f -- composer.json; } && { [ ! -f composer.lock ] || git add -f -- composer.lock; } \
  && git diff --cached --binary HEAD -- . ':(exclude)vendor' ':(exclude)node_modules' > "$PATCH"; } 2>> "$LOG"; then
  finish 1 failed
fi
if [ -s "$PATCH" ]; then
  finish 0 resolved
fi
echo "Claude said it was resolved, but changed nothing." >> "$LOG"
finish 1 failed
