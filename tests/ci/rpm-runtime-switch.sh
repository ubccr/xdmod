#!/bin/bash
# Exercise a cold production-to-development switch on an installed XDMoD RPM.
# Apache boots Symfony in both environments, then both service accounts probe
# the runtime directories. The original portal settings and caches are restored
# so later CI steps can reuse the installation.
# Run as root inside the RPM CI container after XDMoD and Apache are configured.
set -euo pipefail

# Keep scratch files and cache backups on the runtime filesystem so moving
# existing caches aside preserves their ownership and ACLs.
runtime_dir=/usr/share/xdmod/var
log_dir=/var/log/xdmod
settings=/etc/xdmod/portal_settings.ini
test_dir=$(mktemp -d "$runtime_dir/.runtime-switch.XXXXXX")
saved_environments=()
legacy_log_dir="$runtime_dir/log"
legacy_log_dir_exists=false
if [[ -e "$legacy_log_dir" || -L "$legacy_log_dir" ]]; then
    legacy_log_dir_exists=true
fi

# Check the Apache virtual host and PHP error logs for runtime permission errors.
error_logs=("$log_dir/apache-error.log" /var/log/php_errors.log)
log_offsets=()

# Run after success or failure to return the installation to its starting
# state. On failure, include recent service log entries in the CI output.
cleanup() {
    local status=$?
    local environment log_file

    if (( status != 0 )); then
        for log_file in "${error_logs[@]}"; do
            if [[ -f "$log_file" ]]; then
                tail -n 30 "$log_file" >&2
            fi
        done
    fi

    # The settings backup may be absent if setup failed before the copy.
    if [[ -f "$test_dir/portal_settings.ini" ]]; then
        cat "$test_dir/portal_settings.ini" > "$settings"
    fi
    # Remove caches created by this test and restore any pre-existing caches.
    # Only touch environments whose preparation step completed.
    for environment in "${saved_environments[@]}"; do
        rm -rf -- "$runtime_dir/cache/$environment"
        if [[ -d "$test_dir/$environment" ]]; then
            mv -- "$test_dir/$environment" "$runtime_dir/cache/$environment"
        fi
    done
    rm -rf -- "$test_dir"
}
# Register cleanup before taking backups or changing anything in the fixture.
trap cleanup EXIT

# Record the starting size of each error log so old messages from earlier CI
# steps cannot fail the runtime switch.
for log_file in "${error_logs[@]}"; do
    offset=0
    if [[ -f "$log_file" ]]; then
        offset=$(stat -c %s "$log_file")
    fi
    log_offsets+=("$offset")
done

# Start both environments with cold caches. Move any existing caches aside so
# each HTTP request must exercise directory creation and ACL inheritance.
cp -- "$settings" "$test_dir/portal_settings.ini"
for environment in prod dev; do
    if [[ -e "$runtime_dir/cache/$environment" ]]; then
        mv -- "$runtime_dir/cache/$environment" "$test_dir/$environment"
    fi
    saved_environments+=("$environment")
done

# Prepare each HTTP phase by replacing general.debug_mode in the installed
# INI file. Start from the backup on each call and write through the existing
# file so its ownership and permissions stay intact.
set_debug_mode() {
    local mode=$1

    sed -E "/^\[general\][[:space:]]*$/,/^\[/s/^[[:space:]]*debug_mode[[:space:]]*=.*/debug_mode = \"$mode\"/" \
        "$test_dir/portal_settings.ini" > "$test_dir/settings.new"
    if ! grep -Fxq "debug_mode = \"$mode\"" "$test_dir/settings.new"; then
        echo "Could not set general.debug_mode in $settings" >&2
        exit 1
    fi
    cat "$test_dir/settings.new" > "$settings"
}

# Boot Symfony through the running Apache service. Require the home page's
# initialization marker as well as HTTP 200 to distinguish it from other
# successful responses. The CI virtual host uses a self-signed certificate.
request_portal() {
    local status

    status=$(curl --silent --show-error --insecure --max-time 60 \
        --output "$test_dir/response" --write-out '%{http_code}' https://xdmod/)
    if [[ "$status" != 200 ]] || ! grep -Fq xdmodviewer.init "$test_dir/response"; then
        echo "Expected the XDMoD portal home page, received HTTP $status" >&2
        exit 1
    fi
}

# Establish the baseline by having Apache create the production cache while
# the development cache is still absent.
set_debug_mode off
request_portal
if [[ ! -d "$runtime_dir/cache/prod" || -e "$runtime_dir/cache/dev" ]]; then
    echo "Expected Apache to create only the production cache with debug_mode=off" >&2
    exit 1
fi

# Change only the portal setting and request the same page through the running
# Apache service. Ownership confirms the dev cache was created by Apache.
set_debug_mode on
request_portal
dev_cache="$runtime_dir/cache/dev"
if [[ ! -d "$dev_cache" || $(stat -c %U "$dev_cache") != apache ]]; then
    echo "Expected Apache to create the development cache with debug_mode=on" >&2
    exit 1
fi
# Locate a generated subdirectory to test ACL inheritance below the cache root.
nested_cache=$(find "$dev_cache" -mindepth 1 -type d -print -quit)
if [[ -z "$nested_cache" ]]; then
    echo "Expected Symfony to populate $dev_cache" >&2
    exit 1
fi

# Older installations may still have the former log directory. If it was
# absent before the test, neither cold boot should have created it.
if [[ "$legacy_log_dir_exists" == false && ( -e "$legacy_log_dir" || -L "$legacy_log_dir" ) ]]; then
    echo "Symfony unexpectedly created $legacy_log_dir" >&2
    exit 1
fi

# Print the cache ACLs for diagnosis. Verify that both accounts can write to
# the cache and to the application log directory Symfony now uses.
getfacl -p "$dev_cache" "$nested_cache"
for account in apache xdmod; do
    for directory in "$dev_cache" "$nested_cache" "$log_dir"; do
        echo "Checking write access for $account in $directory"
        sudo -u "$account" bash -ec 'probe=$(mktemp "$1/.runtime-switch.XXXXXX"); rm -- "$probe"' bash "$directory"
    done
done

# Catch runtime permission errors even if the portal returned HTTP 200.
# Read from the start if the log became shorter during the test.
for index in "${!error_logs[@]}"; do
    log_file=${error_logs[$index]}
    if [[ -f "$log_file" ]]; then
        offset=${log_offsets[$index]}
        if (( $(stat -c %s "$log_file") < offset )); then
            offset=0
        fi
        tail -c "+$((offset + 1))" "$log_file" > "$test_dir/new-errors"
        if grep -Fi -e "$runtime_dir/" -e "$log_dir" "$test_dir/new-errors" \
            | grep -Ei 'permission denied|not writable|unable to write'; then
            echo "Found a Symfony runtime permissions error in $log_file" >&2
            exit 1
        fi
    fi
done

echo "Apache switched from production to development and both accounts can write to the cache and application log directories."
