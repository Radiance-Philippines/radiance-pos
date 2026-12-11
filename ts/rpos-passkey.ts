/*
 * Passkeys (owner, 2026-11-09: "Passkey sign-in"; core/Passkey): the sign-in page's "Use a passkey" (the username first,
 * then the device's fingerprint, face or screen lock: login/passkey_options, navigator.credentials.get, login/passkey)
 * and Profile's Passkeys (Add a passkey: home/passkey_options, navigator.credentials.create, home/passkey_add). Both are
 * shown only where the browser can use passkeys. The binary fields travel as base64url. Chrome 99+ (the cashier PCs).
 */
// Chrome's User-Agent Client Hints (navigator.userAgentData): not in TypeScript's DOM lib
declare var navigator: Navigator & { readonly userAgentData?: { readonly mobile: boolean } };

/** What the passkey endpoints answer when they fail (or the answer isn't JSON: post's own) */
interface Failed {
    ok: false;
    message?: string;
}
/** A credential id in the options, base64url (made a buffer before the browser is given it) */
interface WireCredential {
    type: PublicKeyCredentialType;
    id: string | BufferSource;
}
/** login/passkey_options' options (core/Passkey::request_options): the challenge comes as base64url, made a buffer here */
interface GetOptions {
    challenge: string | BufferSource;
    rpId: string;
    timeout: number;
    userVerification: UserVerificationRequirement;
    allowCredentials?: WireCredential[];
}
/** home/passkey_options' options (core/Passkey::creation_options): the challenge and user id as base64url, made buffers here */
interface CreateOptions {
    challenge: string | BufferSource;
    rp: { id: string; name: string };
    user: { id: string | BufferSource; name: string; displayName: string };
    pubKeyCredParams: PublicKeyCredentialParameters[];
    timeout: number;
    attestation: AttestationConveyancePreference;
    authenticatorSelection?: AuthenticatorSelectionCriteria;
    excludeCredentials?: WireCredential[];
}
/** get() with a publicKey: a passkey's signature (a stop rejects) */
type Assertion = PublicKeyCredential & { response: AuthenticatorAssertionResponse };
/** create() with a publicKey: the new passkey */
type Attestation = PublicKeyCredential & { response: AuthenticatorAttestationResponse };

(function () {
    'use strict';
    if (window.rposPasskey) {
        return;
    }
    var supported = !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext !== false);

    // a phone or a tablet (its own fingerprint or face); anything else is taken for a PC
    function mobile() {
        if (navigator.userAgentData && typeof navigator.userAgentData.mobile === 'boolean' && navigator.userAgentData.mobile) {
            return true;
        }
        return /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }
    function toBuffer(text: string) {
        var b64 = text.replace(/-/g, '+').replace(/_/g, '/');
        b64 += '===='.slice((b64.length % 4) || 4);
        var bin = atob(b64);
        var out = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) {
            out[i] = bin.charCodeAt(i);
        }
        return out.buffer;
    }
    function toText(buffer: ArrayBuffer) {
        var bytes = new Uint8Array(buffer);
        var bin = '';
        for (var i = 0; i < bytes.length; i++) {
            bin += String.fromCharCode(bytes[i]);
        }
        return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }
    function post<T>(url: string, token: string | null, body: object): Promise<T | Failed> {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token || '' },
            body: JSON.stringify(body || {})
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false }; });
        });
    }
    function toast(type: string, message: string | null) {
        if (message && window.rposToast) {
            window.rposToast(message, type);
        }
    }
    function reveal() {
        if (!supported) {
            return;
        }
        document.querySelectorAll<HTMLElement>('[data-rpos-passkey-signin][hidden], [data-rpos-passkeys][hidden]').forEach(function (el) {
            el.hidden = false;
        });
    }

    // the sign-in page: the username, then the passkey
    function signIn(box: Element) {
        var form = box.closest('form');
        var user = form ? form.querySelector<HTMLInputElement>('[name="username"]') : null;
        var tokenField = form ? form.querySelector<HTMLInputElement>('[name="csrf_token"]') : null;
        var token = tokenField ? tokenField.value : '';
        var message = box.querySelector<HTMLElement>('[data-rpos-passkey-message]');
        var say = function (text: string | null) {
            if (message) {
                message.textContent = text || '';
                message.hidden = !text;
            }
        };
        var username = user ? user.value.trim() : '';
        if (username === '') {
            say(box.getAttribute('data-rpos-passkey-need'));
            if (user) {
                user.focus();
            }
            return;
        }
        say('');
        var button = box.querySelector<HTMLButtonElement>('[data-rpos-passkey-use]')!;
        button.disabled = true;
        post<{ ok: true; options: GetOptions }>(box.getAttribute('data-rpos-passkey-options')!, token, { username: username }).then(function (answer) {
            if (!answer || !answer.ok) {
                throw new Error(answer && answer.message ? answer.message : '');
            }
            var o = answer.options;
            o.challenge = toBuffer(o.challenge as string);
            o.allowCredentials = (o.allowCredentials || []).map(function (c) { return { type: c.type, id: toBuffer(c.id as string) }; });
            // its binary fields are buffers now
            return navigator.credentials.get({ publicKey: o as PublicKeyCredentialRequestOptions }) as Promise<Assertion>;
        }).then(function (cred) {
            return post<{ ok: true; redirect: string }>(box.getAttribute('data-rpos-passkey-go')!, token, { credential: {
                id: toText(cred.rawId),
                clientDataJSON: toText(cred.response.clientDataJSON),
                authenticatorData: toText(cred.response.authenticatorData),
                signature: toText(cred.response.signature),
                userHandle: cred.response.userHandle ? toText(cred.response.userHandle) : null
            } });
        }).then(function (answer) {
            if (answer && answer.ok) {
                // only ever onward within this site: a redirect elsewhere (or a javascript: one) is not followed
                var next = new URL(String(answer.redirect || ''), window.location.href);
                window.location.assign(next.origin === window.location.origin ? next.href : window.location.origin + '/');
                return;
            }
            throw new Error(answer && answer.message ? answer.message : '');
        }).catch(function (e: Error) {
            button.disabled = false;
            say(e && e.message && e.name !== 'NotAllowedError' && e.name !== 'AbortError' ? e.message : box.getAttribute('data-rpos-passkey-failed'));
        });
    }

    // Profile: a new passkey for the person signed in
    function addPasskey(block: Element) {
        var meta = document.querySelector('meta[name="csrf-token"]');
        var token = meta ? meta.getAttribute('content') : '';
        var button = block.querySelector<HTMLButtonElement>('[data-rpos-passkey-new]')!;
        var name = block.querySelector<HTMLInputElement>('[data-rpos-passkey-name]');
        var password = block.querySelector<HTMLInputElement>('[data-rpos-passkey-password]');
        button.disabled = true;
        post<{ ok: true; options: CreateOptions }>(block.getAttribute('data-rpos-passkey-options')!, token, { password: password ? password.value : '' }).then(function (answer) {
            if (!answer || !answer.ok) {
                throw new Error(answer && answer.message ? answer.message : '');
            }
            var o = answer.options;
            o.challenge = toBuffer(o.challenge as string);
            o.user.id = toBuffer(o.user.id as string);
            o.excludeCredentials = (o.excludeCredentials || []).map(function (c) { return { type: c.type, id: toBuffer(c.id as string) }; });
            // a PC (a shared counter PC keeps the password): a phone or a security key, never this PC's own Hello
            if (!mobile()) {
                o.authenticatorSelection = Object.assign({}, o.authenticatorSelection, { authenticatorAttachment: 'cross-platform' });
            }
            // its binary fields are buffers now
            return navigator.credentials.create({ publicKey: o as PublicKeyCredentialCreationOptions }) as Promise<Attestation>;
        }).then(function (cred) {
            return post<{ ok: true; message: string; html: string }>(block.getAttribute('data-rpos-passkey-add')!, token, {
                name: name ? name.value : '',
                credential: {
                    id: toText(cred.rawId),
                    clientDataJSON: toText(cred.response.clientDataJSON),
                    attestationObject: toText(cred.response.attestationObject)
                }
            });
        }).then(function (answer) {
            if (!answer || !answer.ok) {
                throw new Error(answer && answer.message ? answer.message : '');
            }
            var wrap = document.createElement('div');
            wrap.innerHTML = answer.html;
            var fresh = wrap.querySelector('[data-rpos-passkeys]');
            if (fresh) {
                block.replaceWith(fresh);
                if (window.htmx) {
                    window.htmx.process(fresh);
                }
                reveal();
            }
            toast('success', answer.message);
            if (password) {
                password.value = '';
            }
        }).catch(function (e: Error) {
            button.disabled = false;
            toast('danger', e && e.message && e.name !== 'NotAllowedError' && e.name !== 'AbortError' ? e.message : block.getAttribute('data-rpos-passkey-failed'));
        });
    }

    document.addEventListener('click', function (event) {
        var use = (event.target as Element).closest('[data-rpos-passkey-use]');
        if (use) {
            event.preventDefault();
            signIn(use.closest('[data-rpos-passkey-signin]')!);
            return;
        }
        var add = (event.target as Element).closest('[data-rpos-passkey-new]');
        if (add) {
            event.preventDefault();
            addPasskey(add.closest('[data-rpos-passkeys]')!);
        }
    });
    document.addEventListener('DOMContentLoaded', reveal);
    document.addEventListener('htmx:afterSettle', reveal);
    // Profile arrives in the dialog, put in without htmx: unhide its block as it lands
    if (supported && window.MutationObserver) {
        new MutationObserver(function (changes) {
            for (var i = 0; i < changes.length; i++) {
                if (changes[i].addedNodes.length) {
                    reveal();
                    return;
                }
            }
        }).observe(document.documentElement, { childList: true, subtree: true });
    }
    reveal();
    window.rposPasskey = { supported: supported };
}());
