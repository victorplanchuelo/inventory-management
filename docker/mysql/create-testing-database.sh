#!/usr/bin/env bash

mysql --user=root --password="$MYSQL_ROOT_PASSWORD" <<-EOSQL
    CREATE DATABASE IF NOT EXISTS testing;
    GRANT ALL PRIVILEGES ON \`testing%\`.* TO '$MYSQL_USER'@'%';
    -- Required by the Orders projection concurrency tests.
    GRANT SELECT ON performance_schema.data_lock_waits TO '$MYSQL_USER'@'%';
    GRANT SELECT ON performance_schema.threads TO '$MYSQL_USER'@'%';
    GRANT SELECT ON performance_schema.data_locks TO '$MYSQL_USER'@'%';
EOSQL
