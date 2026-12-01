#!/bin/sh
set -eu
umask 077
generate() {
    if [ ! -s "$1" ]; then
        head -c 32 /dev/urandom | od -An -v -tx1 | tr -d ' \n' > "$1.tmp"
        chmod 444 "$1.tmp"
        mv "$1.tmp" "$1"
    fi
}
generate /admin/password
generate /service/db
generate /mock/db
for key in application password; do
    generate "/service/$key"
    cp "/service/$key" "/mock/$key.tmp"
    chmod 444 "/mock/$key.tmp"
    mv "/mock/$key.tmp" "/mock/$key"
done


# При инициализации PostgreSQL читает пароли БД от имени postgres. Процессы PHP-FPM входят в группу 33.
chown postgres:postgres /admin/password
chmod 400 /admin/password
chown postgres:33 /service/db /mock/db
chmod 440 /service/db /mock/db
chown root:33 /service/application /service/password /mock/application /mock/password
chmod 440 /service/application /service/password /mock/application /mock/password
