'use strict';

// Тестовый двойник платёжного шлюза EventHub.
// Платёж → страница оплаты → уведомление (webhook) на сервер магазина. Возвраты. Сбои — через переменные окружения.

const crypto = require('node:crypto');
const {
  envNumber, envString, makeLogger, sleep, chance, randInt, uuid, nowIso,
  readBody, parseJson, sendJson, sendHtml, redirect, hang, HttpError,
  JsonStore, makeRouter, createServer, makeChaos, registerAdmin,
} = require('./common');

const log = makeLogger('gateway');

const config = {
  port: envNumber('PORT', 8080),
  shopId: envString('GATEWAY_SHOP_ID', 'eventhub-shop'),
  secret: envString('GATEWAY_SECRET', 'test_secret_change_me'),
  publicUrl: envString('GATEWAY_PUBLIC_URL', 'http://localhost:8081').replace(/\/$/, ''),
  webhookUrl: envString('GATEWAY_WEBHOOK_URL', ''),
  paymentTtlMinutes: envNumber('GATEWAY_PAYMENT_TTL_MINUTES', 60),
  stateFile: envString('STATE_FILE', '/data/gateway.json'),
};

const chaos = makeChaos({
  latency_max_ms: { env: 'GATEWAY_LATENCY_MAX_MS', def: 300 },
  error_rate: { env: 'GATEWAY_ERROR_RATE', def: 0.01 },
  timeout_rate: { env: 'GATEWAY_TIMEOUT_RATE', def: 0.01 },
  timeout_commit_rate: { env: 'GATEWAY_TIMEOUT_COMMIT_RATE', def: 0.5 },
  hang_seconds: { env: 'GATEWAY_HANG_SECONDS', def: 120 },
  webhook_delay_max_seconds: { env: 'GATEWAY_WEBHOOK_DELAY_MAX_SECONDS', def: 3 },
  webhook_late_rate: { env: 'GATEWAY_WEBHOOK_LATE_RATE', def: 0.1 },
  webhook_late_max_seconds: { env: 'GATEWAY_WEBHOOK_LATE_MAX_SECONDS', def: 600 },
  webhook_duplicate_rate: { env: 'GATEWAY_WEBHOOK_DUPLICATE_RATE', def: 0.1 },
  webhook_max_attempts: { env: 'GATEWAY_WEBHOOK_MAX_ATTEMPTS', def: 8 },
});

// outbox — запланированные доставки уведомлений: хранятся в состоянии, чтобы пережить перезапуск шлюза.
const store = new JsonStore(config.stateFile, { payments: {}, refunds: {}, idempotency: {}, deliveries: [], outbox: {} });
const db = () => store.data;

// ---------- деньги ----------

function parseAmount(amount, field = 'amount') {
  if (!amount || typeof amount !== 'object') throw new HttpError(400, 'invalid_request', `Поле ${field} обязательно: {"value": "1500.00", "currency": "RUB"}`);
  const { value, currency } = amount;
  if (typeof value !== 'string' || !/^\d{1,9}(\.\d{1,2})?$/.test(value)) {
    throw new HttpError(400, 'invalid_request', `${field}.value — строка с суммой, например "1500.00"`);
  }
  if (currency !== 'RUB') throw new HttpError(400, 'invalid_request', `${field}.currency — только "RUB"`);
  const kopecks = Math.round(Number(value) * 100);
  if (kopecks <= 0) throw new HttpError(400, 'invalid_request', `${field}.value должно быть больше нуля`);
  return kopecks;
}

const money = (kopecks) => ({ value: (kopecks / 100).toFixed(2), currency: 'RUB' });

// ---------- представления ----------

function paymentView(p) {
  const view = {
    id: p.id,
    status: p.status,
    paid: p.status === 'succeeded',
    amount: money(p.amount),
    refunded_amount: money(p.refunded),
    description: p.description,
    metadata: p.metadata,
    confirmation: { type: 'redirect', confirmation_url: `${config.publicUrl}/pay/${p.id}` },
    created_at: p.created_at,
    expires_at: p.expires_at,
    test: true,
  };
  if (p.captured_at) view.captured_at = p.captured_at;
  if (p.cancellation_details) view.cancellation_details = p.cancellation_details;
  return view;
}

function refundView(r) {
  return {
    id: r.id,
    payment_id: r.payment_id,
    status: r.status,
    amount: money(r.amount),
    description: r.description,
    created_at: r.created_at,
  };
}

// ---------- авторизация и идемпотентность ----------

function requireAuth(req) {
  const header = req.headers.authorization || '';
  const expected = 'Basic ' + Buffer.from(`${config.shopId}:${config.secret}`).toString('base64');
  if (header.length !== expected.length || !crypto.timingSafeEqual(Buffer.from(header), Buffer.from(expected))) {
    throw new HttpError(401, 'unauthorized', 'Нужен заголовок Authorization: Basic base64(shop_id:secret)');
  }
}

function idempotencyLookup(scope, req, rawBody) {
  const key = req.headers['idempotency-key'];
  if (!key) throw new HttpError(400, 'idempotency_key_required', 'Нужен заголовок Idempotency-Key');
  if (String(key).length > 64) throw new HttpError(400, 'invalid_request', 'Idempotency-Key — не длиннее 64 символов');
  const id = `${scope}:${key}`;
  const hash = crypto.createHash('sha256').update(rawBody).digest('hex');
  const saved = db().idempotency[id];
  if (saved && saved.hash !== hash) {
    throw new HttpError(409, 'idempotency_key_reused', 'Этот Idempotency-Key уже использован с другим телом запроса');
  }
  return { id, hash, saved };
}

function idempotencySave({ id, hash }, status, body) {
  db().idempotency[id] = { hash, status, body, created_at: nowIso() };
}

// Запросы, которые ещё обрабатываются: ключ → { hash, done }. Без этого параллельные запросы с одним
// Idempotency-Key проходили проверку до задержки applyChaos и каждый создавал свой платёж.
const inflight = new Map();

// Повтор с тем же ключом, пока первый запрос в работе, ждёт его и отдаёт тот же результат.
// Если первый запрос завис без результата (сбой timeout), повтор выполняется сам.
async function withIdempotency(scope, req, raw, res, work) {
  let idem;
  for (;;) {
    idem = idempotencyLookup(scope, req, raw);
    if (idem.saved) return sendJson(res, idem.saved.status, idem.saved.body);
    const running = inflight.get(idem.id);
    if (!running) break;
    if (running.hash !== idem.hash) {
      throw new HttpError(409, 'idempotency_key_reused', 'Этот Idempotency-Key уже использован с другим телом запроса');
    }
    await running.done;
  }
  let release;
  inflight.set(idem.id, { hash: idem.hash, done: new Promise((resolve) => { release = resolve; }) });
  try {
    await work(idem);
  } finally {
    inflight.delete(idem.id);
    release();
  }
}

// ---------- сбои ----------

// Возвращает 'ok' | 'timeout_commit' | 'timeout'. Ошибку 500 бросает сам.
async function applyChaos(req, res) {
  const c = chaos.values;
  await sleep(randInt(0, c.latency_max_ms));
  if (chance(c.error_rate)) {
    log('chaos_error', { method: req.method, path: req.url });
    throw new HttpError(chance(0.5) ? 500 : 503, 'gateway_unavailable', 'Шлюз временно недоступен');
  }
  if (chance(c.timeout_rate)) return chance(c.timeout_commit_rate) ? 'timeout_commit' : 'timeout';
  return 'ok';
}

// ---------- уведомления ----------

function sign(body) {
  return 'sha256=' + crypto.createHmac('sha256', config.secret).update(body).digest('hex');
}

function recordDelivery(entry) {
  const list = db().deliveries;
  list.push(entry);
  if (list.length > 2000) list.splice(0, list.length - 2000);
  store.touch();
}

// Каждая попытка доставки сначала записывается в outbox, а таймер только «будит» её.
// После перезапуска шлюза незавершённые попытки поднимаются из outbox (см. restoreOutbox).
function scheduleDelivery(event, url, attempt, copy, delaySeconds) {
  const jobId = uuid();
  db().outbox[jobId] = { event, url, attempt, copy, due_at: Date.now() + delaySeconds * 1000 };
  store.touch();
  armDelivery(jobId);
}

function armDelivery(jobId) {
  const job = db().outbox[jobId];
  if (!job) return;
  setTimeout(() => deliver(jobId), Math.max(0, job.due_at - Date.now()));
}

function restoreOutbox() {
  const ids = Object.keys(db().outbox);
  ids.forEach(armDelivery);
  if (ids.length) log('outbox_restored', { pending_deliveries: ids.length });
}

async function deliver(jobId) {
  const job = db().outbox[jobId];
  if (!job) return; // состояние очистили через /_admin/reset
  const { event, url, attempt, copy } = job;
  const body = JSON.stringify(event);
  const started = Date.now();
  let status = null;
  let error = null;
  try {
    const response = await fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'User-Agent': 'EventHub-TestGateway/1.0',
        'X-Gateway-Event-Id': event.id,
        'X-Gateway-Signature': sign(body),
      },
      body,
      signal: AbortSignal.timeout(10_000),
    });
    status = response.status;
    await response.arrayBuffer().catch(() => {});
  } catch (err) {
    error = err.name === 'TimeoutError' ? 'timeout_10s' : err.cause?.code || err.message;
  }
  // Пока шли запросом, состояние могли очистить: тогда попытку не записываем и не повторяем.
  if (db().outbox[jobId] !== job) return;
  delete db().outbox[jobId];
  const ok = status !== null && status >= 200 && status < 300;
  const entry = { at: nowIso(), event_id: event.id, event: event.event, object_id: event.object.id, url, attempt, copy, status, error, ok, ms: Date.now() - started };
  recordDelivery(entry);
  log('webhook_attempt', entry);
  if (!ok && attempt < chaos.values.webhook_max_attempts) {
    const delay = Math.min(300, 5 * 2 ** (attempt - 1));
    scheduleDelivery(event, url, attempt + 1, copy, delay);
  }
}

function emit(type, object, notificationUrl) {
  const url = notificationUrl || config.webhookUrl;
  const event = { id: uuid(), type: 'notification', event: type, created_at: nowIso(), object };
  if (!url) {
    log('webhook_skipped', { event: type, object_id: object.id, reason: 'нет notification_url в платеже и GATEWAY_WEBHOOK_URL' });
    return;
  }
  const c = chaos.values;
  const late = chance(c.webhook_late_rate);
  const delay = late
    ? randInt(Math.max(c.webhook_delay_max_seconds, 30), c.webhook_late_max_seconds)
    : randInt(0, c.webhook_delay_max_seconds);
  log('webhook_scheduled', { event_id: event.id, event: type, object_id: object.id, delay_seconds: delay, late });
  scheduleDelivery(event, url, 1, 'original', delay);
  if (chance(c.webhook_duplicate_rate)) {
    const dupDelay = randInt(1, Math.max(5, Math.min(c.webhook_late_max_seconds, 120)));
    log('webhook_duplicate_scheduled', { event_id: event.id, delay_seconds: dupDelay });
    scheduleDelivery(event, url, 1, 'duplicate', dupDelay);
  }
}

// ---------- переходы статусов ----------

function getPayment(id) {
  const p = db().payments[id];
  if (!p) throw new HttpError(404, 'not_found', `Платёж ${id} не найден`);
  expireIfNeeded(p);
  return p;
}

function expireIfNeeded(p) {
  if (p.status === 'pending' && Date.parse(p.expires_at) <= Date.now()) {
    cancelPayment(p, 'expired_on_confirmation');
  }
}

function succeedPayment(p) {
  if (p.status !== 'pending') throw new HttpError(409, 'invalid_status', `Платёж в статусе ${p.status}`);
  p.status = 'succeeded';
  p.captured_at = nowIso();
  store.touch();
  log('payment_succeeded', { payment_id: p.id });
  emit('payment.succeeded', paymentView(p), p.notification_url);
}

function cancelPayment(p, reason) {
  if (p.status !== 'pending') throw new HttpError(409, 'invalid_status', `Платёж в статусе ${p.status}`);
  p.status = 'canceled';
  p.cancellation_details = { party: reason === 'expired_on_confirmation' ? 'gateway' : 'payer', reason };
  store.touch();
  log('payment_canceled', { payment_id: p.id, reason });
  emit('payment.canceled', paymentView(p), p.notification_url);
}

setInterval(() => {
  for (const p of Object.values(db().payments)) expireIfNeeded(p);
}, 5_000).unref();

// ---------- маршруты ----------

const router = makeRouter();

router.add('POST', '/v1/payments', async ({ req, res }) => {
  requireAuth(req);
  const raw = await readBody(req);
  const body = parseJson(raw);
  await withIdempotency('payments', req, raw, res, (idem) => createPayment(req, res, body, idem));
});

async function createPayment(req, res, body, idem) {
  const amount = parseAmount(body.amount);
  if (body.description !== undefined && (typeof body.description !== 'string' || body.description.length > 128)) {
    throw new HttpError(400, 'invalid_request', 'description — строка до 128 символов');
  }
  if (body.metadata !== undefined && (typeof body.metadata !== 'object' || Array.isArray(body.metadata) || body.metadata === null || Object.keys(body.metadata).length > 16)) {
    throw new HttpError(400, 'invalid_request', 'metadata — объект, не больше 16 ключей');
  }
  for (const field of ['return_url', 'notification_url']) {
    if (body[field] !== undefined && !/^https?:\/\//.test(String(body[field]))) {
      throw new HttpError(400, 'invalid_request', `${field} — абсолютный http(s)-адрес`);
    }
  }

  const outcome = await applyChaos(req, res);
  if (outcome === 'timeout') return hang(req, res, chaos.values.hang_seconds, log);

  const created = Date.now();
  const p = {
    id: uuid(),
    status: 'pending',
    amount,
    refunded: 0,
    description: body.description ?? null,
    metadata: body.metadata ?? {},
    return_url: body.return_url ?? null,
    notification_url: body.notification_url ?? null,
    created_at: new Date(created).toISOString(),
    expires_at: new Date(created + config.paymentTtlMinutes * 60_000).toISOString(),
  };
  db().payments[p.id] = p;
  const view = paymentView(p);
  idempotencySave(idem, 200, view);
  store.touch();
  log('payment_created', { payment_id: p.id, amount: view.amount.value, metadata: p.metadata });

  if (outcome === 'timeout_commit') return hang(req, res, chaos.values.hang_seconds, log);
  sendJson(res, 200, view);
}

router.add('GET', '/v1/payments/:id', async ({ req, res, params }) => {
  requireAuth(req);
  const outcome = await applyChaos(req, res);
  if (outcome !== 'ok') return hang(req, res, chaos.values.hang_seconds, log);
  sendJson(res, 200, paymentView(getPayment(params.id)));
});

router.add('POST', '/v1/refunds', async ({ req, res }) => {
  requireAuth(req);
  const raw = await readBody(req);
  const body = parseJson(raw);
  await withIdempotency('refunds', req, raw, res, (idem) => createRefund(req, res, body, idem));
});

function checkRefundable(p, amount) {
  if (p.status !== 'succeeded') throw new HttpError(409, 'invalid_status', `Вернуть можно только оплаченный платёж, статус: ${p.status}`);
  if (p.refunded + amount > p.amount) {
    throw new HttpError(409, 'refund_exceeds_payment', `Можно вернуть не больше ${money(p.amount - p.refunded).value} RUB`);
  }
}

async function createRefund(req, res, body, idem) {
  if (typeof body.payment_id !== 'string') throw new HttpError(400, 'invalid_request', 'payment_id обязателен');
  const p = getPayment(body.payment_id);
  const amount = parseAmount(body.amount);
  checkRefundable(p, amount);

  const outcome = await applyChaos(req, res);
  if (outcome === 'timeout') return hang(req, res, chaos.values.hang_seconds, log);
  // За время задержки мог пройти параллельный возврат по этому платежу: проверяем остаток ещё раз,
  // уже без await до изменения состояния.
  checkRefundable(p, amount);

  const r = {
    id: uuid(),
    payment_id: p.id,
    status: 'succeeded',
    amount,
    description: typeof body.description === 'string' ? body.description.slice(0, 250) : null,
    created_at: nowIso(),
  };
  db().refunds[r.id] = r;
  p.refunded += amount;
  const view = refundView(r);
  idempotencySave(idem, 200, view);
  store.touch();
  log('refund_succeeded', { refund_id: r.id, payment_id: p.id, amount: view.amount.value });
  emit('refund.succeeded', view, p.notification_url);

  if (outcome === 'timeout_commit') return hang(req, res, chaos.values.hang_seconds, log);
  sendJson(res, 200, view);
}

router.add('GET', '/v1/refunds/:id', async ({ req, res, params }) => {
  requireAuth(req);
  const outcome = await applyChaos(req, res);
  if (outcome !== 'ok') return hang(req, res, chaos.values.hang_seconds, log);
  const r = db().refunds[params.id];
  if (!r) throw new HttpError(404, 'not_found', `Возврат ${params.id} не найден`);
  sendJson(res, 200, refundView(r));
});

// Тестовые ручки для автотестов: «пользователь оплатил» / «пользователь отказался» без браузера. Без сбоев.
router.add('POST', '/v1/test/payments/:id/succeed', ({ req, res, params }) => {
  requireAuth(req);
  const p = getPayment(params.id);
  succeedPayment(p);
  sendJson(res, 200, paymentView(p));
});

router.add('POST', '/v1/test/payments/:id/cancel', ({ req, res, params }) => {
  requireAuth(req);
  const p = getPayment(params.id);
  cancelPayment(p, 'canceled_by_payer');
  sendJson(res, 200, paymentView(p));
});

// Страница оплаты для пользователя.
const escapeHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));

function page(title, inner) {
  return `<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>${escapeHtml(title)}</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f4f2fa;color:#141118;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px}
.card{background:#fff;border-radius:16px;padding:32px;max-width:420px;width:100%;box-shadow:0 8px 32px rgba(20,17,24,.08)}
h1{font-size:20px;margin:0 0 8px}.muted{color:#6e6880;font-size:14px}.sum{font-size:32px;font-weight:700;margin:24px 0}
.row{display:flex;gap:12px;margin-top:24px}button{flex:1;font:inherit;font-weight:600;border:0;border-radius:10px;padding:14px;cursor:pointer}
.pay{background:#6d3fe0;color:#fff}.decline{background:#ece8f6;color:#141118}a{color:#6d3fe0}
</style></head><body><main class="card">${inner}</main></body></html>`;
}

router.add('GET', '/pay/:id', ({ res, params }) => {
  const p = db().payments[params.id];
  if (!p) return sendHtml(res, 404, page('Платёж не найден', '<h1>Платёж не найден</h1>'));
  expireIfNeeded(p);
  const back = p.return_url ? `<p><a href="${escapeHtml(p.return_url)}">Вернуться в магазин</a></p>` : '';
  if (p.status !== 'pending') {
    const text = { succeeded: 'Платёж уже оплачен.', canceled: 'Платёж отменён или истёк.' }[p.status] || p.status;
    return sendHtml(res, 200, page('Тестовая оплата', `<h1>Тестовая оплата</h1><p>${text}</p>${back}`));
  }
  sendHtml(res, 200, page('Тестовая оплата', `
<h1>Тестовая оплата</h1>
<p class="muted">Тестовый шлюз EventHub. Настоящие деньги не списываются.</p>
<div class="sum">${money(p.amount).value} ₽</div>
<p>${escapeHtml(p.description || '')}</p>
<p class="muted">Оплатить до ${escapeHtml(p.expires_at)}</p>
<div class="row">
<form method="post" action="/pay/${p.id}/decline" style="flex:1;display:flex"><button class="decline" type="submit">Отказаться</button></form>
<form method="post" action="/pay/${p.id}/confirm" style="flex:1;display:flex"><button class="pay" type="submit">Оплатить</button></form>
</div>`));
});

function finishPage(res, p, text) {
  if (p.return_url) return redirect(res, p.return_url);
  sendHtml(res, 200, page('Тестовая оплата', `<h1>Тестовая оплата</h1><p>${text}</p>`));
}

router.add('POST', '/pay/:id/confirm', async ({ req, res, params }) => {
  await readBody(req);
  const p = getPayment(params.id);
  if (p.status === 'pending') succeedPayment(p);
  finishPage(res, p, p.status === 'succeeded' ? 'Оплата прошла. Можно закрыть страницу.' : 'Платёж отменён или истёк.');
});

router.add('POST', '/pay/:id/decline', async ({ req, res, params }) => {
  await readBody(req);
  const p = getPayment(params.id);
  if (p.status === 'pending') cancelPayment(p, 'canceled_by_payer');
  finishPage(res, p, 'Оплата отменена.');
});

// Служебные ручки для проверяющих и отладки.
registerAdmin(router, {
  store,
  chaos,
  log,
  extra: {
    'GET /_admin/deliveries': ({ res, query }) => {
      const limit = Math.min(Number(query.get('limit')) || 100, 2000);
      sendJson(res, 200, db().deliveries.slice(-limit));
    },
    // Сводка для проверки «нет двойных списаний»: платежи группируются по ключу metadata (по умолчанию order_id).
    'GET /_admin/summary': ({ res, query }) => {
      const key = query.get('group_by') || 'order_id';
      const payments = Object.values(db().payments);
      const byStatus = {};
      const groups = {};
      for (const p of payments) {
        byStatus[p.status] = (byStatus[p.status] || 0) + 1;
        const value = p.metadata?.[key];
        if (value === undefined) continue;
        const charged = p.status === 'succeeded' && p.refunded < p.amount;
        (groups[value] ||= { charged: 0, payments: [] });
        if (charged) groups[value].charged += 1;
        groups[value].payments.push({ id: p.id, status: p.status, amount: money(p.amount).value, refunded: money(p.refunded).value });
      }
      const multipleCharges = Object.entries(groups)
        .filter(([, g]) => g.charged > 1)
        .map(([value, g]) => ({ [key]: value, ...g }));
      sendJson(res, 200, {
        payments_total: payments.length,
        payments_by_status: byStatus,
        refunds_total: Object.keys(db().refunds).length,
        group_by: `metadata.${key}`,
        groups_total: Object.keys(groups).length,
        multiple_charges: multipleCharges,
      });
    },
  },
});

restoreOutbox();
createServer({ router, log, port: config.port, store });
log('config', { shop_id: config.shopId, public_url: config.publicUrl, webhook_url: config.webhookUrl || null, chaos: chaos.values });
