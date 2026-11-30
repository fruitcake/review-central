#!/bin/sh
# The security updates of a project's Composer packages: the lock file with every
# package that has an advisory moved to a version without one, and nothing else
# changed.
#
#   SECURITY_UPDATE_PACKAGES="vendor/one vendor/two" sh .review/skill/security-update.sh
#
# Composer does the work, told which packages by name. Named, a package moves to
# the newest version composer.json allows, which since Composer 2.9 is never one
# an advisory names. With --minimal-changes whatever else they need moves only as
# far as it has to, and every package that is not named stays exactly as it was
# locked: also one that follows a branch, which a full update would move to the
# branch's newest commit. Only where that leaves no way out is every package let
# free to move as far as it must.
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

# The names are the worker's, checked there; here only that there are any, and
# that none reads as an option.
PACKAGES=""
for PACKAGE in ${SECURITY_UPDATE_PACKAGES:-}; do
  case "$PACKAGE" in
    -* | *[!a-z0-9/_.-]*) ;;
    */*) PACKAGES="$PACKAGES $PACKAGE" ;;
  esac
done
if [ -z "$PACKAGES" ]; then
  echo "No package was named to update." >> "$LOG"
  finish 5
fi
echo "Updating:$PACKAGES" >> "$LOG"

# Extensions and libraries are the server's, which this image does not mirror; the
# PHP version is checked, as it decides which versions may be picked at all.
update() {
  # shellcheck disable=SC2086
  composer update $1 --minimal-changes --no-install --no-scripts --no-plugins --no-interaction --no-progress \
    --ignore-platform-req='ext-*' --ignore-platform-req='lib-*' >> "$LOG" 2>&1
}

cp composer.lock "$HOME/security-update.before"
update "$PACKAGES --with-all-dependencies"
STATUS=$?

# Named alone, a package cannot move when another that is locked holds it at the
# affected version: a parent that itself has a release allowing the fix. Composer
# then finds no way out, though there is one. The second try names nothing, so
# every package may move, each only as far as it has to. That is still the least
# change that resolves it. Its cost is that a package following a branch moves to
# the branch's newest commit, which the pull request then lists.
if [ "$STATUS" -ne 0 ] && grep -q 'Your requirements could not be resolved' "$LOG"; then
  cp "$HOME/security-update.before" composer.lock
  {
    echo
    echo "The named packages alone could not move: another locked package holds one of them. Trying again with every package free to move as far as it must."
  } >> "$LOG"
  update ""
  STATUS=$?
fi

if [ "$STATUS" -eq 0 ] && [ -f composer.lock ] && [ ! -L composer.lock ]; then
  cp composer.lock "$LOCK"
fi

finish "$STATUS"
