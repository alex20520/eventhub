#!/bin/sh
set -eu

if [ "${#EVENTHUB_INGRESS_SECRET}" -ne 64 ]; then
    echo 'EVENTHUB_INGRESS_SECRET must contain 64 lowercase hexadecimal characters' >&2
    exit 1
fi
case "$EVENTHUB_INGRESS_SECRET" in
    *[!a-f0-9]*)
        echo 'EVENTHUB_INGRESS_SECRET must contain 64 lowercase hexadecimal characters' >&2
        exit 1
        ;;
esac
