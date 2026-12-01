#!/bin/bash
# Configura (o reconstruye) la replicación por GTID del primario hacia:
#   - mysql-replica            réplica en caliente, candidata al failover;
#   - mysql-replica-retardada  réplica con 1 hora de retraso (SOURCE_DELAY),
#                              protege de borrados o errores lógicos.
#
#   1. Crea los usuarios técnicos en el primario (replicador, respaldos).
#   2. Vacía cada réplica y la siembra con un volcado consistente del primario.
#   3. Las conecta al primario con SOURCE_AUTO_POSITION y las inicia.
#   4. Verifica que los hilos IO/SQL estén activos y que los datos coincidan.
#
# Uso: docker/continuidad/configurar-replica.sh
source "$(dirname "$0")/comun.sh"

DB_USERNAME="$(grep -E '^DB_USERNAME=' .env | cut -d= -f2- | tr -d '"')"
RETRASO="$(grep -E '^RETRASO_REPLICA_SEGUNDOS=' .env | cut -d= -f2 || true)"
RETRASO="${RETRASO:-3600}"
declare -A RETRASOS=([mysql-replica]=0 [mysql-replica-retardada]="$RETRASO")
REPLICAS=(mysql-replica mysql-replica-retardada)
volcado="$(mktemp)"
trap 'rm -f "$volcado"' EXIT

paso "Verificando que el primario y las réplicas estén en línea"
dc up -d --no-deps mysql "${REPLICAS[@]}" >/dev/null 2>&1
for servicio in mysql "${REPLICAS[@]}"; do
    esperar_mysql "$servicio"
done
ok "mysql, mysql-replica y mysql-replica-retardada responden"

paso "Creando usuarios técnicos en el primario"
dc exec -T mysql bash < docker/mysql/usuarios.sh

paso "Generando un volcado consistente del primario (${DB_DATABASE})"
dc exec -T -e MYSQL_PWD="$DB_PASSWORD" mysql mysqldump -uroot \
    --single-transaction --set-gtid-purged=ON --routines --triggers --events \
    --databases "$DB_DATABASE" 2> >(grep -v 'partial dump' >&2) > "$volcado"
ok "volcado de $(du -h "$volcado" | cut -f1)"

for servicio in "${REPLICAS[@]}"; do
    paso "Sembrando y conectando ${servicio} (retraso: ${RETRASOS[$servicio]} s)"
    sql "$servicio" <<SQL
STOP REPLICA;
RESET REPLICA ALL;
DROP DATABASE IF EXISTS \`${DB_DATABASE}\`;
RESET BINARY LOGS AND GTIDS;
SQL
    sql "$servicio" < "$volcado"
    sql "$servicio" <<SQL
CHANGE REPLICATION SOURCE TO
    SOURCE_HOST = 'mysql',
    SOURCE_PORT = 3306,
    SOURCE_USER = 'replicador',
    SOURCE_PASSWORD = '${DB_PASSWORD}',
    SOURCE_AUTO_POSITION = 1,
    GET_SOURCE_PUBLIC_KEY = 1,
    SOURCE_CONNECT_RETRY = 10,
    SOURCE_DELAY = ${RETRASOS[$servicio]};
START REPLICA;
SQL
    ok "${servicio} sembrada y conectada"
done

# Se repiten en el primario para que, ahora sí, viajen por la replicación:
# la réplica necesita los mismos usuarios para poder ser promovida.
dc exec -T mysql bash < docker/mysql/usuarios.sh >/dev/null
sql mysql <<SQL
CREATE USER IF NOT EXISTS '${DB_USERNAME}'@'%' IDENTIFIED BY '${DB_PASSWORD}';
GRANT ALL PRIVILEGES ON \`${DB_DATABASE}\`.* TO '${DB_USERNAME}'@'%';
GRANT ALL PRIVILEGES ON \`testing%\`.* TO '${DB_USERNAME}'@'%';
SQL

paso "Verificando la replicación"
sleep 3
primario="$(sql mysql -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.pedidos")"
correcto=1
for servicio in "${REPLICAS[@]}"; do
    estado="$(sql "$servicio" -N -e "SELECT SERVICE_STATE FROM performance_schema.replication_connection_status")"
    aplicador="$(sql "$servicio" -N -e "SELECT SERVICE_STATE FROM performance_schema.replication_applier_status")"
    retraso="$(sql "$servicio" -N -e "SELECT DESIRED_DELAY FROM performance_schema.replication_applier_configuration")"
    copia="$(sql "$servicio" -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.pedidos")"
    if [[ "$estado" == "ON" && "$aplicador" == "ON" && "$primario" == "$copia" ]]; then
        ok "${servicio}: replicación activa (IO=$estado, SQL=$aplicador, retraso=${retraso} s). Pedidos: primario=$primario réplica=$copia"
    else
        fallo "${servicio}: replicación con problemas (IO=$estado, SQL=$aplicador). Pedidos: primario=$primario réplica=$copia"
        correcto=0
    fi
done
(( correcto )) || exit 1
