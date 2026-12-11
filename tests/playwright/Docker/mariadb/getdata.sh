#!/bin/bash

BASEDIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
DATA_DIR=${BASEDIR}/data

DATA_URL=https://github.com/ubccr/xdmod-test-artifacts/raw/refs/heads/master/xdmod/ci/v11.0.2

DUMPFILES="mod_hpcdb-dump-3306.sql.gz \
           mod_logger-dump-3306.sql.gz \
           mod_shredder-dump-3306.sql.gz \
           moddb-dump-3306.sql.gz \
           modw-dump-3306.sql.gz \
           modw_aggregates-dump-3306.sql.gz \
           modw_cloud-dump-3306.sql.gz \
           modw_filters-dump-3306.sql.gz \
           zz_create_users.sql"

# Download the SQL dump files based on the test environment
if [[ "$XDMOD_TEST_MODE" = "fresh_install" ]];
then
    # a fresh install starts with an empty database
    # the data directory should be empty on a fresh checkout or new CI build, but
    # delete anyway so that you can switch between fresh install and upgrade
    # on a local build.
    rm -f $DATA_DIR/*.sql*
else # upgrade

    rm -f $DATA_DIR/*.sql*

    for file in $DUMPFILES
    do
        echo "Downloading $file"
        curl --no-progress-meter --location --proto-redir =https --output-dir $DATA_DIR -O $DATA_URL/$file
    done
fi
