import express from 'express';
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import QRCode from 'qrcode';
import pino from 'pino';
import makeWASocket, {
  DisconnectReason,
  fetchLatestBaileysVersion,
  useMultiFileAuthState,
  delay,
  jidEncode,
  jidNormalizedUser,
} from '@whiskeysockets/baileys';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

const configPath = process.env.ERP_WHATSAPP_CONFIG
  ?? path.resolve(__dirname, '../../storage/app/whatsapp/gateway-config.json');

function loadConfig() {
  if (!fs.existsSync(configPath)) {
    throw new Error(`Arquivo de configuração não encontrado: ${configPath}`);
  }

  const raw = fs.readFileSync(configPath, 'utf8');
  const parsed = JSON.parse(raw);

  return {
    port: Number(parsed.port ?? 8091),
    key: String(parsed.key ?? ''),
    sessionsPath: String(parsed.sessionsPath ?? path.resolve(__dirname, '../../storage/app/whatsapp/sessions')),
    host: String(parsed.host ?? '127.0.0.1'),
  };
}

const runtimeConfig = loadConfig();

function readJsonVersion(filePath) {
  try {
    const data = JSON.parse(fs.readFileSync(filePath, 'utf8'));

    return typeof data.version === 'string' ? data.version : '';
  } catch {
    return '';
  }
}

/** Laravel usa LOG_LEVEL=warning; o pino só aceita warn. */
function pinoLogLevel(raw) {
  const value = String(raw ?? 'warn').trim().toLowerCase();

  if (value === 'warning') {
    return 'warn';
  }

  if (['fatal', 'error', 'warn', 'info', 'debug', 'trace', 'silent'].includes(value)) {
    return value;
  }

  return 'warn';
}

const GATEWAY_VERSION = readJsonVersion(path.join(__dirname, 'package.json'));
const BAILEYS_VERSION = readJsonVersion(path.join(
  __dirname,
  'node_modules',
  '@whiskeysockets',
  'baileys',
  'package.json',
));

const logger = pino({ level: pinoLogLevel(process.env.LOG_LEVEL) });
const BAILEYS_VERSION_CACHE = path.join(runtimeConfig.sessionsPath, '.baileys-version.json');

function currentConfig() {
  try {
    return loadConfig();
  } catch {
    return runtimeConfig;
  }
}

/** @type {Map<string, SessionState>} */
const sessions = new Map();

/**
 * @typedef {Object} SessionState
 * @property {string} status
 * @property {string} number
 * @property {string|null} qr
 * @property {import('@whiskeysockets/baileys').WASocket|null} sock
 * @property {boolean} starting
 * @property {number} generation
 * @property {number|null} lastCloseCode
 * @property {string} errorMessage
 */

function createSessionState() {
  return {
    status: 'desconectado',
    number: '',
    qr: null,
    sock: null,
    starting: false,
    generation: 0,
    lastCloseCode: null,
    errorMessage: '',
  };
}

function sessionDir(empresaId) {
  return path.join(runtimeConfig.sessionsPath, String(empresaId));
}

const SESSION_QUARANTINE_KEEP = 5;

/**
 * Move a pasta da sessão para "<sessions>/_quarantine/<empresa>-<motivo>-<data>"
 * em vez de excluí-la. A pasta _quarantine não é numérica, então o
 * restoreSessions() a ignora. Se não conseguir mover, copia; se nem isso
 * funcionar, deixa os arquivos onde estão (nunca apaga).
 */
function quarantineSessionDir(empresaId, reason) {
  const authDir = sessionDir(empresaId);

  if (!fs.existsSync(authDir)) {
    return null;
  }

  const quarantineRoot = path.join(runtimeConfig.sessionsPath, '_quarantine');
  const stamp = new Date().toISOString().replace(/[:.]/g, '-');
  const target = path.join(quarantineRoot, `${empresaId}-${reason}-${stamp}`);

  try {
    fs.mkdirSync(quarantineRoot, { recursive: true });

    try {
      fs.renameSync(authDir, target);
    } catch {
      fs.cpSync(authDir, target, { recursive: true });
      // Só limpa a origem (para o ERP pedir novo QR) quando a cópia foi concluída.
      fs.rmSync(authDir, { recursive: true, force: true });
    }

    logger.warn({ empresaId, reason, target }, 'Sessão WhatsApp preservada em quarentena');

    const old = fs.readdirSync(quarantineRoot, { withFileTypes: true })
      .filter((entry) => entry.isDirectory() && entry.name.startsWith(`${empresaId}-`))
      .map((entry) => entry.name)
      .sort()
      .reverse()
      .slice(SESSION_QUARANTINE_KEEP);

    for (const name of old) {
      fs.rmSync(path.join(quarantineRoot, name), { recursive: true, force: true });
    }

    return target;
  } catch (error) {
    logger.error({ err: error, empresaId, reason }, 'Não foi possível mover a sessão para quarentena; arquivos mantidos');

    return null;
  }
}

function digitsOnly(value) {
  return String(value ?? '').replace(/\D/g, '');
}

function stripCountryCode(digits) {
  if (digits.startsWith('55') && digits.length > 11) {
    return digits.slice(2);
  }

  return digits;
}

function isBrazilianMobileSubscriber(subscriber) {
  return /^[6-9]/.test(subscriber);
}

function withMobileNine(local) {
  if (local.length === 10 && isBrazilianMobileSubscriber(local.slice(2))) {
    return `${local.slice(0, 2)}9${local.slice(2)}`;
  }

  if (local.length === 11 && local[2] === '9' && isBrazilianMobileSubscriber(local.slice(3))) {
    return local;
  }

  return local;
}

function withoutMobileNine(local) {
  if (local.length === 11 && local[2] === '9' && isBrazilianMobileSubscriber(local.slice(3))) {
    return `${local.slice(0, 2)}${local.slice(3)}`;
  }

  if (local.length === 10 && isBrazilianMobileSubscriber(local.slice(2))) {
    return local;
  }

  return null;
}

function normalizeNumber(value) {
  const digits = digitsOnly(value);

  if (!digits) {
    return null;
  }

  let local = stripCountryCode(digits);

  if (local.length === 10 || local.length === 11) {
    return `55${withMobileNine(local)}`;
  }

  if (digits.length >= 12 && digits.startsWith('55')) {
    local = digits.slice(2);

    if (local.length <= 11) {
      return `55${withMobileNine(local)}`;
    }

    return digits;
  }

  return digits.length >= 12 ? digits : null;
}

function buildLookupCandidates(value) {
  const normalized = normalizeNumber(value);

  if (!normalized) {
    return [];
  }

  const local = normalized.slice(2);
  const candidates = [normalized];
  const legacy = withoutMobileNine(local);

  if (legacy) {
    const legacyFull = `55${legacy}`;

    if (!candidates.includes(legacyFull)) {
      candidates.push(legacyFull);
    }
  }

  return candidates;
}

async function resolveRecipientJid(sock, rawNumber, extraCandidates = []) {
  const candidates = [...new Set([
    ...buildLookupCandidates(rawNumber),
    ...extraCandidates.map((value) => normalizeNumber(value)).filter(Boolean),
  ])];

  if (candidates.length === 0) {
    return null;
  }

  for (const candidate of candidates) {
    try {
      const [check] = await sock.onWhatsApp(candidate);

      if (!check?.exists || !check?.jid) {
        continue;
      }

      const bare = String(check.jid).split('@')[0].split(':')[0];

      if (bare !== candidate && !bare.endsWith(candidate.slice(-10))) {
        continue;
      }

      return jidNormalizedUser(check.jid);
    } catch (error) {
      logger.warn({ err: error, candidate }, 'Falha ao consultar número no WhatsApp');
    }
  }

  return null;
}

function isSocketLive(sock) {
  if (!sock?.user?.id) {
    return false;
  }

  const ws = sock.ws?.socket ?? sock.ws?.conn ?? sock.ws;

  if (ws && typeof ws.readyState === 'number') {
    return ws.readyState === 1;
  }

  return true;
}

function sessionHasCredentials(empresaId) {
  const dir = sessionDir(empresaId);

  return fs.existsSync(path.join(dir, 'creds.json'));
}

async function ensureConnectedSession(empresaId) {
  const key = String(empresaId);
  let state = sessions.get(key);

  if (state?.status === 'conectado' && state?.sock?.user?.id && isSocketLive(state.sock)) {
    return state;
  }

  if (!sessionHasCredentials(empresaId)) {
    return state ?? createSessionState();
  }

  if (!state?.starting) {
    await startSession(empresaId);
  }

  for (let attempt = 0; attempt < 24; attempt += 1) {
    state = sessions.get(key);

    if (state?.status === 'conectado' && state?.sock?.user?.id) {
      return state;
    }

    if (state?.status === 'aguardando_qr') {
      break;
    }

    await delay(500);
  }

  return sessions.get(key) ?? createSessionState();
}

async function prepareRecipient(sock, jid) {
  // Baileys 7.x: o sendMessage já busca as sessões Signal (mapeando PN→LID).
  // O assertSessions forçado com JID de número (PN) é recusado pelo WhatsApp com
  // "bad-request" desde a migração para LID; por isso não é mais chamado aqui.
  try {
    await sock.presenceSubscribe(jid);
  } catch (error) {
    logger.warn({ err: error, jid }, 'presenceSubscribe falhou');
  }
}

/**
 * Mantém a conexão ativa após o sendMessage (upload/relay).
 * Não bloqueia a resposta HTTP: sendMessage com messageId já é confirmação efetiva.
 */
function settleAfterSend(sock, jid, ms = 800) {
  const run = async () => {
    try {
      if (typeof sock.sendPresenceUpdate === 'function') {
        await sock.sendPresenceUpdate('available', jid);
      }
    } catch {
      // ignore
    }

    await delay(ms);
  };

  run().catch((error) => {
    logger.warn({ err: error, jid }, 'settleAfterSend falhou');
  });
}

const WA_VERSION_CACHE_MS = 15 * 60 * 1000;

function readWaVersionCache(ignoreAge = false) {
  try {
    if (!fs.existsSync(BAILEYS_VERSION_CACHE)) {
      return null;
    }

    const cached = JSON.parse(fs.readFileSync(BAILEYS_VERSION_CACHE, 'utf8'));

    if (cached?.source !== 'wa-web' || !Array.isArray(cached.version) || cached.version.length !== 3) {
      return null;
    }

    const ageMs = Date.now() - Number(cached.cachedAt ?? 0);

    if (!ignoreAge && (ageMs < 0 || ageMs >= WA_VERSION_CACHE_MS)) {
      return null;
    }

    return {
      version: cached.version,
      isLatest: Boolean(cached.isLatest),
      source: 'wa-web',
    };
  } catch (error) {
    logger.warn({ err: error }, 'Falha ao ler cache de versão do WhatsApp');

    return null;
  }
}

function writeWaVersionCache(resolved) {
  fs.mkdirSync(runtimeConfig.sessionsPath, { recursive: true });
  fs.writeFileSync(BAILEYS_VERSION_CACHE, JSON.stringify({
    version: resolved.version,
    isLatest: resolved.isLatest,
    source: resolved.source,
    cachedAt: Date.now(),
  }));
}

function invalidateBaileysVersionCache() {
  try {
    if (fs.existsSync(BAILEYS_VERSION_CACHE)) {
      fs.rmSync(BAILEYS_VERSION_CACHE, { force: true });
    }
  } catch (error) {
    logger.warn({ err: error }, 'Falha ao descartar cache de versão do WhatsApp');
  }
}

function isUsableWaVersion(resolved) {
  if (!Array.isArray(resolved?.version) || resolved.version.length !== 3) {
    return false;
  }

  const [major, minor, revision] = resolved.version.map((part) => Number(part));

  return Number.isFinite(major)
    && Number.isFinite(minor)
    && Number.isFinite(revision)
    && major === 2
    && minor === 3000
    && revision > 0;
}

function versionKey(resolved) {
  return isUsableWaVersion(resolved) ? resolved.version.join('.') : '';
}

function acceptWaVersion(resolved, rejectedVersion, skipReason) {
  if (!isUsableWaVersion(resolved)) {
    return null;
  }

  const key = versionKey(resolved);

  if (rejectedVersion && key === String(rejectedVersion)) {
    logger.warn({
      version: key,
      source: resolved.source ?? null,
      rejectedVersion: String(rejectedVersion),
      reason: 'revision_already_rejected_405',
    }, skipReason || 'Revisão já rejeitada pelo WhatsApp (405); ignorando');

    return null;
  }

  return {
    version: resolved.version.map((part) => Number(part)),
    isLatest: Boolean(resolved.isLatest),
    source: String(resolved.source ?? 'unknown'),
  };
}

async function fetchLiveWaWebVersion() {
  const response = await fetch('https://web.whatsapp.com/sw.js', {
    headers: { 'user-agent': 'Mozilla/5.0' },
  });

  if (!response.ok) {
    throw new Error(`WhatsApp Web respondeu ${response.status}`);
  }

  const data = await response.text();
  const match = data.match(/\\?"client_revision\\?":\s*(\d+)/);
  const revision = Number(match?.[1]);

  if (!Number.isFinite(revision) || revision <= 0) {
    throw new Error('client_revision ausente no WhatsApp Web');
  }

  return {
    version: [2, 3000, revision],
    isLatest: true,
    source: 'wa-web',
  };
}

async function resolveBaileysVersion({ refresh = false, rejectedVersion = null } = {}) {
  const rejectedKey = rejectedVersion ? String(rejectedVersion) : '';

  if (!refresh) {
    const cached = acceptWaVersion(readWaVersionCache(false), rejectedKey, 'Cache com revisão rejeitada pelo WhatsApp');

    if (cached) {
      logger.warn({
        version: cached.version.join('.'),
        source: cached.source,
      }, 'Usando revisão em cache do WhatsApp Web');

      return cached;
    }
  }

  try {
    const live = await Promise.race([
      fetchLiveWaWebVersion(),
      new Promise((_, reject) => {
        setTimeout(() => reject(new Error('Timeout ao consultar versão do WhatsApp Web.')), 8000);
      }),
    ]);

    const resolved = acceptWaVersion(live, rejectedKey, 'Revisão ao vivo do WhatsApp Web já rejeitada (405)');

    if (resolved) {
      writeWaVersionCache(resolved);
      logger.warn({
        version: resolved.version.join('.'),
        source: resolved.source,
      }, 'Revisão obtida do WhatsApp Web');

      return resolved;
    }

    logger.warn({
      version: versionKey(live) || null,
      rejectedVersion: rejectedKey || null,
      reason: 'wa_web_revision_rejected_or_invalid',
    }, 'Versão ao vivo do WhatsApp Web indisponível para uso');
  } catch (error) {
    logger.warn({
      err: error,
      reason: 'wa_web_fetch_failed',
    }, 'Falha ao consultar a versão ao vivo do WhatsApp Web');
  }

  try {
    const repo = await Promise.race([
      fetchLatestBaileysVersion(),
      new Promise((_, reject) => {
        setTimeout(() => reject(new Error('Timeout ao consultar versão do Baileys.')), 8000);
      }),
    ]);

    if (repo?.error) {
      logger.warn({
        err: repo.error,
        reason: 'baileys_github_error',
      }, 'GitHub Baileys indisponível');
    } else if (repo?.isLatest) {
      const resolved = acceptWaVersion({
        version: repo.version,
        isLatest: true,
        source: 'baileys-github',
      }, rejectedKey, 'Revisão do GitHub já rejeitada pelo WhatsApp (405)');

      if (resolved) {
        // Alternativa apenas: não grava como cache wa-web.
        logger.warn({
          version: resolved.version.join('.'),
          source: resolved.source,
        }, 'Revisão obtida do GitHub (alternativa)');

        return resolved;
      }
    } else {
      logger.warn({
        version: Array.isArray(repo?.version) ? repo.version.join('.') : null,
        isLatest: Boolean(repo?.isLatest),
        reason: 'baileys_embedded_or_stale',
      }, 'GitHub/Baileys devolveu revisão embutida/desatualizada; ignorando');
    }
  } catch (error) {
    logger.warn({
      err: error,
      reason: 'baileys_github_fetch_failed',
    }, 'Falha ao consultar a versão publicada do Baileys no GitHub');
  }

  const stale = acceptWaVersion(readWaVersionCache(true), rejectedKey, 'Cache antigo com revisão rejeitada pelo WhatsApp');

  if (stale) {
    logger.warn({
      version: stale.version.join('.'),
      source: 'wa-web-stale',
    }, 'Usando cache antigo do WhatsApp Web');

    return { ...stale, source: 'wa-web-stale' };
  }

  const fallback = acceptWaVersion({
    version: [2, 3000, 1023223821],
    isLatest: false,
    source: 'fallback',
  }, rejectedKey, 'Fallback embutido já rejeitado pelo WhatsApp (405)');

  if (fallback) {
    logger.error({
      version: fallback.version.join('.'),
      source: fallback.source,
      reason: 'using_embedded_fallback',
    }, 'Usando revisão embutida antiga; conexão pode falhar com 405');

    return fallback;
  }

  throw new Error(
    rejectedKey
      ? `Nenhuma revisão utilizável do WhatsApp (já rejeitada: ${rejectedKey}).`
      : 'Nenhuma revisão utilizável do WhatsApp.',
  );
}

async function sendTextMessage(sock, jid, text) {
  await prepareRecipient(sock, jid);

  const sent = await sock.sendMessage(jid, { text });

  if (!sent?.key?.id) {
    throw new Error('WhatsApp não aceitou a mensagem.');
  }

  settleAfterSend(sock, jid, 800);

  return {
    key: sent.key,
  };
}

function toJid(number) {
  const normalized = normalizeNumber(number);

  if (!normalized) {
    return null;
  }

  return jidEncode(normalized, 's.whatsapp.net');
}

function publicStatus(state) {
  return {
    status: state.status,
    number: state.number,
    qr: state.qr,
    errorMessage: state.errorMessage || '',
  };
}

/**
 * Aguarda QR / conexão / erro antes de responder o /start.
 * Sem isso a UI fica em "Aguardando QR" com imagem vazia.
 */
function waitUntilSessionReady(empresaId, timeoutMs = 25000) {
  const key = String(empresaId);
  const startedAt = Date.now();

  return new Promise((resolve) => {
    const tick = () => {
      const current = sessions.get(key);

      if (! current) {
        resolve(null);

        return;
      }

      if (current.qr || current.status === 'conectado' || current.status === 'erro') {
        resolve(current);

        return;
      }

      if (Date.now() - startedAt >= timeoutMs) {
        logger.warn({
          empresaId: key,
          status: current.status,
          hasQr: Boolean(current.qr),
          timeoutMs,
        }, 'Timeout aguardando QR/conexão WhatsApp');
        resolve(current);

        return;
      }

      setTimeout(tick, 200);
    };

    tick();
  });
}

async function destroySession(empresaId, logout = true) {
  const key = String(empresaId);
  const state = sessions.get(key) ?? createSessionState();

  if (state.sock) {
    try {
      if (logout) {
        await state.sock.logout();
      } else {
        state.sock.end(undefined);
      }
    } catch {
      // ignore
    }
  }

  sessions.delete(key);

  if (logout) {
    const dir = sessionDir(empresaId);

    if (fs.existsSync(dir)) {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  }
}

async function startSession(empresaId, options = {}) {
  const waitForQrMs = Number(options.waitForQrMs ?? 25000);
  const key = String(empresaId);
  let state = sessions.get(key);
  logger.warn({ empresaId: key, waitForQrMs }, 'Iniciando sessão WhatsApp');

  if (!state) {
    state = createSessionState();
    sessions.set(key, state);
  }

  if (state.status === 'conectado' && state.sock?.user?.id && isSocketLive(state.sock)) {
    return publicStatus(state);
  }

  // Já gerando QR: aguarda o resultado em vez de devolver qr=null.
  if (state.starting) {
    await waitUntilSessionReady(empresaId, waitForQrMs);

    return publicStatus(sessions.get(key) ?? state);
  }

  if (state.qr && state.status === 'aguardando_qr') {
    return publicStatus(state);
  }

  // Tentativa anterior sem QR / erro: zera socket em memória antes de abrir de novo.
  if (state.sock || state.status === 'erro' || (state.status === 'aguardando_qr' && !state.qr)) {
    try {
      state.sock?.end(undefined);
    } catch {
      // ignore
    }

    state.sock = null;
    sessions.set(key, state);
  }

  const generation = (state.generation ?? 0) + 1;
  state.generation = generation;
  state.starting = true;
  state.status = 'aguardando_qr';
  state.qr = null;
  state.lastCloseCode = null;
  state.errorMessage = '';

  try {
    const dir = sessionDir(empresaId);
    fs.mkdirSync(dir, { recursive: true });

    const { state: authState, saveCreds } = await useMultiFileAuthState(dir);
    const resolvedVersion = await resolveBaileysVersion({
      refresh: Boolean(options.refreshVersion),
      rejectedVersion: options.rejectedVersion ?? null,
    });
    const { version } = resolvedVersion;

    logger.warn({
      empresaId: key,
      version: version.join('.'),
      source: resolvedVersion.source,
      refresh: Boolean(options.refreshVersion),
      rejectedVersion: options.rejectedVersion ?? null,
    }, 'Versão da sessão WhatsApp');

    const sock = makeWASocket({
      version,
      auth: authState,
      logger,
      printQRInTerminal: false,
      syncFullHistory: false,
      markOnlineOnConnect: false,
    });

    state.sock = sock;

    sock.ev.on('creds.update', saveCreds);

    sock.ev.on('connection.update', async (update) => {
      const current = sessions.get(key);

      if (!current || current.generation !== generation) {
        return;
      }

      const statusCode = update.lastDisconnect?.error?.output?.statusCode;
      logger.warn({
        empresaId: key,
        connection: update.connection ?? null,
        hasQr: Boolean(update.qr),
        statusCode: statusCode ?? null,
        isNewLogin: update.isNewLogin ?? null,
        version: version.join('.'),
      }, 'connection.update');

      if (update.qr) {
        try {
          current.qr = await QRCode.toDataURL(update.qr);
        } catch (error) {
          current.qr = null;
          logger.error({ err: error }, 'Falha ao gerar QR');
        }

        current.status = 'aguardando_qr';
        current.errorMessage = '';
        current.starting = false;
      }

      if (update.connection === 'open') {
        const me = sock.user?.id ?? '';
        const rawNumber = me.split(':')[0]?.split('@')[0] ?? '';
        current.number = normalizeNumber(rawNumber) ?? rawNumber;
        current.status = 'conectado';
        current.qr = null;
        current.errorMessage = '';
        current.lastCloseCode = null;
        current.starting = false;
      }

      if (update.connection === 'close') {
        if (current.sock === sock) {
          current.sock = null;
        }

        current.starting = false;
        current.qr = null;
        current.lastCloseCode = statusCode ?? null;

        if (statusCode === DisconnectReason.loggedOut) {
          current.status = 'desconectado';
          current.number = '';
          sessions.delete(key);

          // Nunca apaga a sessão automaticamente: um 401 pode ser transitório
          // (ex.: troca de versão do Baileys). Os arquivos vão para quarentena.
          quarantineSessionDir(empresaId, 'logged_out_401');

          return;
        }

        // 405 = client_too_old. Não reabrir em loop; retry único fica após waitUntilSessionReady.
        if (statusCode === 405) {
          invalidateBaileysVersionCache();
          current.status = 'erro';
          current.errorMessage = 'O WhatsApp recusou a versão do cliente (405).';
          logger.error({
            empresaId: key,
            version: version.join('.'),
            source: resolvedVersion.source,
            reason: 'client_too_old',
            retried405: Boolean(options.retried405),
          }, 'WhatsApp recusou a versão do cliente (405)');

          return;
        }

        current.status = 'desconectado';

        setTimeout(() => {
          const live = sessions.get(key);

          if (!live || live.generation !== generation) {
            return;
          }

          if (live.status === 'conectado' || live.starting || live.qr || live.status === 'erro') {
            return;
          }

          startSession(empresaId).catch((error) => {
            logger.error({ err: error }, 'Falha ao reconectar sessão');
          });
        }, 1500);
      }
    });

    await waitUntilSessionReady(empresaId, waitForQrMs);

    const afterWait = sessions.get(key);

    if (afterWait?.generation === generation && afterWait.lastCloseCode === 405 && !options.retried405) {
      invalidateBaileysVersionCache();
      logger.warn({
        empresaId: key,
        rejectedVersion: version.join('.'),
        rejectedSource: resolvedVersion.source,
        reason: 'retry_once_after_405',
      }, 'Nova tentativa única com revisão atualizada após 405');
      afterWait.status = 'desconectado';
      afterWait.errorMessage = '';
      afterWait.lastCloseCode = null;

      return startSession(empresaId, {
        ...options,
        refreshVersion: true,
        retried405: true,
        rejectedVersion: version.join('.'),
      });
    }

    if (
      afterWait
      && afterWait.generation === generation
      && !afterWait.qr
      && afterWait.status !== 'conectado'
      && !sessionHasCredentials(empresaId)
    ) {
      afterWait.status = 'erro';

      if (!afterWait.errorMessage) {
        afterWait.errorMessage = afterWait.lastCloseCode === 405
          ? 'O WhatsApp recusou a conexão (405). Tente novamente em alguns minutos.'
          : 'Não foi possível gerar o QR Code. Verifique a internet e tente novamente.';
      }

      logger.error({
        empresaId: key,
        statusCode: afterWait.lastCloseCode ?? null,
        version: version.join('.'),
        source: resolvedVersion.source,
        rejectedVersion: options.rejectedVersion ?? null,
        reason: afterWait.lastCloseCode === 405 ? 'client_too_old_final' : 'qr_not_generated',
      }, afterWait.errorMessage);
    }
  } finally {
    const current = sessions.get(key);

    if (current) {
      current.starting = false;
    }
  }

  return publicStatus(sessions.get(key) ?? state);
}

async function restoreSessions() {
  if (!fs.existsSync(runtimeConfig.sessionsPath)) {
    return;
  }

  const entries = fs.readdirSync(runtimeConfig.sessionsPath, { withFileTypes: true });

  for (const entry of entries) {
    if (!entry.isDirectory()) {
      continue;
    }

    const empresaId = entry.name;

    if (!/^\d+$/.test(empresaId)) {
      continue;
    }

    try {
      await startSession(empresaId);
    } catch (error) {
      logger.error({ err: error, empresaId }, 'Falha ao restaurar sessão');
    }
  }
}

function requireAuth(req, res, next) {
  const config = currentConfig();
  const provided = req.header('X-Erp-Gateway-Key') ?? '';

  if (! config.key || provided !== config.key) {
    return res.status(401).json({ message: 'Chave interna inválida.' });
  }

  return next();
}

const app = express();
app.use(express.json({ limit: '2mb' }));

app.get('/health', (_req, res) => {
  res.json({
    ok: true,
    service: 'erp-whatsapp-gateway',
    gateway: GATEWAY_VERSION,
    baileys: BAILEYS_VERSION,
    node: process.version,
  });
});

app.get('/sessions/:empresaId/status', requireAuth, (req, res) => {
  const key = String(req.params.empresaId);
  const state = sessions.get(key) ?? createSessionState();

  res.json(publicStatus(state));
});

app.post('/sessions/:empresaId/start', requireAuth, async (req, res) => {
  const empresaId = String(req.params.empresaId);
  const startedAt = Date.now();

  try {
    const payload = await startSession(empresaId);

    logger.warn({
      empresaId,
      status: payload.status,
      hasQr: Boolean(payload.qr),
      elapsedMs: Date.now() - startedAt,
    }, 'Resposta /sessions/start');

    res.json({
      ...payload,
      message: payload.status === 'conectado'
        ? 'WhatsApp já conectado.'
        : (payload.qr
          ? 'Leia o QR Code no ERP para conectar.'
          : (payload.errorMessage || 'Gateway não gerou QR a tempo. Verifique a internet e tente novamente.')),
    });
  } catch (error) {
    logger.error({ err: error, empresaId, elapsedMs: Date.now() - startedAt }, 'Erro ao iniciar sessão');
    res.status(500).json({ message: error instanceof Error ? error.message : 'Erro ao iniciar sessão.' });
  }
});

app.delete('/sessions/:empresaId', requireAuth, async (req, res) => {
  try {
    await destroySession(req.params.empresaId, true);
    res.json({ message: 'Sessão desconectada.' });
  } catch (error) {
    logger.error({ err: error }, 'Erro ao desconectar sessão');
    res.status(500).json({ message: error instanceof Error ? error.message : 'Erro ao desconectar.' });
  }
});

app.post('/sessions/:empresaId/send', requireAuth, async (req, res) => {
  const key = String(req.params.empresaId);

  let state;

  try {
    state = await ensureConnectedSession(req.params.empresaId);
  } catch (error) {
    logger.error({ err: error, empresaId: key }, 'Falha ao preparar sessão para envio');

    return res.status(500).json({
      message: error instanceof Error ? error.message : 'Erro ao preparar sessão WhatsApp.',
    });
  }

  if (!state || state.status !== 'conectado' || !state.sock?.user?.id) {
    return res.status(409).json({
      message: state?.status === 'aguardando_qr'
        ? 'WhatsApp aguardando leitura do QR Code. Conecte em Empresa → Parâmetros → WhatsApp.'
        : 'WhatsApp não está conectado. Conecte em Empresa → Parâmetros → WhatsApp.',
    });
  }

  const extraCandidates = Array.isArray(req.body?.candidates)
    ? req.body.candidates.map((value) => String(value))
    : [];

  const jid = await resolveRecipientJid(state.sock, req.body?.number, extraCandidates);

  if (!jid) {
    return res.status(422).json({
      message: 'Número não possui WhatsApp ou está em formato inválido. Confira o celular do destinatário.',
    });
  }

  try {
    const text = String(req.body?.text ?? '').trim();

    if (req.body?.documentPath) {
      const documentPath = String(req.body.documentPath);
      const documentName = String(req.body.documentName ?? path.basename(documentPath));
      const mimetype = String(req.body.mimetype ?? 'application/pdf');

      if (!fs.existsSync(documentPath)) {
        return res.status(422).json({ message: 'Documento não encontrado no servidor.' });
      }

      const buffer = fs.readFileSync(documentPath);

      await prepareRecipient(state.sock, jid);

      // Um único envio (documento + legenda) é mais estável que texto + anexo separados.
      const payload = {
        document: buffer,
        mimetype,
        fileName: documentName,
      };

      if (text !== '') {
        payload.caption = text;
      }

      const documentSent = await state.sock.sendMessage(jid, payload);

      if (!documentSent?.key?.id) {
        return res.status(500).json({ message: 'WhatsApp não aceitou o envio do documento.' });
      }

      // messageId = WhatsApp aceitou o envio; settle segue em background.
      settleAfterSend(state.sock, jid, 800);

      return res.json({
        message: 'Documento enviado.',
        jid,
        messageId: documentSent.key.id,
      });
    }

    if (text === '') {
      return res.status(422).json({ message: 'Informe o texto da mensagem.' });
    }

    const result = await sendTextMessage(state.sock, jid, text);

    return res.json({
      message: 'Mensagem enviada.',
      jid,
      messageId: result.key.id,
    });
  } catch (error) {
    logger.error({ err: error, empresaId: key }, 'Erro ao enviar mensagem');
    return res.status(500).json({ message: error instanceof Error ? error.message : 'Erro ao enviar mensagem.' });
  }
});

const server = app.listen(runtimeConfig.port, runtimeConfig.host, () => {
  logger.warn({
    gateway: GATEWAY_VERSION,
    baileys: BAILEYS_VERSION,
    node: process.version,
    listen: `http://${runtimeConfig.host}:${runtimeConfig.port}`,
  }, 'Gateway WhatsApp iniciado');
  restoreSessions().catch((error) => {
    logger.error({ err: error }, 'Falha ao restaurar sessões');
  });
});

process.on('SIGINT', () => {
  server.close(() => process.exit(0));
});

process.on('SIGTERM', () => {
  server.close(() => process.exit(0));
});
