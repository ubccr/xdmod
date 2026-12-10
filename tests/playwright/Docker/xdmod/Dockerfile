FROM tools-ext-01.ccr.xdmod.org/xdmod:x86_64-rockylinux8.10.20240528-v11.0.2-3-01
#FROM tools-int-01.ccr.xdmod.org/xdmod:aarch64-rockylinux8.10.20240528-v11.0.2-3-01

# The following changes modify the CI image to point to the remote database rather
# than the original local database. These must be removed when the
# CI docker image is updated

COPY services.patch /tmp
RUN cd /root/bin && patch -p1 < /tmp/services.patch
RUN sed -i s'/host = "localhost"/host = "mariadb"/g' /etc/xdmod/portal_settings.ini
