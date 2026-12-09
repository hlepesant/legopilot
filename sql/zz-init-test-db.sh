#!/bin/bash
# Runs once when the PostgreSQL volume is initialized (after lego.sql).
# Creates the database used by PHPUnit: APP_ENV=test appends "_test" to the
# database name (see when@test in config/packages/doctrine.yaml).
set -e

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
    -c "CREATE DATABASE lego_test OWNER \"$POSTGRES_USER\";"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname lego_test \
    -f /docker-entrypoint-initdb.d/lego.sql

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname lego_test \
    -f /docker-entrypoint-initdb.d/providers_seed.sql
