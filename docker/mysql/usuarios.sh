#!/bin/bash
# Usuarios técnicos de MySQL para la continuidad del servicio (idempotente).
#
#   replicador -> la réplica (mysql-replica) y el respaldo continuo de binlogs
#                 leen el registro binario del primario.
#   respaldos  -> volcados consistentes, rotación de binlogs (FLUSH) y
#                 verificación de restauraciones en una base temporal.
#
# Se ejecuta solo al crear el volumen (docker-entrypoint-initdb.d) y también lo
# invoca docker/mysql/configurar-replica.sh para volúmenes que ya existían.
# La contraseña es la misma DB_PASSWORD de .env (variable MYSQL_PASSWORD).
set -euo pipefail

clave="${MYSQL_PASSWORD:?Falta MYSQL_PASSWORD}"
base_verificacion="${RESPALDO_BASE_VERIFICACION:-verificacion_respaldo}"

MYSQL_PWD="${MYSQL_ROOT_PASSWORD:-}" mysql -uroot <<SQL
CREATE USER IF NOT EXISTS 'replicador'@'%' IDENTIFIED BY '${clave}';
ALTER USER 'replicador'@'%' IDENTIFIED BY '${clave}';
GRANT REPLICATION SLAVE, REPLICATION CLIENT ON *.* TO 'replicador'@'%';

CREATE USER IF NOT EXISTS 'respaldos'@'%' IDENTIFIED BY '${clave}';
ALTER USER 'respaldos'@'%' IDENTIFIED BY '${clave}';
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES, RELOAD, PROCESS,
      REPLICATION CLIENT, SESSION_VARIABLES_ADMIN ON *.* TO 'respaldos'@'%';
GRANT ALL PRIVILEGES ON \`${base_verificacion}\`.* TO 'respaldos'@'%';

FLUSH PRIVILEGES;
SQL

echo "Usuarios replicador y respaldos listos."
