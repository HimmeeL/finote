/**
 * Finote mailer: sends Finote's password-reset code from this Gmail account (free, about 100
 * emails a day). Finote calls it over HTTPS, because Render's free plan blocks the email ports.
 *
 * Setup, once:
 *  1. script.google.com -> New project. Delete what is there and paste this whole file.
 *  2. Put the same secret as Finote's MAIL_SCRIPT_SECRET in SECRET below. Save (Ctrl+S).
 *  3. Deploy -> New deployment -> gear icon -> Web app.
 *     Execute as: Me.  Who has access: Anyone.  -> Deploy.
 *  4. Authorize access -> choose this Gmail -> Advanced -> Go to the project (unsafe) -> Allow.
 *     ("unsafe" only means Google hasn't reviewed your own script.)
 *  5. Copy the Web app URL (it ends in /exec) into Finote's MAIL_SCRIPT_URL.
 * After changing this file: Deploy -> Manage deployments -> pencil -> Version: New version -> Deploy.
 *
 * It only ever sends Finote's own code email (it writes the text itself and takes nothing but an
 * address, 6 digits and the language), so a leaked secret can't be used to send anything else from
 * this account. The email is in English, or in Indonesian when Finote is used in Indonesian.
 */
const SECRET = 'PASTE-THE-SAME-SECRET-AS-MAIL_SCRIPT_SECRET';
const MAX_PER_HOUR = 40;   // an extra brake, on top of Finote's own limits

// The email's words; {code} and {minutes} are filled in.
const TEXT = {
  en: {
    subject: 'Finote password reset code',
    lead: 'Your Finote password reset code: {code}',
    title: 'Your password reset code',
    intro: 'Enter this code in Finote to choose a new password.',
    works: 'It works for {minutes} minutes, once.',
    ignore: "If you didn't ask for it, ignore this email: your password stays the same.",
    never: 'Never share this code. Finote will never ask you for it.',
  },
  id: {
    subject: 'Kode reset kata sandi Finote',
    lead: 'Kode reset kata sandi Finote kamu: {code}',
    title: 'Kode reset kata sandi kamu',
    intro: 'Masukkan kode ini di Finote untuk membuat kata sandi baru.',
    works: 'Kode ini berlaku {minutes} menit dan hanya bisa dipakai sekali.',
    ignore: 'Kalau kamu tidak memintanya, abaikan email ini: kata sandimu tetap sama.',
    never: 'Jangan pernah membagikan kode ini. Finote tidak akan pernah memintanya.',
  },
};

function doPost(e) {
  let data;
  try {
    data = JSON.parse(e.postData.contents);
  } catch (err) {
    return reply_({ ok: false, error: 'bad request' });
  }
  if (SECRET.length < 24 || SECRET.indexOf('PASTE-') === 0 || !data || data.secret !== SECRET) {
    return reply_({ ok: false, error: 'forbidden' });
  }
  const to = String(data.to || '').trim();
  const code = String(data.code || '');
  const minutes = Math.round(Number(data.minutes) || 10);
  const words = data.lang === 'id' ? TEXT.id : TEXT.en;
  if (to.length > 150 || !/^[^\s@<>(),;:"\[\]\\]+@[^\s@<>(),;:"\[\]\\]+\.[A-Za-z]{2,}$/.test(to)
      || !/^\d{6}$/.test(code) || minutes < 1 || minutes > 60) {
    return reply_({ ok: false, error: 'bad input' });
  }
  const cache = CacheService.getScriptCache();
  const hour = 'sent-' + Utilities.formatDate(new Date(), 'UTC', 'yyyyMMddHH');
  const sent = Number(cache.get(hour) || 0);
  if (sent >= MAX_PER_HOUR) {
    return reply_({ ok: false, error: 'hourly limit' });
  }
  if (MailApp.getRemainingDailyQuota() < 1) {
    return reply_({ ok: false, error: 'daily limit' });
  }
  try {
    MailApp.sendEmail({
      to: to,
      subject: words.subject,
      name: 'Finote',
      body: text_(words, code, minutes),
      htmlBody: html_(words, code, minutes),
    });
  } catch (err) {
    return reply_({ ok: false, error: 'send failed: ' + err.message });
  }
  cache.put(hour, String(sent + 1), 3700);
  return reply_({ ok: true });
}

/** Opening the URL in a browser just says it is running. */
function doGet() {
  return ContentService.createTextOutput('Finote mailer is running.');
}

function reply_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}

function fill_(text, code, minutes) {
  return text.replace('{code}', code).replace('{minutes}', String(minutes));
}

function text_(w, code, minutes) {
  return fill_(w.lead, code, minutes) + '\n\n'
    + w.intro + ' ' + fill_(w.works, code, minutes) + '\n\n'
    + w.ignore + '\n'
    + w.never + '\n';
}

function html_(w, code, minutes) {
  return '<!doctype html><html><body style="margin:0;padding:0;background:#EEF7F1;">'
    + '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#EEF7F1;padding:32px 12px;'
    + 'font-family:\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;"><tr><td align="center">'
    + '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:440px;background:#FFFFFF;'
    + 'border-radius:24px;padding:32px 28px;">'
    + '<tr><td style="font-size:24px;font-weight:800;letter-spacing:-0.5px;color:#13261D;">Fi<span style="color:#1E9A6B;">note</span></td></tr>'
    + '<tr><td style="padding-top:22px;font-size:17px;font-weight:700;color:#13261D;">' + w.title + '</td></tr>'
    + '<tr><td style="padding-top:8px;font-size:14px;line-height:1.55;color:#4A5D53;">' + w.intro + '</td></tr>'
    + '<tr><td align="center" style="padding:24px 0;">'
    + '<div style="display:inline-block;background:#E6F5EC;border:1px solid #CBE8D7;border-radius:16px;padding:14px 24px;'
    + 'font-family:Consolas,Menlo,monospace;font-size:32px;font-weight:700;letter-spacing:8px;color:#0F5C43;">' + code + '</div>'
    + '</td></tr>'
    + '<tr><td style="font-size:13.5px;line-height:1.55;color:#4A5D53;">' + fill_(w.works, code, minutes) + ' ' + w.ignore + '</td></tr>'
    + '<tr><td style="padding-top:18px;font-size:12px;line-height:1.5;color:#8A9A91;">' + w.never + '</td></tr>'
    + '</table></td></tr></table></body></html>';
}
