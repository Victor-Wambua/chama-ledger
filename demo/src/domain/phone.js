// Kenyan mobile numbers in one canonical form: +254 followed by nine digits.

export function normalisePhone(raw) {
  if (raw === null || raw === undefined) return null;
  const digits = String(raw).replace(/\D+/g, '');
  let national = null;
  if (digits.startsWith('254') && digits.length === 12) national = digits.slice(3);
  else if (digits.startsWith('0') && digits.length === 10) national = digits.slice(1);
  else if (digits.length === 9) national = digits;
  if (national === null || !/^[17]\d{8}$/.test(national)) return null;
  return `+254${national}`;
}

/** 0700 000 001 style, for display. */
export function displayPhone(canonical) {
  const m = /^\+254(\d{3})(\d{3})(\d{3})$/.exec(canonical ?? '');
  return m ? `0${m[1]} ${m[2]} ${m[3]}` : String(canonical ?? '');
}
