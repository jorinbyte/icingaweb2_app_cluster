#!/bin/sh
set -eu

sed_escape() {
    printf '%s' "$1" | sed -e 's/[\/&|]/\\&/g'
}

APPID_VAR="${AC_APPID_VAR:-appid}"
API_PASS="${AC_API_PASSWORD:-icinga_api_dev_only}"

mkdir -p /data/etc/icinga2/features-enabled /data/etc/icinga2/conf.d

if [ ! -f /data/var/lib/icinga2/certs/ca.crt ] || [ ! -e /data/etc/icinga2/features-enabled/api.conf ]; then
    icinga2 api setup
fi

cat > /data/etc/icinga2/conf.d/api-users.conf <<EOF
object ApiUser "icingaweb" {
  password = "$(sed_escape "$API_PASS")"
  permissions = [ "*" ]
}
EOF

cp -f /opt/ac-demo/icingadb.conf /data/etc/icinga2/features-enabled/icingadb.conf

rm -f /data/etc/icinga2/conf.d/hosts.conf \
      /data/etc/icinga2/conf.d/services.conf \
      /data/etc/icinga2/conf.d/apt.conf \
      /data/etc/icinga2/conf.d/downtimes.conf \
      /data/etc/icinga2/conf.d/notifications.conf

if [ -f /data/etc/icinga2/icinga2.conf ]; then
    sed -i 's|^//[[:space:]]*include_recursive "conf.d"|include_recursive "conf.d"|g' /data/etc/icinga2/icinga2.conf || true
fi

sed \
    -e "s|__APPID_VAR__|$(sed_escape "$APPID_VAR")|g" \
    /opt/ac-demo/appclusters-demo.conf.tpl > /data/etc/icinga2/conf.d/appclusters-demo.conf

icinga2 daemon -C

if [ "$#" -eq 0 ]; then
    set -- icinga2 daemon
fi

exec "$@"
