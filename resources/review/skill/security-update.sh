#!/bin/sh
# The security updates of a project's Composer packages: the lock file with every
# package that has an advisory moved to a version without one, and nothing else
# changed.
#
#   sh .review/skill/security-update.sh
#
# Composer does the work. Since 2.9 it refuses a version an advisory names, and
# with --minimal-changes it keeps every package at its locked version unless that
# version cannot stay. Together: what is affected moves, the rest stays.
#
# Nothing is installed and nothing of the project runs: no vendor/, no scripts and
# no plugins. The worker reads two files afterwards and nothing else:
#
#   security-update.lock   the lock file Composer wrote
#   security-update.log    what Composer said, for when it could not
#
# Exits with Composer's own code: non-zero when no set of versions without an
# advisory fits the project's composer.json.
set -u

LOCK=security-update.lock
LOG=security-update.log
# Whatever the project has under these names goes first: a link would be written through.
rm -f "$LOCK" "$LOG"

# What was said goes to the worker's log too, once, at the end.
finish() {
  cat "$LOG"
  exit "$1"
}

if [ ! -f composer.json ] || [ ! -f composer.lock ]; then
  echo "No composer.json with a composer.lock; there is nothing to update." > "$LOG"
  finish 4
fi

# The PHP this project runs on, as prepare-review.sh picks it, so Composer solves
# for that version and not for the image's newest.
PROJECT_PHP=$(jq -r '.config.platform.php // .require.php // ""' composer.json 2> /dev/null | grep -oE '[0-9]+\.[0-9]+' | head -1)
if [ -n "$PROJECT_PHP" ] && [ -x "/usr/bin/php${PROJECT_PHP}" ]; then
  if [ "$(id -u)" = "0" ] && update-alternatives --set php "/usr/bin/php${PROJECT_PHP}" > /dev/null 2>&1; then
    :
  elif mkdir -p "$HOME/.tools/bin" && ln -sf "/usr/bin/php${PROJECT_PHP}" "$HOME/.tools/bin/php"; then
    export PATH="$HOME/.tools/bin:$PATH"
  fi
fi

export COMPOSER_HOME="$HOME/.composer"

{
  php --version | head -1
  composer --version --no-plugins 2> /dev/null | head -1
} >> "$LOG"

# Before 2.9 Composer installs a version with an advisory without a word, and the
# update would change nothing.
COMPOSER_VERSION=$(composer --version --no-plugins 2> /dev/null | grep -oE '[0-9]+\.[0-9]+' | head -1)
if [ "${COMPOSER_VERSION%%.*}" -lt 2 ] 2> /dev/null || { [ "${COMPOSER_VERSION%%.*}" = "2" ] && [ "${COMPOSER_VERSION#*.}" -lt 9 ]; } 2> /dev/null; then
  echo "Composer ${COMPOSER_VERSION} does not keep versions with an advisory out; 2.9 or later does. Build the reviewer's image again, or prepare the sandbox again." >> "$LOG"
  finish 3
fi

# Extensions and libraries are the server's, which this image does not mirror; the
# PHP version is checked, as it decides which versions may be picked at all.
composer update --minimal-changes --no-install --no-scripts --no-plugins --no-interaction --no-progress \
  --ignore-platform-req='ext-*' --ignore-platform-req='lib-*' >> "$LOG" 2>&1
STATUS=$?

if [ "$STATUS" -eq 0 ] && [ -f composer.lock ] && [ ! -L composer.lock ]; then
  cp composer.lock "$LOCK"
fi

finish "$STATUS"
