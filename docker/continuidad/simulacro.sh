#!/bin/bash
# SIMULACRO DE DESASTRE — escenario del caso de estudio (10:30 a. m.):
#   incendio en el data center principal -> pérdida de energía -> servidor
#   principal fuera de servicio -> base de datos inaccesible -> usuarios sin acceso.
#
# Se simula apagando de golpe (kill, como un corte de energía) el nodo
# principal de la aplicación (laravel.test) y el primario MySQL (mysql).
# Durante todo el simulacro:
#   - una sonda consulta LogiCoffee por el balanceador cada 0,5 s (lo que ve
#     el usuario) -> mide el tiempo real sin servicio (RTO medido);
#   - un "latido" escribe una fila en la base cada 0,5 s -> mide cuántas
#     escrituras confirmadas se perdieron (RPO medido).
# La detección es automática (3 pings fallidos) y dispara el failover.
#
# El informe queda en docs/evidencias/continuidad/simulacro-<fecha>.log
#
# Uso: docker/continuidad/simulacro.sh [--restablecer]
#      --restablecer  al terminar ejecuta el failback (restablecer-primario.sh)
source "$(dirname "$0")/comun.sh"

puerto="$(grep -E '^FORWARD_BALANCER_PORT=' .env | cut -d= -f2 || true)"
puerto="${puerto:-8000}"
DB_USERNAME="$(grep -E '^DB_USERNAME=' .env | cut -d= -f2- | tr -d '"')"
if en_contingencia; then
    fallo "El entorno sigue en contingencia por un simulacro anterior: el primario o el nodo 1 están apagados, o la réplica usa el nombre 'mysql'."
    echo "  Primero vuelva a la operación normal:  docker/continuidad/restablecer-primario.sh"
    echo "  Para que el simulacro lo haga solo al terminar:  docker/continuidad/simulacro.sh --restablecer"
    exit 1
fi

mkdir -p docs/evidencias/continuidad
informe="docs/evidencias/continuidad/simulacro-$(date +%Y%m%d-%H%M%S).log"
trabajo="$(mktemp -d)"
exec > >(tee >(sed -u 's/\x1b\[[0-9;]*m//g' > "$informe")) 2>&1

ip_de() { docker inspect -f "{{(index .NetworkSettings.Networks \"$RED\").IPAddress}}" "$(dc ps -q "$1")" 2>/dev/null; }
ms() { date +%s%3N; }
hora() { date -d "@$(( $1 / 1000 )).$(( $1 % 1000 ))" '+%H:%M:%S.%3N'; }

detener_sondas() {
    kill "${pid_sonda:-}" "${pid_latido:-}" 2>/dev/null || true
    dc exec -T laravel.nodo2 pkill -f simulacro-latido >/dev/null 2>&1 || true
}
trap 'detener_sondas; rm -rf "$trabajo"' EXIT

echo "LogiCoffee — Simulacro de desastre ($(date '+%F %T'))"
echo "Escenario: incendio en el data center principal a las 10:30 a. m."

paso "1. Estado inicial"
nodo1="$(ip_de laravel.test)"; nodo2="$(ip_de laravel.nodo2)"
echo "  Nodo 1 (laravel.test)  = ${nodo1}"
echo "  Nodo 2 (laravel.nodo2) = ${nodo2}"
dc ps --format '  {{.Service}}\t{{.Status}}' balanceador laravel.test laravel.nodo2 mysql mysql-replica respaldo-binlogs
sql mysql-replica -e "SHOW REPLICA STATUS\G" 2>/dev/null | grep -E 'Replica_(IO|SQL)_Running:|Seconds_Behind_Source' | sed 's/^ */  /'
pedidos_antes="$(sql mysql -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.pedidos" 2>/dev/null)"
echo "  Pedidos en la base: ${pedidos_antes}"

paso "2. Operación normal (sonda de usuarios + latido de escrituras)"
(
    while true; do
        linea="$(curl -s -o /dev/null -m 2 -w '%{http_code} %header{x-nodo}' "http://localhost:${puerto}/login" || true)"
        echo "$(ms) ${linea:-000}"
        sleep 0.5
    done
) > "$trabajo/sonda.log" &
pid_sonda=$!

dc exec -T -e MYSQL_PWD="$DB_PASSWORD" laravel.nodo2 bash -c "
    i=0
    while true; do
        i=\$((i+1))
        if mysql --connect-timeout=2 -h mysql -u${DB_USERNAME} -e \"INSERT INTO ${DB_DATABASE}.cache VALUES ('simulacro-latido-\$i', NOW(6), 0)\" 2>/dev/null; then
            echo \"\$(date +%s%3N) \$i ok\"
        else
            echo \"\$(date +%s%3N) \$i error\"
        fi
        sleep 0.5
    done # simulacro-latido
" > "$trabajo/latidos.log" &
pid_latido=$!

sleep 8
awk '{print $3}' "$trabajo/sonda.log" | sort | uniq -c | sed "s/${nodo1}:80/nodo 1/; s/${nodo2}:80/nodo 2/; s/^/  peticiones atendidas por /"

paso "3. 10:30 — INCENDIO: corte de energía en el servidor principal y en la base de datos"
t_falla="$(ms)"
dc kill laravel.test mysql >/dev/null 2>&1
fallo "laravel.test y mysql apagados de golpe a las $(hora "$t_falla")"

paso "4. Detección automática (ping a MySQL desde el nodo 2 cada 1 s)"
fallidos=0
until (( fallidos >= 3 )); do
    if dc exec -T -e MYSQL_PWD="$DB_PASSWORD" laravel.nodo2 mysqladmin --connect-timeout=1 -h mysql -uroot ping >/dev/null 2>&1; then
        fallidos=0
    else
        fallidos=$((fallidos + 1))
        echo "  ping fallido ${fallidos}/3"
    fi
    sleep 1
done
t_deteccion="$(ms)"
ok "caída confirmada a las $(hora "$t_deteccion") ($(( (t_deteccion - t_falla) / 1000 )) s después)"

paso "5. Failover: promoción de la réplica"
"$RAIZ/docker/continuidad/promover-replica.sh" | sed 's/^/  /'
t_failover="$(ms)"

paso "6. Verificación posterior"
sleep 8
detener_sondas

primer_error="$(awk -v t="$t_falla" '$1 >= t && $2 != "200" {print $1; exit}' "$trabajo/sonda.log")"
primer_ok="$(awk -v t="${primer_error:-$t_falla}" '$1 > t && $2 == "200" {print $1; exit}' "$trabajo/sonda.log")"
sin_servicio="—"
if [[ -n "$primer_error" && -n "$primer_ok" ]]; then
    sin_servicio="$(awk -v a="$primer_error" -v b="$primer_ok" 'BEGIN {printf "%.1f", (b - a) / 1000}')"
elif [[ -z "$primer_error" ]]; then
    sin_servicio="0.0"
fi

ultimo_ok_antes="$(awk -v t="$t_falla" '$1 < t && $3 == "ok" {n=$2} END {print n+0}' "$trabajo/latidos.log")"
confirmados="$(awk '$3 == "ok" {print $2}' "$trabajo/latidos.log" | sort)"
presentes="$(sql mysql-replica -N -e "SELECT SUBSTRING_INDEX(\`key\`, '-', -1) + 0 FROM ${DB_DATABASE}.cache WHERE \`key\` LIKE 'simulacro-latido-%'" 2>/dev/null | sort)"
perdidos="$(comm -23 <(echo "$confirmados") <(echo "$presentes") | grep -c . || true)"
primer_ok_despues="$(awk -v t="$t_falla" '$1 > t && $3 == "ok" {print $1; exit}' "$trabajo/latidos.log")"
escritura="—"
[[ -n "$primer_ok_despues" ]] && escritura="$(awk -v a="$t_falla" -v b="$primer_ok_despues" 'BEGIN {printf "%.1f", (b - a) / 1000}')"
pedidos_despues="$(sql mysql-replica -N -e "SELECT COUNT(*) FROM \`${DB_DATABASE}\`.pedidos" 2>/dev/null)"

echo "  Peticiones de la sonda después de la falla:"
awk -v t="$t_falla" '$1 >= t {print $2, $3}' "$trabajo/sonda.log" | sort | uniq -c \
    | sed "s/${nodo1}:80/nodo 1/; s/${nodo2}:80/nodo 2/; s/^/    /"

sql mysql-replica -e "DELETE FROM ${DB_DATABASE}.cache WHERE \`key\` LIKE 'simulacro-latido-%'" 2>/dev/null

cat <<RESUMEN

==================== RESULTADO DEL SIMULACRO ====================
 Falla (incendio)                 $(hora "$t_falla")
 Detección automática             $(hora "$t_deteccion")  (+$(( (t_deteccion - t_falla) / 1000 )) s)
 Failover completado              $(hora "$t_failover")  (+$(( (t_failover - t_falla) / 1000 )) s)
 Tiempo sin servicio (usuarios)   ${sin_servicio} s        <- RTO medido
 Escrituras restablecidas a los   ${escritura} s
 Escrituras confirmadas perdidas  ${perdidos} de $(echo "$confirmados" | grep -c .) (última antes de la falla: #${ultimo_ok_antes})  <- RPO medido
 Pedidos antes / después          ${pedidos_antes} / ${pedidos_despues}
 Nodo que atiende ahora           nodo 2 (${nodo2})
 Base de datos activa             mysql-replica (promovida)
=================================================================
RESUMEN

paso "7. Respaldo: estado y restauración de prueba desde el nuevo primario"
dc exec -T laravel.nodo2 php artisan respaldo:verificar 2>&1 | tail -n 1 | sed 's/^/  /'

if [[ "${1:-}" == "--restablecer" ]]; then
    paso "8. Retorno a la operación normal (failback)"
    "$RAIZ/docker/continuidad/restablecer-primario.sh" | sed 's/^/  /'
else
    echo
    echo "Para volver a la operación normal: docker/continuidad/restablecer-primario.sh"
fi

echo
echo "Informe guardado en ${informe}"
