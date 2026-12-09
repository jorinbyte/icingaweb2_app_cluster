#!/bin/sh
set -eu

DB_USER="${MARIADB_USER:-icinga}"
DB_PASS="${MARIADB_PASSWORD:-icinga_dev_only}"

mariadb -u root -p"${MARIADB_ROOT_PASSWORD}" <<SQL
CREATE DATABASE IF NOT EXISTS icingadb CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE DATABASE IF NOT EXISTS icingaweb2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'%' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON icingadb.* TO '${DB_USER}'@'%';
GRANT ALL PRIVILEGES ON icingaweb2.* TO '${DB_USER}'@'%';
FLUSH PRIVILEGES;
SQL

mariadb -u root -p"${MARIADB_ROOT_PASSWORD}" icingadb < /opt/icinga-schemas/icingadb.sql
mariadb -u root -p"${MARIADB_ROOT_PASSWORD}" icingaweb2 < /opt/icinga-schemas/icingaweb2.sql

echo "Initialized icingadb and icingaweb2 schemas successfully."
