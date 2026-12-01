#!/bin/bash
# Respaldo incremental continuo del registro binario (binlog) del primario.
#
# mysqlbinlog se conecta como si fuera una réplica (--read-from-remote-server
# --stop-never) y escribe cada evento en /binlogs/<server_uuid>/ apenas ocurre.
# Así el RPO local es de segundos; el comando "respaldo:binlogs" sube cada hora
# los archivos cerrados a SharePoint (copia fuera del sitio).
#
# Se separa por server_uuid porque, tras un failover, el nuevo primario tiene
# su propia secuencia de binlogs con los mismos nombres (mysql-bin.000001...).
set -u

HOST="${BINLOG_HOST:-mysql}"
USUARIO="${BINLOG_USUARIO:-replicador}"

while true; do
    uuid="$(mysql -h "$HOST" -u "$USUARIO" --get-server-public-key -N -e 'SELECT @@server_uuid' 2>/dev/null)"

    if [ -z "$uuid" ]; then
        echo "$(date '+%F %T') primario ${HOST} no disponible; reintento en 5 s"
        sleep 5
        continue
    fi

    destino="/binlogs/${uuid}"
    mkdir -p "$destino"

    # Se retoma desde el último archivo copiado (se vuelve a descargar completo)
    # o, si es la primera vez, desde el binlog más antiguo del servidor.
    en_servidor="$(mysql -h "$HOST" -u "$USUARIO" --get-server-public-key -N -e 'SHOW BINARY LOGS' | cut -f1)"
    inicio="$(ls -1 "$destino" 2>/dev/null | grep -E '^mysql-bin\.[0-9]+$' | sort | tail -n1)"

    # Si el servidor ya no tiene ese archivo, reinició su numeración (RESET
    # BINARY LOGS en un failback o al reconstruir la réplica): la copia anterior
    # se archiva para no sobrescribirla con la secuencia nueva.
    if [ -n "$inicio" ] && ! grep -qx "$inicio" <<< "$en_servidor"; then
        archivo="${destino}-hasta-$(date +%Y%m%d%H%M%S)"
        mv "$destino" "$archivo" && mkdir -p "$destino"
        echo "$(date '+%F %T') numeración reiniciada en ${HOST}; copia anterior archivada en ${archivo}"
        inicio=""
    fi

    if [ -z "$inicio" ]; then
        inicio="$(head -n1 <<< "$en_servidor")"
    fi

    echo "$(date '+%F %T') copiando binlogs de ${HOST} (${uuid}) desde ${inicio}"
    mysqlbinlog --read-from-remote-server --host="$HOST" --user="$USUARIO" \
        --get-server-public-key --raw --stop-never --connection-server-id=100 \
        --result-file="${destino}/" "$inicio"

    echo "$(date '+%F %T') conexión con ${HOST} perdida; reintento en 5 s"
    sleep 5
done
