// KALYX · Editor visual · Cliente de la API (mismo origen, CSRF por cabecera, bloqueo optimista).
import { t } from '../i18n.js';

export class ApiError extends Error {
  constructor(status, body) {
    super(body?.message || body?.error || t('Error {estado}', { estado: status }));
    this.status = status;
    this.body = body || {};
  }
}

export class Api {
  constructor(config) {
    this.config = config;
    this.renderAbort = null;
  }

  async request(url, { method = 'GET', body, headers = {}, signal } = {}) {
    const response = await fetch(url, {
      method,
      credentials: 'same-origin',
      cache: 'no-store',
      signal,
      headers: {
        Accept: 'application/json',
        ...(body !== undefined ? { 'Content-Type': 'application/json', 'X-CSRF-Token': this.config.csrf } : {}),
        ...headers,
      },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
    let data = null;
    try { data = await response.json(); } catch { data = null; }
    if (!response.ok) throw new ApiError(response.status, data);
    return { data, response };
  }

  async load() {
    const { data } = await this.request(this.config.api);
    return data;
  }

  /** Guarda en el borrador. 409 → ApiError con body.current_revision_id. */
  async save(structure, revision, note = null) {
    const { data } = await this.request(this.config.api, {
      method: 'PUT',
      body: note ? { structure, note } : { structure },
      headers: { 'If-Match': `"${revision}"` },
    });
    return data;
  }

  /** Vista previa sin guardar. Cancela la petición anterior si sigue en curso. */
  async render(structure, breakpoint) {
    this.renderAbort?.abort();
    this.renderAbort = new AbortController();
    const { data } = await this.request(this.config.render, {
      method: 'POST',
      body: { structure, breakpoint },
      signal: this.renderAbort.signal,
    });
    return data;
  }
}
