#!/bin/sh
# A security update that Composer alone could not make, made by Claude: it raises
# the constraints in composer.json that hold an affected package back, has
# Composer write the lock file, and changes the project's code where the new
# versions need it. Claude Code, headless, within a budget.
#
#   SECURITY_UPDATE_BUDGET=5 sh .review/skill/security-update-agent.sh
#
# The worker hands it two files: security-update.advisories.json, the advisories
# that affect the lock file, and security-update.said, what Composer said when it
# found no way out. Composer runs only through security-update-composer.sh,
# without the project's scripts or plugins, and nothing of the project runs.
#
# The worker reads three files afterwards and nothing else:
#
#   security-update.result   resolved, gave_up or failed
#   security-update.patch    what changed, as a git diff, when resolved
#   security-update.agent.json  Claude's result, summary and what to check, with its cost
#
# The patch is checked and applied by the worker, in a clone no sandbox touched.
set -u

HERE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
PATCH=security-update.patch
RESULT=security-update.result
OUT=security-update.agent.json
LOG=security-update.log
TRANSCRIPT=security-update.transcript.jsonl
# Whatever the project has under these names goes first: a link would be written through.
rm -f "$PATCH" "$RESULT" "$OUT" "$LOG" "$TRANSCRIPT"

# What is written to the log is printed as it is written, for the worker's log of
# the update to follow, where GNU tail can follow this script; else all of it at the end.
: > "$LOG"
# The follower follows a stand-in that ends when this script does: tail then
# prints the rest of the log, to its end, before it stops itself.
FOLLOWED=
if tail --version 2> /dev/null | grep -q GNU; then
  sleep 86400 &
  HOLD=$!
  trap 'kill "$HOLD" 2> /dev/null' EXIT
  tail --pid="$HOLD" -s 0.2 -n +1 -f "$LOG" 2> /dev/null &
  FOLLOWED=$!
fi

# How it ended, for the worker, once the follower printed all of the log: the
# sandbox ends with this script.
finish() {
  echo "$2" > "$RESULT"
  if [ -n "$FOLLOWED" ]; then
    kill "$HOLD" 2> /dev/null
    wait "$FOLLOWED" 2> /dev/null
  else
    cat "$LOG"
  fi
  exit "$1"
}

if [ ! -f composer.json ] || [ ! -f composer.lock ]; then
  echo "No composer.json with a composer.lock; there is nothing to update." > "$LOG"
  finish 4 failed
fi

# The PHP this project runs on, as security-update.sh picks it.
PROJECT_PHP=$(jq -r '.config.platform.php // .require.php // ""' composer.json 2> /dev/null | grep -oE '[0-9]+\.[0-9]+' | head -1)
if [ -n "$PROJECT_PHP" ] && [ -x "/usr/bin/php${PROJECT_PHP}" ]; then
  if [ "$(id -u)" = "0" ] && update-alternatives --set php "/usr/bin/php${PROJECT_PHP}" > /dev/null 2>&1; then
    :
  elif mkdir -p "$HOME/.tools/bin" && ln -sf "/usr/bin/php${PROJECT_PHP}" "$HOME/.tools/bin/php"; then
    export PATH="$HOME/.tools/bin:$PATH"
  fi
fi
export COMPOSER_HOME="$HOME/.composer"

# The project as it came, to diff against at the end, composer.json and its lock
# file also where an ignore rule names them. The worker's files are no part of it,
# nor what the reviewer's environment moves out of the way below.
if ! { git init -q . && mkdir -p .git/info && printf '%s\n' '/.review/' '/security-update.*' >> .git/info/exclude \
  && git add -A && git add -f -- composer.json composer.lock && git -c user.name=base -c user.email=base@localhost -c commit.gpgsign=false commit -qm base; } >> "$LOG" 2>&1; then
  echo "The checkout could not be recorded to compare with afterwards." >> "$LOG"
  finish 3 failed
fi

. "$HERE/reviewer-env.sh"
# The project's own settings for the CLI are not Claude's here: see reviewer-env.sh.
{ reviewer_drop_project_settings && reviewer_hide_claude_skills; } >> "$LOG" 2>&1 || finish 3 failed

sh "$HERE/security-update-composer.sh" validate > /dev/null 2>&1
VALID_BEFORE=$?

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
  cat "$HERE/security-update-prompt.md"
  printf '\n## The advisories\n\n```json\n'
  cat security-update.advisories.json 2> /dev/null
  printf '\n```\n\n## What Composer said\n\n```\n'
  tail -c 20000 security-update.said 2> /dev/null
  printf '\n```\n'
} > "$PROMPT"

BUDGET=${SECURITY_UPDATE_BUDGET:-5}
MODEL=${SECURITY_UPDATE_MODEL:-}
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
  < "$PROMPT" 2>> "$LOG" | tee "$TRANSCRIPT" | jq -r --unbuffered '
    # What Claude does, as it does it: its text, and each tool call on a line of its own.
    if .type == "system" and .subtype == "init" then "Claude Code \(.claude_code_version // "?") started on \(.model)."
    elif .type == "assistant" and .parent_tool_use_id == null then
      .message.content[]?
      | if .type == "text" then "\n" + .text + "\n"
        elif .type == "tool_use" then "    -> \(.name) " + (.input.command // .input.file_path // .input.pattern // .input.description // "" | tostring | gsub("\\s+"; " ") | .[0:160])
        else empty end
    else empty end' 2> /dev/null
rm -f "$PROMPT"

# Claude's result with what it cost; an empty result where it ended without one.
jq -cs '[.[] | select(.type == "result")] | last // {} | {output: (.structured_output // null), cost: (.total_cost_usd // null), ended: (.subtype // null)}' \
  "$TRANSCRIPT" > "$OUT" 2>> "$LOG" || echo '{}' > "$OUT"
jq -r '"Claude ended: \(.ended // "without a result"), $\(.cost // "?")."' "$OUT" >> "$LOG" 2> /dev/null

if [ "$(jq -r '.output.result // ""' "$OUT" 2> /dev/null)" != "resolved" ]; then
  finish 0 gave_up
fi

# Composer's word on the lock file it wrote, where it had one before.
if [ "$VALID_BEFORE" -eq 0 ] && ! sh "$HERE/security-update-composer.sh" validate >> "$LOG" 2>&1; then
  echo "Composer does not find the lock file valid for composer.json, which it did before." >> "$LOG"
  finish 1 failed
fi

# What changed, vendor/ aside where the project tracks it: the worker applies this.
# composer.json and composer.lock also where an ignore rule names them.
if ! { git add -A && git add -f -- composer.json composer.lock && git diff --cached --binary HEAD -- . ':(exclude)vendor' > "$PATCH"; } 2>> "$LOG"; then
  finish 1 failed
fi
if ! git diff --cached --quiet HEAD -- composer.lock 2> /dev/null; then
  finish 0 resolved
fi
echo "Claude said it was resolved, but composer.lock did not change." >> "$LOG"
finish 1 failed
