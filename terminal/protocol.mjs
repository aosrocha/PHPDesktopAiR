import {verify} from 'node:crypto';

export function terminalClaims(ticket,publicKey,origin,type,now = Math.floor(Date.now()/1000)) {
  if (typeof ticket !== 'string' || ticket.length > 2048 || !/^[\w-]+\.[\w-]+$/.test(ticket)) return null;
  const [body,signature] = ticket.split('.');
  try {
    if (!verify('RSA-SHA256',Buffer.from(body),publicKey,Buffer.from(signature,'base64url'))) return null;
    const data = JSON.parse(Buffer.from(body,'base64url'));
    if (data?.type !== type || data.origin !== origin || !Number.isSafeInteger(data.user) || data.user < 1 ||
        typeof data.grant !== 'string' || !/^[a-f0-9]{48}$/.test(data.grant) ||
        typeof data.target !== 'string' || !/^[a-zA-Z0-9_-]{1,32}$/.test(data.target) ||
        !Number.isSafeInteger(data.expires) || data.expires <= now || data.expires > now+30 ||
        !Number.isSafeInteger(data.until) || data.until <= now || data.until > now+3600) return null;
    return data;
  } catch {
    return null;
  }
}

export function terminalSize(message) {
  const {cols,rows} = message;
  if (!Number.isInteger(cols) || !Number.isInteger(rows)) return null;
  return {cols:Math.min(300,Math.max(2,cols)),rows:Math.min(160,Math.max(2,rows))};
}
