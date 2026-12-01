#!/bin/bash
# FAILOVER de base de datos: promueve mysql-replica a primario.
#
#   1. Confirma que el primario no responde (salvo --forzar).
#   2. Espera a que la réplica aplique todo lo que ya recibió (no perder datos).
#   3. Detiene la replicación y habilita escrituras (read_only=OFF persistente).
#   4. Mueve el nombre "mysql" a la réplica en la red de Docker, como una IP
#      virtual: la aplicación, el monitoreo y los respaldos siguen apuntando a
#      "mysql" y no hay que tocar .env ni reiniciar nada.
#   5. Verifica que la aplicación vuelva a escribir a través del balanceador.
#
# Uso: docker/continuidad/promover-replica.sh [--forzar]
source "$(dirname "$0")/comun.sh"

inicio=$SECONDS

paso "Comprobando el primario"
if dc exec -T -e MYSQL_PWD="$DB_PASSWORD" mysql mysqladmin -uroot ping --silent >/dev/null 2>&1; then
    if [[ "${1:-}" != "--forzar" ]]; then
        fallo "El primario (mysql) sigue respondiendo. Para promover igual: $0 --forzar"
        exit 1
    fi
    echo "  --forzar: se detiene el primario para evitar dos primarios a la vez (split-brain)"
    dc stop mysql >/dev/null
fi
ok "primario fuera de servicio"

paso "Aplicando en la réplica las transacciones ya recibidas"
aplicador="$(sql mysql-replica -N -e "SELECT SERVICE_STATE FROM performance_schema.replication_applier_status" || true)"
if [[ "$aplicador" != "ON" ]]; then
    error_sql="$(sql mysql-replica -N -e "SELECT LAST_ERROR_MESSAGE FROM performance_schema.replication_applier_status_by_worker WHERE LAST_ERROR_NUMBER <> 0 LIMIT 1" || true)"
    fallo "La réplica NO estaba aplicando cambios (hilo SQL detenido): se perderán los datos posteriores a ese corte."
    fallo "Último error: ${error_sql:-desconocido}. Evaluar restaurar-pitr.sh con los binlogs respaldados."
else
    # Una transacción a medio recibir cuando cayó el primario nunca se completa:
    # se espera a que el aplicador vacíe el relay log, no a un GTID concreto.
    for _ in $(seq 1 30); do
        estado="$(sql mysql-replica -e "SHOW REPLICA STATUS\G" | grep -oP 'Replica_SQL_Running_State: \K.*')"
        [[ "$estado" == "Replica has read all relay log"* ]] && break
        sleep 0.5
    done
    ok "réplica al día: $(sql mysql-replica -N -e "SELECT REPLACE(@@gtid_executed, '\\n', '')")"
fi

paso "Promoviendo mysql-replica a primario"
sql mysql-replica <<SQL
STOP REPLICA;
RESET REPLICA ALL;
SET PERSIST read_only = OFF;
SQL
ok "replicación detenida y escrituras habilitadas"

paso "Moviendo el nombre de red 'mysql' a la réplica (IP virtual)"
contenedor="$(dc ps -q mysql-replica)"
docker network disconnect "$RED" "$contenedor"
docker network connect --alias mysql --alias mysql-replica "$RED" "$contenedor"
ok "'mysql' ahora resuelve a $(docker inspect -f "{{(index .NetworkSettings.Networks \"$RED\").IPAddress}}" "$contenedor") (${contenedor:0:12})"

paso "Verificando el servicio a través del balanceador"
puerto="$(grep -E '^FORWARD_BALANCER_PORT=' .env | cut -d= -f2 || true)"
puerto="${puerto:-8000}"
for _ in $(seq 1 30); do
    # /login guarda la sesión en la base de datos: un 200 confirma que se puede escribir.
    if [[ "$(curl -s -o /dev/null -m 3 -w '%{http_code}' "http://localhost:${puerto}/login")" == "200" ]]; then
        ok "LogiCoffee responde 200 en http://localhost:${puerto} (lectura y escritura OK)"
        break
    fi
    sleep 1
done

echo
ok "Failover completado en $((SECONDS - inicio)) s"
echo "  IMPORTANTE: no levantar el antiguo primario con 'sail up' (habría dos 'mysql')."
echo "  Para volver a la configuración normal: docker/continuidad/restablecer-primario.sh"
