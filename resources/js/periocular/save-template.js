// Stores one more template for an account whose secret is unlocked, signed with the periocular key.

import { postJson } from './api.js';
import { addTemplate, packProjections, templateDigest } from './fuzzy-extractor.js';
import { buildMessage, signMessage } from './keys.js';

/**
 * @param {'adapt'|'session'} kind Learned from a login, or recorded on purpose. Login ones make way when the account is full.
 * @returns {Promise<{label: string, replaced: ?string, remaining: number}>}
 */
export function saveTemplate({ kind, challenge, storeUrl, secret, privateKey, features }) {
    // The server names templates itself, so only the content is sent and signed.
    const { label, ...template } = addTemplate(secret, kind, features);
    const signature = signMessage(buildMessage('adapt', `${challenge}|${templateDigest(template)}`), privateKey);

    // A recording made on purpose is compared with the other accounts, so it cannot be someone else's.
    const projections = kind === 'session' ? { projections: [packProjections(features)] } : {};

    return postJson(storeUrl, { kind, template, signature, ...projections });
}
