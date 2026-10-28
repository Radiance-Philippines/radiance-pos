// Libreng training: ask Radiance for a visit: up to three dates, where, how many, for whom (#146; Taglish or English;
// the owner or an admin)
module.exports = {
    lead: { tl: 'Humingi ng libreng training visit mula sa Radiance.', en: 'Ask Radiance for a free training visit.' },
    async run(t) {
        const l = t.l;
        const day = (n) => { const d = new Date(Date.now() + n * 86400000); return d.toISOString().slice(0, 10); };
        await t.go('training');
        await t.title(l('Libreng training', 'Free training'), l('Ipa-schedule ang pagbisita ng Radiance', 'Ask Radiance for a visit'));
        await t.say(l('Gusto mong turuan ang mga tauhan? Pumili ng hanggang tatlong petsa at oras.', 'Want your people taught? Pick up to three dates and times.'), 'info', { side: 'right', ms: 1800 });
        await t.type('#dates_0_date', '', { after: 200 });
        await t.page.locator('#dates_0_date').fill(day(7));
        await t.wait(500);
        await t.choose('#dates_0_time', await t.page.locator('#dates_0_time option').nth(1).getAttribute('value'));
        await t.say(l('Ilan ang sasali, at para kanino: Kahera, stock, o may-ari.', 'How many will join, and for whom: cashiers, stock, or the owner.'), 'info', { side: 'right' });
        await t.type('#participants', '4', { delay: 140, after: 500 });
        await t.click('#track_cashier', { after: 400 });
        await t.click('#track_inventory', { after: 600 });
        await t.say(l('Tingnan ang address at ang numerong tatawagan.', 'Check the address and the number to call.'), 'info', { side: 'right' });
        await t.point('#contact_phone', { ms: 1200 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>Request the training</b>. Tatawag ang Radiance para kumpirmahin.', 'Press <b>Request the training</b>. Radiance calls to confirm.'), 'success', { side: 'right' });
        await t.point(t.page.locator('button').filter({ hasText: l('training', 'training') }).last(), { ms: 1400 });
        await t.unbox();
        await t.end(l('Madali lang humingi ng training!', 'Asking for training is easy!'));
    },
};
