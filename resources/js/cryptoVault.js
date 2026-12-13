// VentureX Sentinel — Web Crypto AES-256-GCM field encryption.
//
// This is true end-to-end encryption only if the passphrase never reaches the
// server. When the server derives the key, treat it as transport/at-rest
// protection, not E2EE.
//
// The `context` binds a ciphertext to its location (tenant, column and record
// id) through the GCM additional-authenticated-data field, so a value cannot
// be moved from one row to another without failing authentication.
const enc = new TextEncoder();
const dec = new TextDecoder();

const b64 = (bytes) => {
    let out = '';
    for (const byte of new Uint8Array(bytes)) {
        out += String.fromCharCode(byte);
    }

    return btoa(out);
};

const raw = (value) => Uint8Array.from(atob(value), (char) => char.charCodeAt(0));

export const ALGORITHM = 'aes-256-gcm';
export const IV_BYTES = 12;
export const TAG_BYTES = 16;

export async function deriveKey(passphrase, salt, iterations = 600000) {
    const base = await crypto.subtle.importKey('raw', enc.encode(passphrase), 'PBKDF2', false, ['deriveKey']);

    return crypto.subtle.deriveKey(
        { name: 'PBKDF2', hash: 'SHA-256', salt, iterations },
        base,
        { name: 'AES-GCM', length: 256 },
        false,
        ['encrypt', 'decrypt'],
    );
}

export async function encrypt(key, keyVersion, plaintext, context) {
    const iv = crypto.getRandomValues(new Uint8Array(IV_BYTES));
    const out = new Uint8Array(await crypto.subtle.encrypt(
        { name: ALGORITHM, iv, additionalData: enc.encode(context), tagLength: 128 },
        key,
        enc.encode(plaintext),
    ));

    return {
        ciphertext: b64(out.slice(0, -TAG_BYTES)),
        iv: b64(iv),
        authTag: b64(out.slice(-TAG_BYTES)),
        algorithm: ALGORITHM,
        keyVersion,
    };
}

export async function decrypt(key, envelope, context) {
    if (!envelope || envelope.algorithm !== ALGORITHM) {
        throw new Error('Invalid encryption envelope.');
    }

    const ciphertext = raw(envelope.ciphertext ?? '');
    const tag = raw(envelope.authTag ?? '');
    const iv = raw(envelope.iv ?? '');

    if (tag.length !== TAG_BYTES || iv.length !== IV_BYTES) {
        throw new Error('Invalid encryption envelope.');
    }

    const joined = new Uint8Array(ciphertext.length + tag.length);
    joined.set(ciphertext);
    joined.set(tag, ciphertext.length);

    return dec.decode(await crypto.subtle.decrypt(
        { name: ALGORITHM, iv, additionalData: enc.encode(context), tagLength: 128 },
        key,
        joined,
    ));
}

export default { deriveKey, encrypt, decrypt, ALGORITHM };
