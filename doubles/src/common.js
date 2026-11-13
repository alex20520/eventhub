'use strict';

// Общие утилиты тестовых двойников. Без внешних зависимостей: только стандартная библиотека Node.js.

const http = require('node:http');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

function envNumber(name, def) {
  const raw = process.env[name];
  if (raw === undefined || raw === '') return def;
  const n = Number(raw);
  if (Number.isNaN(n)) throw new Error(`Переменная ${name} должна быть числом, получено: ${raw}`);
  return n;
}

function envString(name, def) {
  const raw = process.env[name];
  return raw === undefined || raw === '' ? def : raw;
}

function makeLogger(service) {
  return (event, data = {}) => {
    process.stdout.write(JSON.stringify({ ts: new Date().toISOString(), service, event, ...data }) + '\n');
  };
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const chance = (p) => Math.random() < p;
const randInt = (min, max) => Math.floor(min + Math.random() * (Math.max(min, max) - min + 1));
const uuid = () => crypto.randomUUID();
const nowIso = () => new Date().toISOString();

function readBody(req, limit = 1_000_000) {
  return new Promise((resolve, reject) => {
    let size = 0;
    const chunks = [];
    req.on('data', (chunk) => {
      size += chunk.length;
      if (size > limit) {
        reject(new HttpError(413, 'payload_too_large', 'Тело запроса больше 1 МБ'));
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
    req.on('error', reject);
  });
}

class HttpError extends Error {
  constructor(status, code, message, extra = {}) {
    super(message);
    this.status = status;
    this.code = code;
    this.extra = extra;
  }
}

function parseJson(raw) {
  if (raw === '') return {};
  try {
    const value = JSON.parse(raw);
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
      throw new Error('not an object');
    }
    return value;
  } catch {
    throw new HttpError(400, 'invalid_json', 'Тело запроса должно быть JSON-объектом');
  }
}

function sendJson(res, status, body, headers = {}) {
  if (res.headersSent || res.destroyed) return;
  const payload = JSON.stringify(body, null, 2);
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': Buffer.byteLength(payload),
    ...headers,
  });
  res.end(payload);
}

function sendHtml(res, status, html) {
  if (res.headersSent || res.destroyed) return;
  res.writeHead(status, { 'Content-Type': 'text/html; charset=utf-8', 'Content-Length': Buffer.byteLength(html) });
  res.end(html);
}

function redirect(res, location) {
  res.writeHead(303, { Location: location });
  res.end();
}

// Имитация «сервис не ответил»: держим соединение открытым и через hangSeconds обрываем его без ответа.
function hang(req, res, hangSeconds, log) {
  res.markedHang = true;
  log('chaos_timeout', { method: req.method, path: req.url, hang_seconds: hangSeconds });
  const timer = setTimeout(() => req.socket.destroy(), hangSeconds * 1000);
  req.socket.once('close', () => clearTimeout(timer));
}

// Хранилище состояния в JSON-файле: переживает перезапуск контейнера.
class JsonStore {
  constructor(file, initial) {
    this.file = file;
    this.initial = initial;
    this.data = structuredClone(initial);
    if (file && fs.existsSync(file)) {
      try {
        this.data = { ...structuredClone(initial), ...JSON.parse(fs.readFileSync(file, 'utf8')) };
      } catch {
        this.data = structuredClone(initial);
      }
    }
  }

  save() {
    if (this.timer) { clearTimeout(this.timer); this.timer = null; }
    if (!this.file) return;
    fs.mkdirSync(path.dirname(this.file), { recursive: true });
    const tmp = `${this.file}.tmp`;
    fs.writeFileSync(tmp, JSON.stringify(this.data));
    fs.renameSync(tmp, this.file);
  }

  // Отложенное сохранение: не чаще раза в 500 мс, чтобы нагрузочные тесты не упирались в диск.
  touch() {
    if (this.timer || !this.file) return;
    this.timer = setTimeout(() => { this.timer = null; this.save(); }, 500);
  }

  reset() {
    this.data = structuredClone(this.initial);
    this.save();
  }
}

// Простой маршрутизатор: шаблоны вида /v1/payments/:id.
function makeRouter() {
  const routes = [];
  const add = (method, pattern, handler) => {
    const keys = [];
    const regex = new RegExp(
      '^' + pattern.replace(/\/:([a-z_]+)/g, (_, key) => { keys.push(key); return '/([^/]+)'; }) + '/?$'
    );
    routes.push({ method, regex, keys, handler });
  };
  const match = (method, pathname) => {
    let pathMatched = false;
    for (const route of routes) {
      const m = route.regex.exec(pathname);
      if (!m) continue;
      pathMatched = true;
      if (route.method !== method) continue;
      const params = {};
      route.keys.forEach((key, i) => { params[key] = decodeURIComponent(m[i + 1]); });
      return { handler: route.handler, params };
    }
    return { handler: null, pathMatched };
  };
  return { add, match };
}

function createServer({ router, log, port, store }) {
  const server = http.createServer(async (req, res) => {
    const started = Date.now();
    const url = new URL(req.url, 'http://localhost');
    res.on('finish', () => {
      log('request', { method: req.method, path: url.pathname, status: res.statusCode, ms: Date.now() - started });
    });
    try {
      const { handler, params, pathMatched } = router.match(req.method, url.pathname);
      if (!handler) {
        throw pathMatched
          ? new HttpError(405, 'method_not_allowed', 'Метод не поддерживается')
          : new HttpError(404, 'not_found', 'Ресурс не найден');
      }
      await handler({ req, res, params, query: url.searchParams });
    } catch (err) {
      if (res.markedHang) return;
      if (err instanceof HttpError) {
        sendJson(res, err.status, { error: err.code, message: err.message, ...err.extra });
      } else {
        log('unhandled_error', { message: err.message, stack: err.stack });
        sendJson(res, 500, { error: 'internal_error', message: 'Внутренняя ошибка двойника' });
      }
    }
  });
  server.requestTimeout = 0;
  server.headersTimeout = 60_000;
  server.keepAliveTimeout = 5_000;
  server.listen(port, '0.0.0.0', () => log('started', { port }));
  const shutdown = () => {
    if (store) store.save();
    server.close(() => process.exit(0));
    setTimeout(() => process.exit(0), 2_000).unref();
  };
  process.on('SIGTERM', shutdown);
  process.on('SIGINT', shutdown);
  return server;
}

// Настройки сбоев: значения из переменных окружения, менять можно на лету через PUT /_admin/chaos.
function makeChaos(spec) {
  const values = {};
  for (const [key, { env, def }] of Object.entries(spec)) values[key] = envNumber(env, def);
  const update = (patch) => {
    if (patch === null || typeof patch !== 'object') throw new HttpError(400, 'invalid_chaos', 'Нужен JSON-объект');
    for (const [key, value] of Object.entries(patch)) {
      if (!(key in spec)) throw new HttpError(400, 'unknown_chaos_key', `Неизвестный параметр ${key}`, { allowed: Object.keys(spec) });
      if (typeof value !== 'number' || Number.isNaN(value) || value < 0) {
        throw new HttpError(400, 'invalid_chaos_value', `Параметр ${key} должен быть неотрицательным числом`);
      }
      if (key.endsWith('_rate') && value > 1) throw new HttpError(400, 'invalid_chaos_value', `Параметр ${key} — доля от 0 до 1`);
    }
    Object.assign(values, patch);
    return values;
  };
  const reset = () => {
    for (const [key, { env, def }] of Object.entries(spec)) values[key] = envNumber(env, def);
    return values;
  };
  return { values, update, reset };
}

function registerAdmin(router, { store, chaos, log, extra = {} }) {
  router.add('GET', '/health', ({ res }) => sendJson(res, 200, { status: 'ok' }));
  router.add('GET', '/_admin/state', ({ res }) => sendJson(res, 200, store.data));
  router.add('POST', '/_admin/reset', ({ res }) => {
    store.reset();
    log('admin_reset');
    sendJson(res, 200, { status: 'reset' });
  });
  router.add('GET', '/_admin/chaos', ({ res }) => sendJson(res, 200, chaos.values));
  router.add('PUT', '/_admin/chaos', async ({ req, res }) => {
    const patch = parseJson(await readBody(req));
    const values = chaos.update(patch);
    log('admin_chaos_updated', { chaos: values });
    sendJson(res, 200, values);
  });
  router.add('POST', '/_admin/chaos/reset', ({ res }) => {
    const values = chaos.reset();
    log('admin_chaos_reset', { chaos: values });
    sendJson(res, 200, values);
  });
  for (const [route, handler] of Object.entries(extra)) {
    const [method, pattern] = route.split(' ');
    router.add(method, pattern, handler);
  }
}

module.exports = {
  envNumber, envString, makeLogger, sleep, chance, randInt, uuid, nowIso,
  readBody, parseJson, sendJson, sendHtml, redirect, hang, HttpError,
  JsonStore, makeRouter, createServer, makeChaos, registerAdmin,
};
