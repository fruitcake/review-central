#!/bin/sh
# Starts review-runner in its container, from the environment alone: no connect,
# no setup, no crontab.
#
#   REVIEW_CENTRAL_URL, REVIEW_CENTRAL_TOKEN   the server, and the token an admin got
#                                              for this machine under Local runners
#   CLAUDE_CODE_OAUTH_TOKEN                    Claude's login: `claude setup-token` on
#                                              the account that pays (or ANTHROPIC_API_KEY)
#   REVIEW_RUNNER_GIT_CREDENTIALS              optional: how git reads the repositories over
#                                              HTTPS, one https://user:token@host per line
#                                              or space. Without it, git clones over SSH
#                                              with a key in /home/reviewer/.ssh.
#
# Every other REVIEW_RUNNER_ setting of the script works here as well.
set -eu

: "${REVIEW_CENTRAL_URL:?Set REVIEW_CENTRAL_URL to the address of Review Central.}"
: "${REVIEW_CENTRAL_TOKEN:?Set REVIEW_CENTRAL_TOKEN to the token of this machine, from Local runners.}"

if [ -n "${REVIEW_RUNNER_GIT_CREDENTIALS:-}" ]; then
  ( umask 077; printf '%s\n' "$REVIEW_RUNNER_GIT_CREDENTIALS" | tr ' ' '\n' | sed '/^$/d' > "$HOME/.git-credentials" )
  git config --global credential.helper store
  export REVIEW_RUNNER_CLONE="${REVIEW_RUNNER_CLONE:-https}"
fi

[ $# -gt 0 ] || set -- watch
exec review-runner "$@"
