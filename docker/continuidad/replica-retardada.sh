#!/bin/bash
# Réplica retardada (1 hora): protección contra borrados y errores lógicos.
#
#   estado    muestra el retraso configurado y lo que falta por aplicar
#   congelar  detiene el aplicador: el error no llega a la réplica retardada
#             y sus datos quedan como estaban antes del error
#   reanudar  vuelve a aplicar los cambios con el retraso normal
#   comparar  cuenta filas de una tabla en el primario y en la réplica retardada
#
# Recuperación típica de un borrado accidental:
#   1. docker/continuidad/replica-retardada.sh congelar      (lo antes posible)
#   2. docker compose exec mysql-replica-retardada mysqldump -uroot -p laravel pedidos --where="id=…" > rescate.sql
#   3. cargar rescate.sql en el primario y validar con el área afectada
#   4. docker/continuidad/replica-retardada.sh reanudar
#
# Uso: docker/continuidad/replica-retardada.sh estado|congelar|reanudar|comparar [tabla]
source "$(dirname "$0")/comun.sh"

estado() {
    sql mysql-replica-retardada -e "SHOW REPLICA STATUS\G" \
        | grep -E 'Replica_IO_Running:|Replica_SQL_Running:|SQL_Delay|SQL_Remaining_Delay|Replica_SQL_Running_State' \
        | sed 's/^ */  /'
}

case "${1:-estado}" in
    estado)
        paso "Estado de la réplica retardada"
        estado
        ;;
    congelar)
        paso "Congelando la réplica retardada (STOP REPLICA SQL_THREAD)"
        sql mysql-replica-retardada -e "STOP REPLICA SQL_THREAD"
        ok "aplicador detenido: los cambios siguen llegando pero no se aplican"
        estado
        ;;
    reanudar)
        paso "Reanudando la réplica retardada"
        sql mysql-replica-retardada -e "START REPLICA SQL_THREAD"
        ok "aplicador en marcha con el retraso configurado"
        estado
        ;;
    comparar)
        tabla="${2:-pedidos}"
        paso "Filas de ${tabla}"
        echo "  primario:           $(sql mysql -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.\`${tabla}\`")"
        echo "  réplica:            $(sql mysql-replica -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.\`${tabla}\`")"
        echo "  réplica retardada:  $(sql mysql-replica-retardada -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.\`${tabla}\`")"
        ;;
    *)
        echo "Uso: $0 estado|congelar|reanudar|comparar [tabla]"
        exit 1
        ;;
esac
