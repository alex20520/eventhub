'use strict';

// Сбои почтового провайдера: управляет Toxiproxy перед Mailpit.
// 1) Часть SMTP-соединений медленная: задержка на каждый ответ сервера, в сумме ~20–30 с на письмо.
// 2) Время от времени SMTP недоступен несколько минут: прокси выключается целиком.

const { envNumber, envString, makeLogger, sleep, chance } = require('./common');

const log = makeLogger('mail-chaos');

const cfg = {
  toxiproxy: envString('TOXIPROXY_URL', 'http://toxiproxy:8474').replace(/\/$/, ''),
  proxy: envString('MAIL_PROXY_NAME', 'smtp'),
  listen: envString('MAIL_PROXY_LISTEN', '0.0.0.0:1025'),
  upstream: envString('MAIL_PROXY_UPSTREAM', 'mailpit:1025'),
  slowRate: envNumber('MAIL_SLOW_RATE', 0.1),
  slowLatencyMs: envNumber('MAIL_SLOW_LATENCY_MS', 3500),
  slowJitterMs: envNumber('MAIL_SLOW_JITTER_MS', 1000),
  outageRate: envNumber('MAIL_OUTAGE_RATE', 0.1),
  outageCheckSeconds: envNumber('MAIL_OUTAGE_CHECK_SECONDS', 600),
  outageSeconds: envNumber('MAIL_OUTAGE_SECONDS', 180),
};

async function api(method, path, body) {
  const res = await fetch(cfg.toxiproxy + path, {
    method,
    headers: body ? { 'Content-Type': 'application/json' } : {},
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(5_000),
  });
  const text = await res.text();
  return { status: res.status, body: text };
}

async function waitForToxiproxy() {
  for (;;) {
    try {
      const r = await api('GET', '/version');
      if (r.status === 200) return;
    } catch { /* ещё не поднялся */ }
    log('waiting_for_toxiproxy', { url: cfg.toxiproxy });
    await sleep(2_000);
  }
}

async function ensureProxy() {
  const r = await api('GET', `/proxies/${cfg.proxy}`);
  if (r.status === 404) {
    const created = await api('POST', '/proxies', { name: cfg.proxy, listen: cfg.listen, upstream: cfg.upstream, enabled: true });
    log('proxy_created', { status: created.status });
  } else {
    await api('POST', `/proxies/${cfg.proxy}`, { enabled: true });
  }
}

async function configureSlowToxic() {
  await api('DELETE', `/proxies/${cfg.proxy}/toxics/slow`);
  if (cfg.slowRate <= 0) {
    log('slow_disabled');
    return;
  }
  const r = await api('POST', `/proxies/${cfg.proxy}/toxics`, {
    name: 'slow',
    type: 'latency',
    stream: 'downstream',
    toxicity: Math.min(1, cfg.slowRate),
    attributes: { latency: cfg.slowLatencyMs, jitter: cfg.slowJitterMs },
  });
  log('slow_configured', { status: r.status, rate: cfg.slowRate, latency_ms_per_reply: cfg.slowLatencyMs });
}

async function outageLoop() {
  if (cfg.outageRate <= 0) {
    log('outages_disabled');
    return;
  }
  for (;;) {
    await sleep(cfg.outageCheckSeconds * 1000);
    if (!chance(cfg.outageRate)) continue;
    try {
      await api('POST', `/proxies/${cfg.proxy}`, { enabled: false });
      log('outage_started', { seconds: cfg.outageSeconds });
      await sleep(cfg.outageSeconds * 1000);
    } finally {
      await api('POST', `/proxies/${cfg.proxy}`, { enabled: true }).catch((e) => log('outage_end_failed', { message: e.message }));
      log('outage_finished');
    }
  }
}

// Toxiproxy хранит toxics только в памяти, а из toxiproxy.json поднимает лишь сам прокси.
// Если Toxiproxy перезапустился, медленный SMTP пропал бы до перезапуска mail-chaos — поэтому раз в
// RECONCILE_SECONDS проверяем, что прокси и toxic «slow» на месте, и при необходимости восстанавливаем.
// Состояние enabled не трогаем: его выключают outageLoop и вручную через API Toxiproxy (см. README).
const RECONCILE_SECONDS = 10;

async function reconcile() {
  const r = await api('GET', `/proxies/${cfg.proxy}`);
  let toxics = [];
  if (r.status === 404) {
    await api('POST', '/proxies', { name: cfg.proxy, listen: cfg.listen, upstream: cfg.upstream, enabled: true });
    log('proxy_restored');
  } else if (r.status === 200) {
    toxics = JSON.parse(r.body).toxics || [];
  } else {
    return;
  }
  if (cfg.slowRate > 0 && !toxics.some((t) => t.name === 'slow')) {
    await configureSlowToxic();
    log('slow_restored');
  }
}

async function reconcileLoop() {
  for (;;) {
    await sleep(RECONCILE_SECONDS * 1000);
    // Toxiproxy может быть в процессе перезапуска — просто попробуем в следующий раз.
    await reconcile().catch((e) => log('reconcile_failed', { message: e.message }));
  }
}

(async () => {
  log('config', cfg);
  await waitForToxiproxy();
  await ensureProxy();
  await configureSlowToxic();
  // reconcileLoop бесконечный и держит процесс живым, даже если сбои отключены.
  reconcileLoop();
  await outageLoop();
})().catch((err) => {
  log('fatal', { message: err.message });
  process.exit(1);
});
