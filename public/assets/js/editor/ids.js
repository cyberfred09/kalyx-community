// KALYX · Editor visual · Identificadores de nodo (formato del AST v1: s_/w_/b_ + 8 [a-z0-9]).
import { t } from '../i18n.js';
const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

/** @param {'s'|'w'|'b'} prefix @param {Set<string>} taken ids ya usados en el documento */
export function newId(prefix, taken, random = defaultRandom) {
  for (let attempt = 0; attempt < 100; attempt++) {
    const bytes = random(8);
    let id = prefix + '_';
    for (let i = 0; i < 8; i++) id += ALPHABET[bytes[i] % 36];
    if (!taken.has(id)) {
      taken.add(id);
      return id;
    }
  }
  throw new Error(t('No se pudo generar un identificador único'));
}

function defaultRandom(n) {
  return crypto.getRandomValues(new Uint8Array(n));
}

export const ID_PATTERN = /^[swb]_[a-z0-9]{8}$/;
