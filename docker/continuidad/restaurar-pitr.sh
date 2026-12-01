#!/bin/bash
# RECUPERACIÓN ANTE DESASTRE TOTAL: reconstruye la base de datos en un servidor
# nuevo a partir del último volcado completo + los binlogs posteriores, hasta
# el momento indicado (recuperación a un punto en el tiempo, PITR).
#
# Se usa cuando se pierden primario y réplica (p. ej. incendio del data center)
# o para deshacer un error lógico (borrado masivo) volviendo a un minuto antes.
# Si el disco local también se perdió, primero se descargan de SharePoint el
# volcado (logicoffee-*.sql.gz) y los binlogs (binlog-*.gz) a
# storage/app/private/respaldos/ y storage/app/private/respaldos/binlogs/<uuid>/.
#
# Cómo evita aplicar dos veces un cambio: el volcado anota el conjunto GTID del
# momento del respaldo; se carga como gtid_purged en el servidor destino y
# MySQL salta automáticamente cada transacción de los binlogs que ya incluye.
#
# Uso: docker/continuidad/restaurar-pitr.sh [--volcado ruta.sql.gz] [--hasta "AAAA-MM-DD HH:MM:SS"] [--servicio mysql]
#      --hasta se interpreta en hora de Perú (America/Lima). Sin --hasta se
#      aplican todos los binlogs disponibles.
source "$(dirname "$0")/comun.sh"

volcado=""
hasta=""
servicio="mysql"
while [[ $# -gt 0 ]]; do
    case "$1" in
        --volcado) volcado="$2"; shift 2 ;;
        --hasta) hasta="$2"; shift 2 ;;
        --servicio) servicio="$2"; shift 2 ;;
        *) echo "Opción desconocida: $1"; exit 1 ;;
    esac
done

volcado="${volcado:-$(ls -1t "$DIR_RESPALDOS"/logicoffee-*.sql.gz 2>/dev/null | head -n1)}"
[[ -f "$volcado" ]] || { fallo "No se encontró un volcado .sql.gz"; exit 1; }

inicio=$SECONDS
# El conjunto GTID puede ocupar varias líneas (uno por servidor que fue primario).
gtid_volcado="$(zcat "$volcado" | head -n 80 | perl -0777 -ne "print \$1 if /GTID_PURGED='\+?([^']+)'/s" | tr -d ' \n')"
[[ -n "$gtid_volcado" ]] || { fallo "El volcado no trae el GTID del respaldo (¿--set-gtid-purged=COMMENTED?)"; exit 1; }

paso "Restaurando en '${servicio}' el volcado $(basename "$volcado")"
echo "  GTID del volcado: ${gtid_volcado}"
echo "  Hasta: ${hasta:-todos los binlogs disponibles} (hora de Perú)"
esperar_mysql "$servicio" 180

sql "$servicio" <<SQL
SET SESSION sql_log_bin = 0;
DROP DATABASE IF EXISTS \`${DB_DATABASE}\`;
RESET BINARY LOGS AND GTIDS;
SET GLOBAL gtid_purged = '${gtid_volcado}';
CREATE DATABASE \`${DB_DATABASE}\`;
SQL
zcat "$volcado" | sql "$servicio" "$DB_DATABASE"
ok "volcado cargado ($(sql "$servicio" -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.pedidos") pedidos)"

paso "Aplicando los binlogs posteriores al volcado"
# Orden: cada carpeta (un servidor) según su binlog más antiguo, y dentro de
# ella por número. Las transacciones repetidas entre carpetas se saltan por GTID.
mapfile -t binlogs < <(
    for carpeta in "$DIR_RESPALDOS"/binlogs/*/; do
        primero="$(ls -1 "$carpeta" | grep -E '^mysql-bin\.[0-9]+$' | sort | head -n1)"
        [[ -n "$primero" ]] && echo "$(stat -c %Y "$carpeta$primero") $carpeta"
    done | sort -n | while read -r _ carpeta; do
        ls -1 "$carpeta" | grep -E '^mysql-bin\.[0-9]+$' | sort | sed "s|^|/binlogs/$(basename "$carpeta")/|"
    done
)
echo "  ${#binlogs[@]} archivos de binlog"

# Cada binlog se aplica en su propia sesión de mysql: si un servidor se apagó de
# golpe, su último binlog termina con una transacción incompleta (nunca
# confirmada). Al cerrar la sesión MySQL la descarta, en vez de arrastrarla al
# archivo siguiente.
dc run --rm --no-deps -T -e TZ=America/Lima -e MYSQL_PWD="$DB_PASSWORD" \
    -e PITR_BASE="$DB_DATABASE" -e PITR_HASTA="$hasta" \
    --entrypoint bash respaldo-binlogs -c '
        set -o pipefail
        destino="$1"; shift
        opciones=(--database="$PITR_BASE")
        [[ -n "$PITR_HASTA" ]] && opciones+=(--stop-datetime="$PITR_HASTA")
        for archivo in "$@"; do
            # Se excluye lo que el destino ya tiene (volcado o binlogs anteriores):
            # así nada se aplica dos veces aunque un cambio esté en varias carpetas.
            # La línea de explicit_defaults_for_timestamp que --database deja dentro
            # de transacciones vacías se quita: en MySQL 8.4 su valor ya es 1.
            aplicado="$(mysql -h "$destino" -uroot -N -e "SELECT REPLACE(@@GLOBAL.gtid_executed, CHAR(10), \"\")")"
            if ! mysqlbinlog "${opciones[@]}" --exclude-gtids="$aplicado" "$archivo" 2>/dev/null \
                | sed "/^SET @@session.explicit_defaults_for_timestamp=/d" \
                | mysql -h "$destino" -uroot --default-character-set=utf8mb4; then
                echo "  error al aplicar $archivo" >&2
                exit 1
            fi
        done' _ "$servicio" "${binlogs[@]}"
ok "binlogs aplicados"

paso "Resultado"
sql "$servicio" -e "SELECT
    (SELECT COUNT(*) FROM \`${DB_DATABASE}\`.pedidos)  AS pedidos,
    (SELECT MAX(created_at) FROM \`${DB_DATABASE}\`.pedidos) AS ultimo_pedido,
    (SELECT COUNT(*) FROM \`${DB_DATABASE}\`.users)    AS usuarios,
    (SELECT COUNT(*) FROM \`${DB_DATABASE}\`.productos) AS productos,
    REPLACE(@@gtid_executed, '\\n', '') AS gtid"
ok "Recuperación completada en $((SECONDS - inicio)) s"
echo "  Siguiente paso: docker/continuidad/configurar-replica.sh para reconstruir la réplica."
