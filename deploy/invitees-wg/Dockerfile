FROM php:8.3-cli-bookworm

RUN apt-get update \
  && apt-get install -y --no-install-recommends wireguard-tools iproute2 iptables ca-certificates \
  && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY agent.php /app/agent.php
COPY entrypoint.sh /app/entrypoint.sh
RUN chmod +x /app/entrypoint.sh

ENV WG_IFACE=wg0 \
    WG_LISTEN_PORT=51820 \
    WG_ADDRESS=10.66.0.1/24 \
    WG_AGENT_PORT=8787 \
    WG_AGENT_TOKEN=change-me

EXPOSE 51820/udp 8787/tcp
ENTRYPOINT ["/app/entrypoint.sh"]
