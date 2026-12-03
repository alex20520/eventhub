#!/usr/bin/env python3
"""Check proxy recovery after upstream IP changes, without touching the app stack."""
import pathlib
import secrets
import subprocess
import time
import uuid

prefix = 'eventhub-dns-check-' + uuid.uuid4().hex[:8]
network = prefix
containers = [prefix + suffix for suffix in ('-first', '-proxy', '-second')]
config = pathlib.Path(__file__).resolve().parent.parent / 'infrastructure/nginx.conf'


def docker(*args, check=True):
    return subprocess.run(['docker', *args], check=check, text=True,
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30)


def start_upstream(name, value):
    code = ('const http=require("node:http");'
            f'for(const port of [80,3000,8000])http.createServer((q,s)=>s.end("{value}"))'
            '.listen(port,"0.0.0.0");')
    docker('run', '-d', '--name', name, '--network', network,
           '--network-alias', 'api', '--network-alias', 'frontend', '--network-alias', 'bitrix',
           'node:24.22.3-alpine', 'node', '-e', code)


def expect_response(value):
    deadline = time.monotonic() + 20
    while time.monotonic() < deadline:
        result = docker('exec', containers[1], 'wget', '-T', '2', '-qO-',
                        '--header=Host: api.eventhub.127.0.0.1.nip.io',
                        'http://127.0.0.1/ready', check=False)
        if result.returncode == 0 and result.stdout == value:
            return
        time.sleep(0.5)
    raise AssertionError(f'Proxy did not return {value!r} within 20 seconds')


try:
    docker('network', 'create', network)
    start_upstream(containers[0], 'first')
    docker('run', '-d', '--name', containers[1], '--network', network,
           '-e', f'EVENTHUB_INGRESS_SECRET={secrets.token_hex(32)}',
           '-e', 'NGINX_ENVSUBST_FILTER=^EVENTHUB_INGRESS_SECRET$',
           '-e', 'NGINX_ENVSUBST_OUTPUT_DIR=/etc/nginx',
           '-v', f'{config}:/etc/nginx/templates/nginx.conf.template:ro',
           'nginx:stable-alpine')
    expect_response('first')
    proxy_id = docker('inspect', '--format', '{{.State.StartedAt}}', containers[1]).stdout
    first_ip = docker('inspect', '--format', '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}', containers[0]).stdout.strip()
    # Allocate a different IP while the first upstream still occupies its address.
    start_upstream(containers[2], 'second')
    second_ip = docker('inspect', '--format', '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}', containers[2]).stdout.strip()
    assert first_ip != second_ip
    docker('rm', '-f', containers[0])
    expect_response('second')
    assert docker('inspect', '--format', '{{.State.StartedAt}}', containers[1]).stdout == proxy_id
    print(f'PASS: upstream {first_ip} -> {second_ip}; proxy recovered without restart')
finally:
    for name in containers:
        docker('rm', '-f', name, check=False)
    docker('network', 'rm', network, check=False)
