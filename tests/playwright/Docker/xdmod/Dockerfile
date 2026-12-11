FROM tools-ext-01.ccr.xdmod.org/xdmod:x86_64-rockylinux8.10.20240528-v11.0.2-3-01

# The following changes modify the CI image to point to the remote database rather
# than the original local database. These must be removed when the
# CI docker image is updated

COPY services.patch /tmp

WORKDIR /root
RUN <<EOF
patch -p1 < /tmp/services.patch
sed -i s'/host = "localhost"/host = "mariadb"/g' /etc/xdmod/portal_settings.ini
echo -e "[client]\nhost=mariadb" > .my.cnf
EOF

USER xdmod
