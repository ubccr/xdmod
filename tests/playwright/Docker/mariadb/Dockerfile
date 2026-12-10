ARG XDMOD_TEST_MODE=upgrade

FROM mariadb:10.3.39 AS db-upgrade
COPY data/*.sql* /docker-entrypoint-initdb.d

FROM mariadb:10.3.39 AS db-fresh_install

# Dynamically selects the stage based on the ARG
FROM db-${XDMOD_TEST_MODE} AS mariadb
COPY 05-skipcache.cnf /etc/mysql/mariadb.conf.d/05-skipcache.cnf

