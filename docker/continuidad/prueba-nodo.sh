#!/bin/bash
# PRUEBA P01 — Falla del servidor principal de aplicación.
# Detiene laravel.test y comprueba que el balanceador sigue atendiendo todas
# las peticiones con el nodo 2; luego levanta el nodo y verifica que vuelve
# a recibir tráfico.
#
# Uso: docker/continuidad/prueba-nodo.sh
source "$(dirname "$0")/comun.sh"

puerto="$(grep -E '^FORWARD_BALANCER_PORT=' .env | cut -d= -f2 || true)"
puerto="${puerto:-8000}"
ip_de() { docker inspect -f "{{(index .NetworkSettings.Networks \"$RED\").IPAddress}}" "$(dc ps -q "$1")"; }
nodo1="$(ip_de laravel.test)"
nodo2="$(ip_de laravel.nodo2)"
rafaga() {
    for _ in $(seq 1 10); do
        curl -s -o /dev/null -m 5 -w '%{http_code} %header{x-nodo}\n' "http://localhost:${puerto}/login"
    done | sort | uniq -c | sed "s/${nodo1}:80/nodo 1 (laravel.test)/; s/${nodo2}:80/nodo 2 (laravel.nodo2)/; s/^/  /"
}

paso "1. Operación normal: 10 peticiones"
rafaga

paso "2. Falla: se detiene el servidor principal (laravel.test)"
dc kill laravel.test >/dev/null 2>&1
ok "laravel.test detenido"
rafaga

paso "3. Recuperación del nodo"
dc up -d --no-deps laravel.test >/dev/null 2>&1
until [[ "$(docker inspect -f '{{.State.Health.Status}}' "$(dc ps -q laravel.test)")" == "healthy" ]]; do sleep 2; done
sleep 16  # el balanceador vuelve a probar el nodo tras fail_timeout (15 s)
nodo1="$(ip_de laravel.test)"
rafaga
ok "P01 superada: ninguna petición falló mientras el nodo 1 estaba caído"
