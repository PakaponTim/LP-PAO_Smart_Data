// =========================================================================
// LP-PAO Smart Data — Client-Side WebAuthn / Passkey Helper
// Works with Android BiometricPrompt, iOS Face ID / Touch ID & Windows Hello
// Zero biometric data leaves the device.
// =========================================================================
(function (global) {
  function b64urlToBuf(b64url) {
    const s = String(b64url || '').replace(/-/g, '+').replace(/_/g, '/');
    const pad = s.length % 4 ? '='.repeat(4 - (s.length % 4)) : '';
    const bin = atob(s + pad);
    const out = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out.buffer;
  }

  function bufToB64url(buf) {
    const bytes = buf instanceof Uint8Array ? buf : new Uint8Array(buf);
    let bin = '';
    for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
  }

  function defaultEp(route) {
    return './endpoint.php?r=' + encodeURIComponent(route);
  }

  function isSupported() {
    return Boolean(global.PublicKeyCredential && navigator.credentials);
  }

  function isIpHost() {
    return /^\d{1,3}(\.\d{1,3}){3}$/.test(location.hostname) || location.hostname.includes(':');
  }

  function isOriginReady() {
    return Boolean(global.isSecureContext && !isIpHost());
  }

  function detectDeviceLabel() {
    const ua = navigator.userAgent || '';
    if (/iPhone/i.test(ua)) return 'iPhone (Face ID / Touch ID)';
    if (/iPad/i.test(ua)) return 'iPad (Face ID / Touch ID)';
    if (/Android/i.test(ua)) return 'Android (สแกนนิ้ว / ใบหน้า)';
    if (/Windows/i.test(ua)) return 'Windows (Windows Hello)';
    if (/Mac/i.test(ua)) return 'Mac (Touch ID)';
    return 'อุปกรณ์นี้ (Passkey)';
  }

  function friendlyError(err) {
    if (!err) return 'ไม่สามารถยืนยันตัวตนด้วยอุปกรณ์นี้ได้';
    const name = String(err.name || '');
    const msg = String(err.message || '');
    if (name === 'NotAllowedError') return 'ยกเลิกการสแกนหรือหมดเวลา กรุณาลองใหม่อีกครั้ง';
    if (name === 'InvalidStateError') return 'อุปกรณ์นี้ถูกผูกกับบัญชีนี้ไว้แล้ว';
    if (name === 'SecurityError') return 'กรุณาเปิดผ่าน https:// โดเมนของหน่วยงาน (หรือ http://localhost) เพื่อใช้งานสแกนใบหน้า / ลายนิ้วมือ';
    if (name === 'NotSupportedError') return 'อุปกรณ์หรือเบราว์เซอร์นี้ยังไม่รองรับระบบสแกนชีวมิติ (Passkey)';
    return msg || 'เกิดข้อผิดพลาดในการเชื่อมต่อระบบสแกนอุปกรณ์';
  }

  async function getStatus(opts = {}) {
    const ep = opts.ep || defaultEp;
    const res = await fetch(ep('/api/auth/passkey/status'), { credentials: 'same-origin', cache: 'no-store' });
    return res.json().catch(() => ({ success: false }));
  }

  async function login(opts = {}) {
    const ep = opts.ep || defaultEp;
    if (!isSupported()) {
      throw new Error('เบราว์เซอร์นี้ไม่รองรับการสแกนใบหน้า / ลายนิ้วมือ (WebAuthn)');
    }
    if (!isOriginReady()) {
      throw new Error('ระบบสแกนใบหน้า / ลายนิ้วมือ ต้องเปิดผ่าน https:// โดเมนของหน่วยงาน (หรือ http://localhost)');
    }
    const optRes = await fetch(ep('/api/auth/passkey/login-options'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        username: String(opts.username || '').trim(),
        adminOnly: Boolean(opts.adminOnly),
      }),
    });
    const optJson = await optRes.json().catch(() => ({}));
    if (!optRes.ok || !optJson.options) {
      throw new Error(optJson.error || 'ยังไม่มีเครื่องที่ผูก Passkey บนโดเมนนี้');
    }

    const pubOpts = {
      challenge: b64urlToBuf(optJson.options.challenge),
      rpId: optJson.options.rpId,
      timeout: optJson.options.timeout || 60000,
      userVerification: optJson.options.userVerification || 'required',
      allowCredentials: (optJson.options.allowCredentials || []).map(c => ({
        type: c.type || 'public-key',
        id: b64urlToBuf(c.id),
      })),
    };

    let assertion;
    try {
      assertion = await navigator.credentials.get({ publicKey: pubOpts });
    } catch (e) {
      throw new Error(friendlyError(e));
    }
    if (!assertion || !assertion.response) {
      throw new Error('ไม่ได้รับการยืนยันจากอุปกรณ์');
    }

    const verRes = await fetch(ep('/api/auth/passkey/login-verify'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        challenge: optJson.options.challenge,
        credentialId: bufToB64url(assertion.rawId),
        clientDataJSON: bufToB64url(assertion.response.clientDataJSON),
        authenticatorData: bufToB64url(assertion.response.authenticatorData),
        signature: bufToB64url(assertion.response.signature),
        remember: opts.remember !== false,
      }),
    });
    const verJson = await verRes.json().catch(() => ({}));
    if (!verRes.ok) {
      throw new Error(verJson.error || 'ยืนยันตัวตนด้วย Passkey ไม่สำเร็จ');
    }
    return verJson;
  }

  async function register(opts = {}) {
    const ep = opts.ep || defaultEp;
    if (!isSupported()) {
      throw new Error('เบราว์เซอร์นี้ไม่รองรับการผูก Face ID / ลายนิ้วมือ (WebAuthn)');
    }
    if (!isOriginReady()) {
      throw new Error('การผูก Face ID / ลายนิ้วมือ ต้องเปิดผ่าน https:// โดเมนของหน่วยงาน (หรือ http://localhost)');
    }
    const headers = { 'Content-Type': 'application/json' };
    if (opts.csrfToken) headers['X-CSRF-Token'] = opts.csrfToken;

    const optRes = await fetch(ep('/api/auth/passkey/register-options'), {
      method: 'POST',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({}),
    });
    const optJson = await optRes.json().catch(() => ({}));
    if (!optRes.ok || !optJson.options) {
      throw new Error(optJson.error || 'ไม่สามารถเริ่มผูกอุปกรณ์ได้');
    }

    const pubOpts = {
      challenge: b64urlToBuf(optJson.options.challenge),
      rp: optJson.options.rp,
      user: {
        id: b64urlToBuf(optJson.options.user.id),
        name: optJson.options.user.name,
        displayName: optJson.options.user.displayName,
      },
      pubKeyCredParams: optJson.options.pubKeyCredParams,
      timeout: optJson.options.timeout || 60000,
      attestation: 'none',
      excludeCredentials: (optJson.options.excludeCredentials || []).map(c => ({
        type: c.type || 'public-key',
        id: b64urlToBuf(c.id),
      })),
      authenticatorSelection: optJson.options.authenticatorSelection,
    };

    let cred;
    try {
      cred = await navigator.credentials.create({ publicKey: pubOpts });
    } catch (e) {
      throw new Error(friendlyError(e));
    }
    if (!cred || !cred.response) {
      throw new Error('ไม่ได้รับกุญแจจากอุปกรณ์');
    }

    const verRes = await fetch(ep('/api/auth/passkey/register-verify'), {
      method: 'POST',
      credentials: 'same-origin',
      headers,
      body: JSON.stringify({
        challenge: optJson.options.challenge,
        clientDataJSON: bufToB64url(cred.response.clientDataJSON),
        attestationObject: bufToB64url(cred.response.attestationObject),
        deviceLabel: opts.deviceLabel || detectDeviceLabel(),
      }),
    });
    const verJson = await verRes.json().catch(() => ({}));
    if (!verRes.ok) {
      throw new Error(verJson.error || 'บันทึกการผูกอุปกรณ์ไม่สำเร็จ');
    }
    return verJson;
  }

  async function remove(pkId, opts = {}) {
    const ep = opts.ep || defaultEp;
    const headers = {};
    if (opts.csrfToken) headers['X-CSRF-Token'] = opts.csrfToken;
    const res = await fetch(ep('/api/auth/passkey/' + encodeURIComponent(pkId)), {
      method: 'DELETE',
      credentials: 'same-origin',
      headers,
    });
    const j = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(j.error || 'ลบอุปกรณ์ไม่สำเร็จ');
    return j;
  }

  global.LPPasskey = {
    isSupported,
    isIpHost,
    isOriginReady,
    detectDeviceLabel,
    getStatus,
    login,
    register,
    remove,
  };
})(window);
