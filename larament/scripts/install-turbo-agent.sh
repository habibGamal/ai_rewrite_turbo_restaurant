#!/bin/sh
# Installs or updates turbo-agent (the manage_operations agent: live updates and,
# later, cloud backup) on an Alpine shop VM. Run as root by deploy.sh.
# Pinned version + SHA-256: a download that does not match is never installed.
set -e

AGENT_VERSION="0.1.0"
AGENT_SHA256="99bf7eafe44d7c2d16894a6213892d89d765ff873272254b47a8eae798ed3f98"
AGENT_URL="https://raw.githubusercontent.com/habibGamal/manage_operations/master/agent/dist/turbo-agent-${AGENT_VERSION}-linux-amd64"
BIN=/usr/local/bin/turbo-agent
INIT=/etc/init.d/turbo-agent
ENV_FILE=/var/www/turbo_restaurant/larament/.env

if ! grep -Eq '^MANAGE_OPERATIONS_URL=.+' "$ENV_FILE" 2>/dev/null; then
  echo "turbo-agent: MANAGE_OPERATIONS_URL is not set in .env, skipping."
  exit 0
fi

CURRENT_SHA=""
[ -f "$BIN" ] && CURRENT_SHA=$(sha256sum "$BIN" | cut -d' ' -f1)
CHANGED=0
if [ "$CURRENT_SHA" != "$AGENT_SHA256" ]; then
  TMP="${BIN}.download"
  echo "turbo-agent: installing version ${AGENT_VERSION}..."
  wget -q -T 60 -O "$TMP" "$AGENT_URL"
  if [ "$(sha256sum "$TMP" | cut -d' ' -f1)" != "$AGENT_SHA256" ]; then
    rm -f "$TMP"
    echo "turbo-agent: downloaded file does not match the pinned SHA-256, not installed." >&2
    exit 1
  fi
  chmod 755 "$TMP"
  mv -f "$TMP" "$BIN"   # rename: safe while the old binary is running
  CHANGED=1
else
  echo "turbo-agent: version ${AGENT_VERSION} already installed."
fi

cat > "${INIT}.new" <<'INIT'
#!/sbin/openrc-run
name="turbo-agent"
description="Turbo POS management agent"
supervisor="supervise-daemon"
command="/usr/local/bin/turbo-agent"
command_args="run"
respawn_delay=5
respawn_max=0
export TURBO_AGENT_STDERR=0
output_log="/var/log/turbo-agent.out"
error_log="/var/log/turbo-agent.err"
depend() {
	need net
	after mariadb
}
INIT
chmod 755 "${INIT}.new"
if ! cmp -s "${INIT}.new" "$INIT"; then mv -f "${INIT}.new" "$INIT"; CHANGED=1; else rm -f "${INIT}.new"; fi

rc-update show default | grep -q turbo-agent || rc-update add turbo-agent default

if [ "${TURBO_AGENT:-0}" = "1" ]; then
  # Running inside the agent's own update: it restarts itself after reporting.
  echo "turbo-agent: running under the agent, it will restart itself when done."
elif ! rc-service turbo-agent status >/dev/null 2>&1; then
  rc-service turbo-agent start
elif [ "$CHANGED" = "1" ]; then
  rc-service turbo-agent restart
fi
echo "turbo-agent: ready."
