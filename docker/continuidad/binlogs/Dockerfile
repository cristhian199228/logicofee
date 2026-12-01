# Imagen para el respaldo continuo de binlogs y la recuperación a un punto en
# el tiempo (PITR). La imagen oficial mysql:8.4 no incluye mysqlbinlog y el
# paquete cliente choca con el servidor "minimal", así que se extrae solo ese
# binario del RPM oficial de la misma versión.
FROM mysql:8.4
ARG VERSION_CLIENTE=8.4.13.1-1.el9
RUN microdnf install -y cpio \
    && curl -fsSL -o /tmp/cliente.rpm \
       "https://repo.mysql.com/yum/mysql-8.4-community/el/9/x86_64/mysql-community-client-${VERSION_CLIENTE}.x86_64.rpm" \
    && cd / && rpm2cpio /tmp/cliente.rpm | cpio -idm ./usr/bin/mysqlbinlog \
    && rm /tmp/cliente.rpm && microdnf clean all \
    && mysqlbinlog --version
