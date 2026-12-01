#!/bin/bash
# Funciones compartidas por los scripts de continuidad. Se cargan con:
#   source "$(dirname "$0")/comun.sh"
set -euo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$RAIZ"

export WWWUSER="${WWWUSER:-$(id -u)}"
export WWWGROUP="${WWWGROUP:-$(id -g)}"

DB_PASSWORD="$(grep -E '^DB_PASSWORD=' .env | cut -d= -f2- | tr -d '"')"
DB_DATABASE="$(grep -E '^DB_DATABASE=' .env | cut -d= -f2- | tr -d '"')"
DB_DATABASE="${DB_DATABASE:-laravel}"
PROYECTO="$(basename "$RAIZ")"
RED="${PROYECTO}_sail"
DIR_RESPALDOS="$RAIZ/storage/app/private/respaldos"

dc() { docker compose "$@"; }

# sql <servicio> [opciones de mysql...]  (lee SQL de stdin o de -e)
sql() {
    local servicio="$1"
    shift
    dc exec -T -e MYSQL_PWD="$DB_PASSWORD" "$servicio" mysql -uroot --default-character-set=utf8mb4 "$@"
}

marca() { date '+%Y-%m-%d %H:%M:%S'; }
paso() { printf '\n\033[1;33m[%s] %s\033[0m\n' "$(marca)" "$*"; }
ok() { printf '\033[1;32m  ✔ %s\033[0m\n' "$*"; }
fallo() { printf '\033[1;31m  ✘ %s\033[0m\n' "$*" >&2; }

# Verdadero si el entorno quedó en contingencia tras un failover: el primario o
# el nodo 1 están apagados, o la réplica todavía usa el nombre de red "mysql".
en_contingencia() {
    local replica
    [[ -z "$(dc ps -q --status running mysql 2>/dev/null)" ]] && return 0
    [[ -z "$(dc ps -q --status running laravel.test 2>/dev/null)" ]] && return 0
    replica="$(dc ps -q mysql-replica 2>/dev/null)"
    [[ -n "$replica" ]] && docker inspect -f '{{range .NetworkSettings.Networks}}{{.Aliases}}{{end}}' "$replica" \
        | grep -Eq '(^|[[ ])mysql([] ]|$)' && return 0
    return 1
}

# Espera a que un servicio responda a mysqladmin ping (máx. $2 segundos).
esperar_mysql() {
    local servicio="$1" limite="${2:-90}" inicio=$SECONDS
    # Por TCP: durante la inicialización de un volumen nuevo, MySQL levanta un
    # servidor temporal solo por socket que se reinicia al terminar.
    until dc exec -T -e MYSQL_PWD="$DB_PASSWORD" "$servicio" mysqladmin -uroot -h127.0.0.1 --protocol=TCP ping --silent >/dev/null 2>&1; do
        if (( SECONDS - inicio > limite )); then
            fallo "$servicio no respondió en ${limite}s"
            return 1
        fi
        sleep 2
    done
}
