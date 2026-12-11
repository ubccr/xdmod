FROM mariadb:10.3.39

COPY mariadb.conf.d/. /etc/mysql/mariadb.conf.d/
COPY data/. /docker-entrypoint-initdb.d/
