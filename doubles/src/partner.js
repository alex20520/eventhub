'use strict';

// Тестовый двойник API партнёра: выпуск и отмена билетов на партнёрские воркшопы.
// Поведение как у партнёра в проде: медленно отвечает, иногда молчит, иногда ошибается,
// а на повторный запрос по тому же заказу может выпустить ещё один билет.

const crypto = require('node:crypto');
const {
  envNumber, envString, makeLogger, sleep, chance, randInt, uuid, nowIso,
  readBody, parseJson, sendJson, hang, HttpError,
  JsonStore, makeRouter, createServer, makeChaos, registerAdmin,
} = require('./common');

const log = makeLogger('partner');

const config = {
  port: envNumber('PORT', 8080),
  apiKey: envString('PARTNER_API_KEY', 'partner_test_key'),
  stateFile: envString('STATE_FILE', '/data/partner.json'),
};

const chaos = makeChaos({
  fast_latency_max_ms: { env: 'PARTNER_FAST_LATENCY_MAX_MS', def: 300 },
  slow_rate: { env: 'PARTNER_SLOW_RATE', def: 0.3 },
  slow_max_seconds: { env: 'PARTNER_SLOW_MAX_SECONDS', def: 30 },
  error_rate: { env: 'PARTNER_ERROR_RATE', def: 0.05 },
  timeout_rate: { env: 'PARTNER_TIMEOUT_RATE', def: 0.1 },
  timeout_commit_rate: { env: 'PARTNER_TIMEOUT_COMMIT_RATE', def: 0.5 },
  hang_seconds: { env: 'PARTNER_HANG_SECONDS', def: 120 },
  duplicate_rate: { env: 'PARTNER_DUPLICATE_RATE', def: 0.3 },
});

const store = new JsonStore(config.stateFile, { tickets: {} });
const db = () => store.data;

function requireAuth(req) {
  const key = String(req.headers['x-api-key'] || '');
  if (key.length !== config.apiKey.length || !crypto.timingSafeEqual(Buffer.from(key), Buffer.from(config.apiKey))) {
    throw new HttpError(401, 'unauthorized', 'Нужен заголовок X-Api-Key');
  }
}

async function applyChaos(req) {
  const c = chaos.values;
  const slow = chance(c.slow_rate);
  const delay = slow ? randInt(5_000, Math.max(5_000, c.slow_max_seconds * 1000)) : randInt(0, c.fast_latency_max_ms);
  if (slow) log('chaos_slow', { method: req.method, path: req.url, delay_ms: delay });
  await sleep(delay);
  if (chance(c.error_rate)) {
    log('chaos_error', { method: req.method, path: req.url });
    throw new HttpError(chance(0.5) ? 500 : 502, 'partner_error', 'Ошибка на стороне партнёра');
  }
  if (chance(c.timeout_rate)) return chance(c.timeout_commit_rate) ? 'timeout_commit' : 'timeout';
  return 'ok';
}

const activeTicketsFor = (orderId) =>
  Object.values(db().tickets).filter((t) => t.order_id === orderId && t.status === 'issued');

function issue(body) {
  const t = {
    ticket_id: 'T-' + uuid().slice(0, 8).toUpperCase(),
    order_id: body.order_id,
    event_id: body.event_id,
    attendee: { name: body.attendee.name, email: body.attendee.email },
    status: 'issued',
    issued_at: nowIso(),
    canceled_at: null,
  };
  db().tickets[t.ticket_id] = t;
  store.touch();
  log('ticket_issued', { ticket_id: t.ticket_id, order_id: t.order_id });
  return t;
}

function validateIssue(body) {
  const bad = (message) => new HttpError(400, 'invalid_request', message);
  if (typeof body.order_id !== 'string' || body.order_id.length < 1 || body.order_id.length > 100) throw bad('order_id — строка до 100 символов');
  if (typeof body.event_id !== 'string' || body.event_id.length < 1 || body.event_id.length > 100) throw bad('event_id — строка до 100 символов');
  const a = body.attendee;
  if (!a || typeof a !== 'object' || typeof a.name !== 'string' || !a.name.trim()) throw bad('attendee.name обязателен');
  if (typeof a.email !== 'string' || !/^[^@\s]+@[^@\s]+$/.test(a.email)) throw bad('attendee.email — корректный e-mail');
}

const router = makeRouter();

router.add('POST', '/api/v1/tickets', async ({ req, res }) => {
  requireAuth(req);
  const body = parseJson(await readBody(req));
  validateIssue(body);

  const outcome = await applyChaos(req);
  if (outcome === 'timeout') return hang(req, res, chaos.values.hang_seconds, log);

  const existing = activeTicketsFor(body.order_id);
  let result;
  if (existing.length === 0 || chance(chaos.values.duplicate_rate)) {
    if (existing.length > 0) log('chaos_duplicate_ticket', { order_id: body.order_id, existing: existing.map((t) => t.ticket_id) });
    result = { status: 201, body: issue(body) };
  } else {
    result = { status: 409, body: { error: 'already_issued', message: 'По этому заказу билет уже выпущен', ticket_id: existing[0].ticket_id } };
  }

  if (outcome === 'timeout_commit') return hang(req, res, chaos.values.hang_seconds, log);
  sendJson(res, result.status, result.body);
});

router.add('GET', '/api/v1/tickets', async ({ req, res, query }) => {
  requireAuth(req);
  const orderId = query.get('order_id');
  if (!orderId) throw new HttpError(400, 'invalid_request', 'Нужен параметр order_id');
  const outcome = await applyChaos(req);
  if (outcome !== 'ok') return hang(req, res, chaos.values.hang_seconds, log);
  sendJson(res, 200, { items: Object.values(db().tickets).filter((t) => t.order_id === orderId) });
});

router.add('GET', '/api/v1/tickets/:id', async ({ req, res, params }) => {
  requireAuth(req);
  const outcome = await applyChaos(req);
  if (outcome !== 'ok') return hang(req, res, chaos.values.hang_seconds, log);
  const t = db().tickets[params.id];
  if (!t) throw new HttpError(404, 'not_found', `Билет ${params.id} не найден`);
  sendJson(res, 200, t);
});

router.add('POST', '/api/v1/tickets/:id/cancel', async ({ req, res, params }) => {
  requireAuth(req);
  await readBody(req);
  const t = db().tickets[params.id];
  if (!t) throw new HttpError(404, 'not_found', `Билет ${params.id} не найден`);

  const outcome = await applyChaos(req);
  if (outcome === 'timeout') return hang(req, res, chaos.values.hang_seconds, log);

  if (t.status === 'issued') {
    t.status = 'canceled';
    t.canceled_at = nowIso();
    store.touch();
    log('ticket_canceled', { ticket_id: t.ticket_id, order_id: t.order_id });
  }

  if (outcome === 'timeout_commit') return hang(req, res, chaos.values.hang_seconds, log);
  sendJson(res, 200, t);
});

registerAdmin(router, {
  store,
  chaos,
  log,
  extra: {
    // Сводка для проверки «нет лишних билетов»: заказы, по которым активно больше одного билета.
    'GET /_admin/summary': ({ res }) => {
      const tickets = Object.values(db().tickets);
      const byOrder = {};
      for (const t of tickets) {
        if (t.status !== 'issued') continue;
        (byOrder[t.order_id] ||= []).push(t.ticket_id);
      }
      sendJson(res, 200, {
        tickets_total: tickets.length,
        tickets_issued: tickets.filter((t) => t.status === 'issued').length,
        tickets_canceled: tickets.filter((t) => t.status === 'canceled').length,
        orders_with_active_tickets: Object.keys(byOrder).length,
        orders_with_duplicate_tickets: Object.entries(byOrder)
          .filter(([, ids]) => ids.length > 1)
          .map(([order_id, ticket_ids]) => ({ order_id, ticket_ids })),
      });
    },
  },
});

createServer({ router, log, port: config.port, store });
log('config', { chaos: chaos.values });
