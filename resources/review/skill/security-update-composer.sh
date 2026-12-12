#!/bin/sh
# Composer for Claude while it makes a security update that Composer alone could
# not: these commands only, never with the project's scripts or plugins, and
# without options of the caller's.
#
#   sh .review/skill/security-update-composer.sh update [vendor/package ...]
#   sh .review/skill/security-update-composer.sh why-not vendor/package version
#   sh .review/skill/security-update-composer.sh versions vendor/package
#   sh .review/skill/security-update-composer.sh show [vendor/package]
#   sh .review/skill/security-update-composer.sh validate
#
# update writes composer.lock for composer.json as it is, moving the named
# packages and as little else as it can, and installs vendor/ so the code of the
# new versions can be read. Nothing of it runs.
set -u

COMMAND=${1:-}
[ $# -gt 0 ] && shift
for ARGUMENT in "$@"; do
  case "$ARGUMENT" in
    -*)
      echo "No options: this script sets them." >&2
      exit 2
      ;;
  esac
done

SAFE="--no-scripts --no-plugins --no-interaction"
export COMPOSER_HOME="${COMPOSER_HOME:-$HOME/.composer}"
# Installed where the patch leaves it out, whatever directories the project sets.
export COMPOSER_VENDOR_DIR=vendor COMPOSER_BIN_DIR=vendor/bin

case "$COMMAND" in
  update)
    # shellcheck disable=SC2086
    exec composer update "$@" --with-all-dependencies --minimal-changes $SAFE --no-progress \
      --ignore-platform-req='ext-*' --ignore-platform-req='lib-*'
    ;;
  why-not)
    # shellcheck disable=SC2086
    exec composer why-not "$@" $SAFE --ignore-platform-req='ext-*' --ignore-platform-req='lib-*'
    ;;
  versions)
    # shellcheck disable=SC2086
    exec composer show "$@" --all $SAFE
    ;;
  show)
    # shellcheck disable=SC2086
    exec composer show "$@" $SAFE
    ;;
  validate)
    # shellcheck disable=SC2086
    exec composer validate --no-check-all --no-check-publish --no-check-version $SAFE
    ;;
  *)
    echo "Use update, why-not, versions, show or validate." >&2
    exit 2
    ;;
esac
