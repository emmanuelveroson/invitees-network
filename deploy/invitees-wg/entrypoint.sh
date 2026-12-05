#!/bin/sh
set -eu
IFACE="${WG_IFACE:-wg0}"
PORT="${WG_LISTEN_PORT:-51820}"
ADDR="${WG_ADDRESS:-10.66.0.1/24}"
PRIV_FILE="/etc/wireguard/${IFACE}.key"
CONF="/etc/wireguard/${IFACE}.conf"
PEERS_DIR="/var/lib/invitees-wg/peers"

mkdir -p /etc/wireguard "$PEERS_DIR"

if [ ! -f "$PRIV_FILE" ]; then
  wg genkey > "$PRIV_FILE"
  chmod 600 "$PRIV_FILE"
fi
PUB=$(wg pubkey < "$PRIV_FILE")
echo "WG_SERVER_PUBLIC_KEY=$PUB"
echo "$PUB" > /etc/wireguard/${IFACE}.pub

cat > "$CONF" <<EOF
[Interface]
Address = ${ADDR}
ListenPort = ${PORT}
PrivateKey = $(cat "$PRIV_FILE")
SaveConfig = false
EOF

# Import any saved peers
for f in "$PEERS_DIR"/*.conf; do
  [ -f "$f" ] || continue
  cat "$f" >> "$CONF"
done

ip link del "$IFACE" 2>/dev/null || true
wg-quick up "$IFACE" || {
  echo "wg-quick failed — ensure container has NET_ADMIN + /dev/net/tun or host network" >&2
}

exec php -S "0.0.0.0:${WG_AGENT_PORT:-8787}" /app/agent.php
