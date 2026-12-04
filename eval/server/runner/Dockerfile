FROM node:22-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates gnupg \
 && install -m 0755 -d /etc/apt/keyrings \
 && curl -fsSL https://download.docker.com/linux/debian/gpg -o /etc/apt/keyrings/docker.asc \
 && echo "deb [signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/debian bookworm stable" > /etc/apt/sources.list.d/docker.list \
 && apt-get update && apt-get install -y --no-install-recommends docker-ce-cli docker-compose-plugin \
 && rm -rf /var/lib/apt/lists/* \
 && npm install -g opencode-ai@1.19.6
# OpenCode installs this package into its config dir when a project boots, and blocks its event loop
# for about 95 s while npm resolves it. Shipping the tree keeps the runs from freezing.
RUN mkdir -p /root/.config/opencode && cd /root/.config/opencode \
 && echo '{"dependencies":{"@opencode-ai/plugin":"1.19.6"}}' > package.json \
 && npm install --no-audit --no-fund
