#!/bin/sh
set -eu
cd /var/www/html
if [ ! -f bitrix/modules/main/install/wizard/wizard.php ]; then
    archive=/tmp/eventhub-bitrix-standard.tar.gz
    if [ ! -f "$archive" ]; then
        curl --fail --location --retry 3 --max-time 600 \
            https://www.1c-bitrix.ru/download/standard_encode.tar.gz -o "$archive"
    fi
    echo 'ca53f4fa50befac48d54d30bc7068bf10807de793174d8a650f12fc5f5af0276  /tmp/eventhub-bitrix-standard.tar.gz' | sha256sum -c -
    tar -xzf "$archive" -C /var/www/html --exclude='./local' --exclude='local'
    # local/ is project code mounted read-only; never change its ownership.
    find /var/www/html -path /var/www/html/local -prune -o -exec chown www-data:www-data {} +
fi
