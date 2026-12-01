#!/bin/bash
# DEMOSTRACIÓN GUIADA del Plan de Continuidad (para la exposición).
# Cada paso muestra qué se va a probar y qué decir, ejecuta el comando y espera
# Enter antes de continuar. Al final deja todo en la operación normal.
#
# Uso: docker/continuidad/demo.sh [--sin-pausas]
source "$(dirname "$0")/comun.sh"

PAUSAS=1
[[ "${1:-}" == "--sin-pausas" ]] && PAUSAS=0
puerto="$(grep -E '^FORWARD_BALANCER_PORT=' .env | cut -d= -f2 || true)"
puerto="${puerto:-8000}"

titulo() {
    clear 2>/dev/null || true
    printf '\n\033[1;37;48;5;94m  %s  \033[0m\n\n' "$1"
    printf '\033[3;36m  Qué decir: %s\033[0m\n\n' "$2"
}
continuar() {
    if (( PAUSAS )); then
        printf '\n\033[2m  [Enter para continuar]\033[0m'
        read -r _
    fi
}
filas() { sql "$1" -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.$2" 2>/dev/null; }

# ---------------------------------------------------------------- 0
titulo "0. Preparación" "Verifico que todo el entorno esté en línea antes de empezar."
if en_contingencia; then
    echo "  El entorno quedó en contingencia por un simulacro anterior: se restablece primero."
    "$RAIZ/docker/continuidad/restablecer-primario.sh" | grep -E '✔|✘'
fi
dc up -d --no-deps laravel.test laravel.nodo2 balanceador planificador respaldo-binlogs >/dev/null 2>&1
esperar_mysql mysql
esperar_mysql mysql-replica
estado="$(sql mysql-replica -N -e "SELECT SERVICE_STATE FROM performance_schema.replication_applier_status" 2>/dev/null || true)"
if [[ "$estado" != "ON" ]]; then
    echo "  La réplica no está activa: se configura ahora."
    "$RAIZ/docker/continuidad/configurar-replica.sh" | grep -E '✔|✘'
fi
dc ps --format '  {{.Service}}\t{{.Status}}' balanceador laravel.test laravel.nodo2 mysql mysql-replica respaldo-binlogs planificador
continuar

# ---------------------------------------------------------------- 1
titulo "1. Alta disponibilidad: el balanceador reparte la carga" \
       "Cada petición la atiende un nodo distinto. Si uno cae, el otro sigue atendiendo."
for i in 1 2 3 4 5 6; do
    nodo="$(curl -s -o /dev/null -m 3 -w '%{http_code} %header{x-nodo}' "http://localhost:${puerto}/login")"
    echo "  petición $i → HTTP $nodo"
done
echo
echo "  Nodo 1 = $(docker inspect -f "{{(index .NetworkSettings.Networks \"$RED\").IPAddress}}" "$(dc ps -q laravel.test)")"
echo "  Nodo 2 = $(docker inspect -f "{{(index .NetworkSettings.Networks \"$RED\").IPAddress}}" "$(dc ps -q laravel.nodo2)")"
continuar

# ---------------------------------------------------------------- 2
titulo "2. Replicación en tiempo real" \
       "Todo lo que se escribe en el servidor principal llega a la réplica en segundos."
sql mysql-replica -e "SHOW REPLICA STATUS\G" 2>/dev/null | grep -E 'Replica_(IO|SQL)_Running:|Seconds_Behind_Source' | sed 's/^ */  /'
echo
echo "  Pedidos en el primario: $(filas mysql pedidos)   ·   en la réplica: $(filas mysql-replica pedidos)"
echo
echo "  (Opcional: registre un pedido en http://localhost:${puerto} y presione Enter para volver a contar)"
continuar
echo "  Pedidos en el primario: $(filas mysql pedidos)   ·   en la réplica: $(filas mysql-replica pedidos)"
continuar

# ---------------------------------------------------------------- 3
titulo "3. El desastre de las 10:30: incendio en el data center" \
       "Apago de golpe el servidor principal y la base de datos. El sistema detecta la caída y se recupera solo."
"$RAIZ/docker/continuidad/simulacro.sh"
echo
echo "  Mostrar ahora en el navegador que http://localhost:${puerto} sigue funcionando,"
echo "  y en Grafana el panel 'Disponibilidad de componentes'."
continuar

# ---------------------------------------------------------------- 4
titulo "4. Respaldos: cada copia se prueba restaurándola" \
       "Un respaldo que nunca se restauró no es un respaldo. Esto se hace solo todos los días a las 11:30."
dc exec -T laravel.nodo2 php artisan respaldo:verificar
echo
sql mysql-replica -e "SELECT created_at AS fecha_utc, tipo, IF(exitoso,'sí','NO') AS exitoso, LEFT(archivo, 55) AS archivo
    FROM \`${DB_DATABASE}\`.respaldos ORDER BY id DESC LIMIT 6" 2>/dev/null | column -t -s $'\t' | sed 's/^/  /'
continuar

# ---------------------------------------------------------------- 5
titulo "5. Retorno a la operación normal (failback)" \
       "Con el sitio reparado, volvemos a la configuración original en una ventana de mantenimiento de menos de un minuto."
"$RAIZ/docker/continuidad/restablecer-primario.sh"
continuar

# ---------------------------------------------------------------- Fin
titulo "Resumen" "Meta: recuperar en 15 minutos perdiendo como máximo 1 minuto de datos."
ultimo="$(ls -1t docs/evidencias/continuidad/simulacro-*.log | head -n1)"
sed -n '/RESULTADO DEL SIMULACRO/,/^=====/p' "$ultimo" | sed 's/^/  /'
echo
echo "  Informe del simulacro: $ultimo"
