# SkyTanza FreeRADIUS bridge — FreeRADIUS 3.2 + rlm_rest + radclient (for Disconnect-Request)
FROM ubuntu:24.04
ENV DEBIAN_FRONTEND=noninteractive TZ=Africa/Dar_es_Salaam
RUN apt-get update \
 && apt-get install -y --no-install-recommends freeradius freeradius-rest freeradius-utils curl ca-certificates tzdata \
 && rm -rf /var/lib/apt/lists/*
ENV RADDB=/etc/freeradius/3.0
COPY raddb/clients.conf  ${RADDB}/clients.conf
COPY raddb/rest          ${RADDB}/mods-available/rest
COPY raddb/skytanza      ${RADDB}/sites-available/skytanza
# Only our virtual server; EAP is not used by portal authentication
RUN rm -f ${RADDB}/sites-enabled/* ${RADDB}/mods-enabled/eap \
 && ln -s ../sites-available/skytanza ${RADDB}/sites-enabled/skytanza \
 && ln -sf ../mods-available/rest ${RADDB}/mods-enabled/rest \
 && chown -R freerad:freerad ${RADDB}
COPY dae-worker.sh entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/dae-worker.sh /usr/local/bin/entrypoint.sh
EXPOSE 1812/udp 1813/udp
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
