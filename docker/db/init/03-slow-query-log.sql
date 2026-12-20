-- Local development only: enable the MariaDB slow query log so
-- EXPLAIN evidence for new query shapes has a local baseline.
-- This file runs through docker/db init on a fresh volume; on an
-- existing volume apply it once with the mariadb client.
SET GLOBAL slow_query_log = 'ON';
SET GLOBAL slow_query_log_file = 'slow.log';
SET GLOBAL long_query_time = 1;
