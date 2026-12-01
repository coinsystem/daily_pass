#!/bin/sh
set -eu
export SERVICE_DB_PASSWORD="$(cat /service/db)"
export MOCK_DB_PASSWORD="$(cat /mock/db)"
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<'SQL'
\getenv svc SERVICE_DB_PASSWORD
\getenv sim MOCK_DB_PASSWORD
CREATE ROLE service LOGIN PASSWORD :'svc';
CREATE ROLE mock LOGIN PASSWORD :'sim';
REVOKE ALL ON SCHEMA public FROM PUBLIC;
CREATE SCHEMA service AUTHORIZATION service;
CREATE SCHEMA mock AUTHORIZATION mock;
ALTER ROLE service SET search_path = service;
ALTER ROLE mock SET search_path = mock;
SQL
