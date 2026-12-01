#!/bin/bash
# FAILBACK: vuelve a la configuración normal después de un failover, cuando
# el servidor principal ya fue reparado (o reemplazado por uno vacío).
#
#   1. Modo mantenimiento (ventana planificada, los usuarios ven el aviso).
#   2. La réplica (primario temporal) deja de ser "mysql" y vuelve a solo lectura.
#   3. Se levanta el primario y se carga con los datos del primario temporal,
#      incluidos sus GTID, para no perder lo escrito durante la contingencia.
#   4. Se reconstruye la réplica (configurar-replica.sh) y se sale de mantenimiento.
#
# Uso: docker/continuidad/restablecer-primario.sh
source "$(dirname "$0")/comun.sh"

inicio=$SECONDS
volcado="$(mktemp)"
trap 'rm -f "$volcado"' EXIT

paso "Activando modo mantenimiento"
dc exec -T laravel.nodo2 php artisan down --retry=30 >/dev/null 2>&1 \
    || dc exec -T laravel.test php artisan down --retry=30 >/dev/null
ok "aplicación en mantenimiento"

paso "Copiando los datos del primario temporal (mysql-replica)"
dc exec -T -e MYSQL_PWD="$DB_PASSWORD" mysql-replica mysqldump -uroot \
    --single-transaction --set-gtid-purged=ON --routines --triggers --events \
    --databases "$DB_DATABASE" > "$volcado" 2>/dev/null
ok "volcado de $(du -h "$volcado" | cut -f1) con todas las escrituras de la contingencia"

paso "Devolviendo la réplica a su rol (solo lectura, sin el nombre 'mysql')"
sql mysql-replica -e "RESET PERSIST read_only; SET GLOBAL read_only = ON;"
# --no-deps: que Compose no levante todavía el primario (habría dos "mysql").
dc up -d --no-deps --force-recreate mysql-replica >/dev/null 2>&1
esperar_mysql mysql-replica
ok "mysql-replica recreada con sus alias normales"

paso "Levantando el servidor principal"
dc up -d mysql >/dev/null 2>&1
esperar_mysql mysql 180
ok "mysql en línea"

paso "Cargando en el primario los datos de la contingencia"
sql mysql <<SQL
DROP DATABASE IF EXISTS \`${DB_DATABASE}\`;
RESET BINARY LOGS AND GTIDS;
SQL
sql mysql < "$volcado"
ok "primario actualizado; GTID: $(sql mysql -N -e "SELECT REPLACE(@@gtid_executed, '\\n', '')")"


dc up -d --no-deps laravel.test >/dev/null 2>&1

paso "Reconstruyendo la réplica"
"$RAIZ/docker/continuidad/configurar-replica.sh" | grep -E '✔|✘'

paso "Saliendo de mantenimiento"
dc exec -T laravel.nodo2 php artisan up >/dev/null 2>&1 || dc exec -T laravel.test php artisan up >/dev/null
ok "Failback completado en $((SECONDS - inicio)) s"
