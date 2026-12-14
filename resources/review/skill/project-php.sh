# The PHP a project runs on, for the review and for the security updates: sourced,
# not run. The image carries PHP 5.6 to 8.5.
#
# config.platform.php says it outright: Composer solves for that whatever runs it.
# Otherwise composer.json's require only gives the lowest version it allows, and
# the lock file can already need a newer one: a project that says ^8.2 while its
# locked packages want 8.4 runs on 8.4. So with a lock file, the lowest PHP in the
# image from that version up whose PHP the locked packages all accept is the one,
# as `composer check-platform-reqs --lock` tells it.

# Where the image keeps them, as php8.2 and so on.
PROJECT_PHP_BINARIES="${PROJECT_PHP_BINARIES:-/usr/bin}"

# Prints the version, such as 8.4, or nothing where the project does not say.
project_php() {
  _platform=$(jq -r '.config.platform.php // ""' composer.json 2> /dev/null | grep -oE '[0-9]+\.[0-9]+' | head -1)
  if [ -n "$_platform" ]; then
    echo "$_platform"
    return
  fi

  _lowest=$(jq -r '.require.php // ""' composer.json 2> /dev/null | grep -oE '[0-9]+\.[0-9]+' | head -1)
  if [ -z "$_lowest" ] || [ ! -f composer.lock ] || ! command -v composer > /dev/null 2>&1; then
    echo "$_lowest"
    return
  fi

  _try=$(mktemp -d)
  for _binary in $(ls "$PROJECT_PHP_BINARIES"/php[0-9]* 2> /dev/null | grep -E '/php[0-9]+\.[0-9]+$' | sort -V); do
    _version=${_binary##*/php}
    # Below what composer.json allows.
    if [ "$(printf '%s\n%s\n' "$_lowest" "$_version" | sort -V | head -1)" != "$_lowest" ]; then
      continue
    fi
    ln -sf "$_binary" "$_try/php"
    # Only PHP's own line: an extension the image lacks is no reason to move up.
    if PATH="$_try:$PATH" composer check-platform-reqs --lock --no-plugins --no-interaction 2> /dev/null | grep -qE '^php[[:space:]].*(failed|missing)'; then
      continue
    fi
    rm -rf "$_try"
    echo "$_version"
    return
  done
  rm -rf "$_try"

  # None in the image fits the lock file: what composer.json says.
  echo "$_lowest"
}

# Puts that PHP first, as root for the whole image or on the PATH for this user.
use_php() {
  if [ -z "$1" ] || [ ! -x "$PROJECT_PHP_BINARIES/php$1" ]; then
    return 1
  fi
  if [ "$(id -u)" = "0" ] && update-alternatives --set php "$PROJECT_PHP_BINARIES/php$1" > /dev/null 2>&1; then
    return 0
  fi
  mkdir -p "$HOME/.tools/bin" && ln -sf "$PROJECT_PHP_BINARIES/php$1" "$HOME/.tools/bin/php" || return 1
  case ":$PATH:" in
    *":$HOME/.tools/bin:"*) ;;
    *) PATH="$HOME/.tools/bin:$PATH"; export PATH ;;
  esac
}
