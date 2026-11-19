// Time clock: time in and out on the branch's PC with your own phone (Radiance Kasama scans the QR, new every 30 s, at
// the shop by its location or its Wi-Fi), and where the owner sees everyone's hours (Office > Time clock) (#220, #173,
// #202, #203; Taglish or English; everyone). The PC is the branch's time clock only once the owner or an admin set it (Use this PC: #430).
module.exports = {
    lead: { tl: 'Mag-time in at time out gamit ang sariling phone at ang QR sa PC ng branch.', en: 'Time in and out with your own phone and the QR on the branch\'s PC.' },
    async run(t) {
        const l = t.l;
        // the owner (this recording signs in as one) sets this PC as the branch's time clock: its top bar's clock becomes Time clock
        await t.go('home');
        const token = await t.page.locator('meta[name="csrf-token"]').getAttribute('content');
        await t.page.request.post(t.base + 'clock/use', { headers: { 'X-CSRF-Token': token }, form: { location_id: '1', name: 'Front counter', csrf_token: token } });
        await t.go('home');
        await t.title(l('Mag-time in at time out', 'Time in and time out'), l('Time clock · QR at Radiance Kasama', 'Time clock · QR and Radiance Kasama'));
        await t.say(l('Sa PC ng branch, pindutin ang <b>Time clock</b> sa itaas.', 'On the branch\'s PC, press <b>Time clock</b> at the top.'), 'info', { side: 'left' });
        await t.click('button[data-rpos-clock-open="rpos-clock-dialog"]', { after: 0 });
        await t.page.waitForSelector('#rpos-clock-dialog[open] [data-rpos-qr] canvas, #rpos-clock-dialog[open] [data-rpos-qr] img, #rpos-clock-dialog[open] [data-rpos-qr] svg', { timeout: 15000 });
        await t.wait(900);
        await t.say(l('Buksan ang <b>Radiance Kasama</b> sa sarili mong phone at i-scan ang QR.', 'Open <b>Radiance Kasama</b> on your own phone and scan the QR.'), 'info', { side: 'left', ms: 1600 });
        await t.point('#rpos-clock-dialog [data-rpos-qr]', { ms: 1600 });
        await t.unbox();
        await t.say(l('Nagbabago ang QR kada 30 segundo, kaya walang silbi ang litrato nito.', 'The QR changes every 30 seconds, so a photo of it is no use.'), 'info', { side: 'left', ms: 1600 });
        await t.point('#rpos-clock-dialog [data-rpos-clock-bar]', { ms: 1400 });
        await t.unbox();
        await t.say(l('Dapat nasa tindahan ang phone: sa lokasyon nito, o sa Wi-Fi ng tindahan.', 'Your phone has to be at the shop: by its location, or on the shop\'s Wi-Fi.'), 'info', { side: 'left', ms: 1600 });
        await t.say(l('Kusang nagsasara ito pagkalipas ng isang minuto. Nasa log-in page din ng PC na ito ang QR.', 'It closes by itself after a minute. The QR is on this PC\'s sign-in page too.'), 'info', { side: 'left', ms: 1400 });
        await t.click('#rpos-clock-dialog [data-rpos-clock-close]', { after: 900 });
        await t.say(l('Nakikita ng may-ari ang oras ng bawat isa sa <b>Opisina</b>, sa <b>Time clock</b>.', 'The owner sees everyone\'s hours in <b>Office</b>, under <b>Time clock</b>.'), 'success', { side: 'left' });
        await t.go('timesheet');
        await t.wait(1200);
        await t.point('.rpos-timesheet .rpos-phones-list, .rpos-timesheet [data-rpos-timesheet-none]', { ms: 1800 });
        await t.unbox();
        await t.end(l('Oras mo, sigurado at tapat!', 'Your hours, kept true!'));
    },
};
