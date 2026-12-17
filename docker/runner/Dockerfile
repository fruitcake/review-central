# A machine for the local runner as a container of its own: review-runner asks the
# server for work and runs each review in here, without sbx. The container is the
# sandbox, so it should hold nothing but what the reviews need: the runner's token,
# a git access that reads the repositories, and a login at the AI provider.
#
#   docker build -f docker/runner/Dockerfile -t review-central/runner .
#
# From the repository's root, which has the runner's script and the setup the
# sbx template is built with. docker/runner/compose.yaml does this for you.
FROM shivammathur/node:noble

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git jq unzip openssh-client procps util-linux \
    && rm -rf /var/lib/apt/lists/*

# The user the reviews run as, uid 1000 under the name the review's scripts expect.
# Ubuntu's image has an "ubuntu" user with that uid; it is renamed.
RUN if getent passwd 1000 > /dev/null; then \
        usermod --login reviewer --home /home/reviewer "$(getent passwd 1000 | cut -d: -f1)"; \
    else \
        useradd --uid 1000 --home-dir /home/reviewer --shell /bin/sh reviewer; \
    fi \
    && mkdir -p /home/reviewer/.review-central && chown -R 1000:1000 /home/reviewer

# Composer, as in docker/reviewer. With it and the image's own PHP, the setup
# below keeps those and only adds what is missing.
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# What the sbx template gets: PHP, Composer, Node and the reviewers' CLIs.
COPY resources/review/skill/sandbox-setup.sh /tmp/sandbox-setup.sh
RUN sh /tmp/sandbox-setup.sh && rm -f /tmp/sandbox-setup.sh && rm -rf /var/lib/apt/lists/*

# Claude Code's install script fetches the binary it runs, and npm runs no
# package's script unless told to: without it the CLI is there and does not start.
RUN npm install --global --allow-scripts=@anthropic-ai/claude-code @anthropic-ai/claude-code \
    && claude --version

# ripgrep at the release prepare-review.sh asks for, as in docker/reviewer, in
# the build for this processor: x86_64, or aarch64 on Apple silicon and the like.
ARG RG_VERSION=15.2.0
RUN target="$(uname -m)-unknown-linux-musl" \
    && curl -fsSL "https://github.com/BurntSushi/ripgrep/releases/download/${RG_VERSION}/ripgrep-${RG_VERSION}-${target}.tar.gz" \
    | tar -xz -C /usr/local/bin --strip-components=1 "ripgrep-${RG_VERSION}-${target}/rg" \
    && rg --version

COPY resources/runner/review-runner /usr/local/bin/review-runner
COPY docker/runner/entrypoint.sh /usr/local/bin/review-runner-entrypoint
RUN chmod 755 /usr/local/bin/review-runner /usr/local/bin/review-runner-entrypoint

# The state folder is made here, owned by the user: a new volume mounted on it
# starts from it, and so is the user's to write.
#
# A Git host's SSH key is taken the first time and kept in the state volume, so a
# key that changes later is refused. A known_hosts in a mounted ~/.ssh is read
# as well, and goes first.
USER 1000
ENV HOME=/home/reviewer \
    REVIEW_RUNNER_HOME=/home/reviewer/.review-central \
    REVIEW_RUNNER_SANDBOX=none \
    GIT_SSH_COMMAND="ssh -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile='/home/reviewer/.review-central/known_hosts /home/reviewer/.ssh/known_hosts'"
WORKDIR /home/reviewer

ENTRYPOINT ["review-runner-entrypoint"]
CMD ["watch"]
