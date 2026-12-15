#!/bin/sh
# The security updates of a project's Composer packages: the lock file with every
# package that has an advisory moved to a version without one, and nothing else
# changed.
#
#   SECURITY_UPDATE_PACKAGES="vendor/one vendor/two" sh .review/skill/security-update.sh
#
# Composer does the work, and is told two things by the worker.
#
# Which versions are affected, in security-update.conflicts.json: a package with
# the versions an advisory names. They go into composer.json as conflicts for the
# time of the update, so Composer cannot keep or pick one, whether it knows the
# advisory itself or not: Packagist has one only days after its maintainers
# published it. composer.json is put back afterwards, and the lock file gets the
# hash of that composer.json.
#
# Which packages to move, by name. Named, a package moves to the newest version
# composer.json allows, and with --minimal-changes whatever else it needs moves
# only as far as it has to. Every package that is not named stays exactly as it
# was locked: also one that follows a branch, which a full update would move to
# the branch's newest commit. Where that leaves no way out, as when a locked
# package holds an affected one at its version and has a release of its own that
# allows the fix, a second try names nothing, and every package may move as far
# as it must.
#
# Nothing is installed and nothing of the project runs: no vendor/, no scripts and
# no plugins. The worker reads three files afterwards and nothing else:
#
#   security-update.result   resolved, unresolvable or failed: how the last try ended
#   security-update.lock     the lock file Composer wrote, when it resolved
#   security-update.log      what Composer said
#
# The lock file is only handed over when `composer validate` finds it valid for
# the project's own composer.json, unless it did not before the update either.
#
# unresolvable is Composer's own word that no set of versions fits, said of the
# last try alone: a registry that did not answer after an earlier try found no
# way out is failed, and is tried again.
set -u

LOCK=security-update.lock
LOG=security-update.log
RESULT=security-update.result
CONFLICTS=security-update.conflicts.json
# Whatever the project has under these names goes first: a link would be written through.
rm -f "$LOCK" "$LOG" "$RESULT"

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
  finish 3 failed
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
  finish 5 failed
fi
echo "Updating:$PACKAGES" >> "$LOG"

# Composer's own word on composer.json and whether the lock file belongs to it:
# no network, nothing solved and nothing of the project run: without --no-scripts
# a script composer.json hangs on `command` or `pre-command-run` would. Asked
# before the update too, so what the project already had wrong is not held
# against it.
VALID="$HOME/security-update.valid"
validate() {
  composer validate --no-check-all --no-check-publish --no-check-version --no-plugins --no-scripts --no-interaction > "$VALID" 2>&1
}
validate
VALID_BEFORE=$?

# The affected versions as conflicts, beside the project's own. Without jq, or
# with a file that does not read, Composer goes by the advisories it knows itself.
cp composer.json "$HOME/security-update.composer.json"
if [ -f "$CONFLICTS" ] && [ ! -L "$CONFLICTS" ]; then
  if jq --slurpfile add "$CONFLICTS" \
    '.conflict = (reduce ($add[0] | to_entries[]) as $e ((.conflict // {}); .[$e.key] = (if has($e.key) then "\(.[$e.key]) || \($e.value)" else $e.value end)))' \
    "$HOME/security-update.composer.json" > composer.json.security 2>> "$LOG" && [ -s composer.json.security ]; then
    rm -f composer.json
    mv composer.json.security composer.json
  else
    rm -f composer.json.security
    echo "The affected versions could not be handed to Composer as conflicts; it goes by the advisories it knows." >> "$LOG"
  fi
fi

# Extensions and libraries are the server's, which this image does not mirror; the
# PHP version is checked, as it decides which versions may be picked at all. What
# a try says is kept apart, so how it ended is read from that try alone.
TRY="$HOME/security-update.try"
update() {
  # What Composer says goes to the log as it says it; its exit code by way of a file,
  # as a pipe has the last command's.
  {
    # shellcheck disable=SC2086
    composer update $1 --minimal-changes --no-install --no-scripts --no-plugins --no-interaction --no-progress \
      --ignore-platform-req='ext-*' --ignore-platform-req='lib-*' 2>&1
    echo $? > "$TRY.status"
  } | tee "$TRY" >> "$LOG"
  STATUS=$(cat "$TRY.status" 2> /dev/null || echo 1)
  rm -f "$TRY.status"
}
unresolvable() {
  [ "$STATUS" -ne 0 ] && grep -q 'Your requirements could not be resolved' "$TRY"
}

cp composer.lock "$HOME/security-update.before"
update "$PACKAGES --with-all-dependencies"

if unresolvable; then
  cp "$HOME/security-update.before" composer.lock
  {
    echo
    echo "The named packages alone could not move: another locked package holds one of them. Trying again with every package free to move as far as it must."
  } >> "$LOG"
  update ""
fi

# composer.json as the project has it, whatever came of it.
rm -f composer.json
cp "$HOME/security-update.composer.json" composer.json

if unresolvable; then
  finish "$STATUS" unresolvable
fi
if [ "$STATUS" -ne 0 ] || [ ! -f composer.lock ] || [ -L composer.lock ]; then
  finish "${STATUS:-1}" failed
fi

# The lock file's hash is of the composer.json the update ran with, conflicts and
# all, and composer.json is the project's own again. Its hash is worked out by
# Composer's own code and put in its line, with nothing else of the file touched.
# Not by `composer update --lock`: that solves the whole lock file again, and can
# refuse a good update over a package this one left alone, such as one following
# a branch whose newest commit asks for more.
#
# Composer's code is read from its phar: the `composer` on the PATH, or
# COMPOSER_PHAR where that is a wrapper around it. Where it cannot be read, the
# lock file keeps the hash it came with, which is right unless the project's
# lock file was out of date already.
HASH=$(php -r 'try { $phar = (string) realpath($argv[1]); Phar::loadPhar($phar); require "phar://{$phar}/vendor/autoload.php"; echo Composer\Package\Locker::getContentHash((string) file_get_contents("composer.json")); } catch (Throwable $e) { exit(1); }' \
  "${COMPOSER_PHAR:-$(command -v composer)}" 2> /dev/null) || HASH=""
case "$HASH" in
  *[!0-9a-f]* | "") HASH="" ;;
esac
if [ "${#HASH}" -ne 32 ]; then
  HASH=$(sed -n 's/^ *"content-hash": "\([0-9a-f]\{32\}\)",\{0,1\} *$/\1/p' "$HOME/security-update.before" | head -1)
  [ -z "$HASH" ] || echo "Composer's own code could not be read for the lock file's hash; it keeps the hash it came with." >> "$LOG"
fi
if [ -n "$HASH" ] && grep -q '^ *"content-hash": "[0-9a-f]\{32\}"' composer.lock; then
  sed "s/^\( *\"content-hash\": \"\)[0-9a-f]\{32\}\"/\1${HASH}\"/" composer.lock > composer.lock.security \
    && [ -s composer.lock.security ] && mv composer.lock.security composer.lock
  rm -f composer.lock.security
else
  echo "The lock file's hash could not be written for the project's own composer.json; run composer update --lock on the branch." >> "$LOG"
fi

# The lock file as it goes into the pull request, against the project's own
# composer.json: its hash, and every requirement in it. One that was valid before
# and is not now is not handed over.
validate
VALID_AFTER=$?
if [ "$VALID_AFTER" -ne 0 ] && [ "$VALID_BEFORE" -eq 0 ]; then
  {
    echo
    echo "Composer does not find the updated lock file valid for the project's composer.json, which it did before the update:"
    cat "$VALID"
  } >> "$LOG"
  finish "$VALID_AFTER" failed
fi
if [ "$VALID_AFTER" -ne 0 ]; then
  echo "composer validate fails after the update as it did before it, so the update is not judged by it." >> "$LOG"
fi

cp composer.lock "$LOCK"
finish 0 resolved
